<?php

namespace App\Http\Controllers;

use App\Finance\FinanceRoutes;
use App\Identity\StaffSessions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Head finance recipient settings. FinanceRoutes authorizes every read and command; this controller maps the two native
 * forms (add, end) and renders the outcome. Saving settings sends nothing. A failed post is redrawn from the page read
 * before the command with its own key and typed values; nothing personal is kept in the session.
 */
final class FinanceRecipientsController extends Controller
{
    private const NO_STORE = ['Cache-Control' => 'no-store, private'];

    public function __construct(private readonly StaffSessions $sessions, private readonly FinanceRoutes $routes) {}

    public function index(Request $request): Response|RedirectResponse
    {
        $shell = [];
        try {
            $shell = $this->shell($request);

            return $this->page($request, $shell, $this->read($request));
        } catch (AuthorizationException|ValidationException $error) {
            return $this->refused($request, $shell, $error);
        }
    }

    public function store(Request $request): Response|RedirectResponse
    {
        $old = ['command' => 'add', 'key' => $this->string($request->input('idempotency_key')) ?? '',
            'event_type' => $this->string($request->input('event_type')) ?? '', 'email' => $this->string($request->input('email')) ?? ''];

        return $this->run($request, $old, fn (): array => $this->routes->add($request->session(), $old['key'],
            ['event_type' => $old['event_type'], 'email' => $old['email']]));
    }

    public function end(Request $request, string $id): Response|RedirectResponse
    {
        $old = ['command' => 'end', 'route' => (int) $id, 'key' => $this->string($request->input('idempotency_key')) ?? ''];

        return $this->run($request, $old, fn (): array => $this->routes->end($request->session(), $old['key'], (int) $id));
    }

    /** Reads the page first, then runs the command; a failure is redrawn from that read without querying again. */
    private function run(Request $request, array $old, callable $command): Response|RedirectResponse
    {
        try {
            $shell = $this->shell($request);
            $data = $this->read($request);
        } catch (AuthorizationException|ValidationException $error) {
            return $this->refused($request, $shell ?? [], $error);
        } catch (Throwable $error) {
            Log::warning('finance_recipients_unavailable', ['exception' => $error::class]);

            return response()->view('finance.recipients.unavailable', ['locale' => $this->locale($request), 'direction' => $this->locale($request) === 'ar' ? 'rtl' : 'ltr',
                'back' => route('staff.home', ['lang' => $this->locale($request)])], 503, self::NO_STORE);
        }
        try {
            $result = $command();
        } catch (AuthorizationException $error) {
            // A period outside the department is reported exactly like an unknown one.
            abort_if($error->getCode() === 404, 404);

            return $this->refused($request, $shell, $error);
        } catch (ValidationException $error) {
            if (isset($error->errors()['login'])) {
                return $this->refused($request, $shell, $error);
            }

            return $this->page($request, $shell, $data, $old + ['errors' => $error->errors()], 422);
        } catch (Throwable $error) {
            // The change may have committed: never report success, keep the key, log the exception class only.
            Log::warning('finance_recipients_uncertain', ['exception' => $error::class, 'command' => $old['command']]);

            return $this->page($request, $shell, $data, $old + ['outcome' => 'uncertain'], 503);
        }
        $request->session()->flash('status', __('finance_recipients.done.'.($result['replayed'] ? 'replayed' : $old['command'])));

        return redirect()->to(route('staff.finance-recipients.index', ['lang' => $this->locale($request)]), 303);
    }

    private function read(Request $request): array
    {
        $perPage = (int) $request->query('per_page', '25');
        $perPage = in_array($perPage, FinanceRoutes::PER_PAGE, true) ? $perPage : 25;
        $history = $this->routes->history($request->session(), $perPage)
            ->withPath(route('staff.finance-recipients.index'))->appends(['lang' => $this->locale($request), 'per_page' => $perPage]);

        return ['open' => $this->routes->current($request->session()), 'history' => $history, 'perPage' => $perPage];
    }

    /** One fresh key per form; after a failure the failed form keeps its own key and typed values. */
    private function page(Request $request, array $shell, array $data, array $old = [], int $status = 200): Response
    {
        $keys = ['add' => ($old['command'] ?? null) === 'add' ? $old['key'] : bin2hex(random_bytes(16))];
        foreach ($data['open'] as $rows) {
            foreach ($rows as $row) {
                $keys['end'][(int) $row->id] = ($old['command'] ?? null) === 'end' && $old['route'] === (int) $row->id ? $old['key'] : bin2hex(random_bytes(16));
            }
        }

        return response()->view('finance.recipients.index', $shell + $data + [
            'keys' => $keys, 'old' => $old, 'outcome' => $old['outcome'] ?? null,
            'errors' => (new ViewErrorBag)->put('default', new MessageBag($old['errors'] ?? [])),
            'catalogLanguageUrl' => route('staff.finance-recipients.index', ['lang' => $this->locale($request) === 'ar' ? 'en' : 'ar', 'per_page' => $data['perPage']]),
        ], $status, self::NO_STORE);
    }

    private function string(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    /** Session rejection goes to sign-in; a valid session without the head role gets the branded 403. */
    private function refused(Request $request, array $shell, AuthorizationException|ValidationException $error): Response|RedirectResponse
    {
        if ($error instanceof ValidationException || $shell === []) {
            return redirect()->route('login', ['lang' => $this->locale($request)])->withErrors($error instanceof ValidationException ? $error->errors() : []);
        }

        return response()->view('finance.recipients.forbidden', $shell + [
            'catalogLanguageUrl' => route('staff.home', ['lang' => $this->locale($request) === 'ar' ? 'en' : 'ar']),
        ], 403, self::NO_STORE);
    }

    /** Same shell data as the other staff pages, read under the current-session check. */
    private function shell(Request $request): array
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        $shell = $this->sessions->transactionAsCurrent($request->session(), fn (object $user): array => [
            'user' => $user,
            'department' => DB::connection('mariadb')->table('departments')->where('id', $user->current_department_id)->first(),
            'role' => DB::connection('mariadb')->table('roles')->where('id', $user->current_role_id)->value('key'),
        ]);
        $this->sessions->touch($request->session());

        return $shell + ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr'];
    }

    private function locale(Request $request): string
    {
        return $request->query('lang') === 'en' ? 'en' : 'ar';
    }
}
