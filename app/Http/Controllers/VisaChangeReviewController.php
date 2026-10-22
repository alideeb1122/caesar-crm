<?php

namespace App\Http\Controllers;

use App\Identity\StaffSessions;
use App\Visa\EmployeeVisaRequests;
use App\Visa\VisaChangeRequests;
use App\Visa\VisaChangeReviews;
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
 * Head change-request screens. VisaChangeReviews authorizes every read and VisaChangeRequests every command; this
 * controller only maps native form posts to the accepted command payloads and renders the outcome. Each command form
 * carries its own key and the expected proposal/version it was rendered with; a failed post is redrawn with exactly those.
 */
final class VisaChangeReviewController extends Controller
{
    /** Command route segments; each is the VisaChangeRequests method of the same name. */
    public const COMMANDS = ['claim', 'reject', 'accept'];

    private const NO_STORE = ['Cache-Control' => 'no-store, private'];

    public function __construct(
        private readonly StaffSessions $sessions,
        private readonly VisaChangeReviews $reviews,
        private readonly VisaChangeRequests $changes,
    ) {}

    public function index(Request $request): Response|RedirectResponse
    {
        $perPage = (int) $request->query('per_page', '25');
        $perPage = in_array($perPage, EmployeeVisaRequests::PER_PAGE, true) ? $perPage : 25;

        return $this->screen($request, function (array $shell) use ($request, $perPage): Response {
            $items = $this->reviews->queue($request->session(), $perPage)
                ->withPath(route('staff.visa-changes.index'))->appends(['lang' => $shell['locale'], 'per_page' => $perPage]);
            $page = $items->currentPage() > 1 ? ['page' => $items->currentPage()] : [];

            return response()->view('visa.changes.index', $shell + [
                'items' => $items, 'perPage' => $perPage,
                'catalogLanguageUrl' => route('staff.visa-changes.index', ['lang' => $this->otherLocale($request), 'per_page' => $perPage, ...$page]),
            ], 200, self::NO_STORE);
        });
    }

    public function show(Request $request, string $publicId): Response|RedirectResponse
    {
        return $this->screen($request, function (array $shell) use ($request, $publicId): Response {
            $item = $this->reviews->forHead($request->session(), $publicId);
            abort_if($item === null, 404);

            return $this->page($request, $shell, $item);
        });
    }

    /** One native command post. The page is read before the command, so a failed command is redrawn without reading again. */
    public function command(Request $request, string $publicId, string $command): Response|RedirectResponse
    {
        $old = $this->old($request, $command);
        try {
            $shell = $this->shell($request);
            $item = $this->reviews->forHead($request->session(), $publicId);
        } catch (AuthorizationException|ValidationException $error) {
            return $this->refused($request, $shell ?? [], $error);
        } catch (Throwable $error) {
            Log::warning('visa_change_review_unavailable', ['exception' => $error::class]);

            return response()->view('visa.reviews.unavailable', ['locale' => $this->locale($request), 'direction' => $this->locale($request) === 'ar' ? 'rtl' : 'ltr',
                'back' => route('staff.home', ['lang' => $this->locale($request)])], 503, self::NO_STORE);
        }
        abort_if($item === null, 404);

        try {
            $result = $this->changes->{$command}($request->session(), $publicId, $old['key'], $this->payload($command, $old));
        } catch (AuthorizationException $error) {
            return $this->refused($request, $shell, $error);
        } catch (ValidationException $error) {
            if (isset($error->errors()['login'])) {
                return $this->refused($request, $shell, $error);
            }

            return $this->page($request, $shell, $item, $old + ['errors' => $error->errors()], 422);
        } catch (Throwable $error) {
            // The command may have committed: never report success, keep the key, log the exception class only.
            Log::warning('visa_change_review_uncertain', ['exception' => $error::class, 'command' => $command]);

            return $this->page($request, $shell, $item, $old + ['outcome' => 'uncertain'], 503);
        }

        $request->session()->flash('status', __('visa_change_ui.done.'.($result['replayed'] ? 'replayed' : $command), [
            'id' => $result['public_id'], 'proposal' => $result['proposal_number'], 'version' => $result['version'],
        ]));

        return redirect()->to(route('staff.visa-changes.show', ['publicId' => $result['public_id'], 'lang' => $shell['locale']]), 303);
    }

    /** Detail with one fresh key per command; after a failed post, that command keeps its key, expected numbers and typed input. */
    private function page(Request $request, array $shell, object $item, array $old = [], int $status = 200): Response
    {
        $keys = [];
        foreach (self::COMMANDS as $command) {
            $keys[$command] = ($old['command'] ?? null) === $command ? $old['key'] : bin2hex(random_bytes(16));
        }

        return response()->view('visa.changes.show', $shell + [
            'item' => $item, 'keys' => $keys, 'old' => $old, 'outcome' => $old['outcome'] ?? null,
            'errors' => (new ViewErrorBag)->put('default', new MessageBag($old['errors'] ?? [])),
            'catalogLanguageUrl' => route('staff.visa-changes.show', ['publicId' => $item->public_id, 'lang' => $this->otherLocale($request)]),
        ], $status, self::NO_STORE);
    }

    /** The posted strings of one command form; anything that is not a string is dropped, so the service judges what remains. */
    private function old(Request $request, string $command): array
    {
        $string = fn (mixed $value): ?string => is_string($value) ? $value : null;
        $select = $request->input('select');
        $notes = $request->input('notes');

        return [
            'command' => $command, 'key' => $string($request->input('idempotency_key')) ?? '',
            'expected_proposal' => $string($request->input('expected_proposal')), 'expected_version' => $string($request->input('expected_version')),
            'reason' => $string($request->input('reason')),
            'select' => is_array($select) ? array_values(array_unique(array_filter($select, 'is_string'))) : [],
            'notes' => is_array($notes) ? array_filter($notes, fn (mixed $note, mixed $field): bool => is_string($note) && is_string($field), ARRAY_FILTER_USE_BOTH) : [],
        ];
    }

    /** The accepted command payload: exactly the keys VisaChangeRequests expects for $command. */
    private function payload(string $command, array $old): array
    {
        $expected = ['expected_proposal' => $old['expected_proposal'], 'expected_version' => $old['expected_version']];
        if ($command !== 'reject') {
            return $expected;
        }
        $fields = [];
        foreach ($old['select'] as $field) {
            $note = $old['notes'][$field] ?? null;
            $fields[$field] = $note === '' ? null : $note;
        }

        return $expected + ['reason' => $old['reason'], 'fields' => $fields];
    }

    /** Session rejection goes to sign-in; a valid session without the head role gets the branded 403. */
    private function refused(Request $request, array $shell, AuthorizationException|ValidationException $error): Response|RedirectResponse
    {
        if ($error instanceof ValidationException || $shell === []) {
            return redirect()->route('login', ['lang' => $this->locale($request)])->withErrors($error instanceof ValidationException ? $error->errors() : []);
        }

        return response()->view('visa.reviews.forbidden', $shell + [
            'message' => __('visa_change_ui.forbidden_head'),
            'catalogLanguageUrl' => route('staff.home', ['lang' => $this->otherLocale($request)]),
        ], 403, self::NO_STORE);
    }

    private function screen(Request $request, callable $action): Response|RedirectResponse
    {
        $shell = [];
        try {
            $shell = $this->shell($request);

            return $action($shell);
        } catch (AuthorizationException|ValidationException $error) {
            return $this->refused($request, $shell, $error);
        }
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

    private function otherLocale(Request $request): string
    {
        return $this->locale($request) === 'ar' ? 'en' : 'ar';
    }
}
