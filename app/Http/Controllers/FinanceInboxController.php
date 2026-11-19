<?php

namespace App\Http\Controllers;

use App\Finance\FinanceInbox;
use App\Identity\StaffSessions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * FIN-WORKSPACE Finance inbox screens. FinanceInbox authorizes every read with a fresh Finance role/department check; this
 * controller only validates the query and renders. The only write is the reader's own read mark.
 */
final class FinanceInboxController extends Controller
{
    private const NO_STORE = ['Cache-Control' => 'no-store, private'];

    private const ROUTES = ['all' => 'staff.finance-inbox.index', 'visa' => 'staff.finance-inbox.visa', 'tickets' => 'staff.finance-inbox.tickets'];

    public function __construct(private readonly StaffSessions $sessions, private readonly FinanceInbox $inbox) {}

    public function index(Request $request): Response|RedirectResponse
    {
        return $this->list($request, null);
    }

    public function visa(Request $request): Response|RedirectResponse
    {
        return $this->list($request, 'visa');
    }

    public function tickets(Request $request): Response|RedirectResponse
    {
        return $this->list($request, 'tickets');
    }

    public function show(Request $request, string $id): Response|RedirectResponse
    {
        return $this->read($request, function (array $shell) use ($request, $id): Response {
            $detail = $this->inbox->detail($request->session(), (int) $id, $shell['locale']);
            // An entry outside phase one (or unknown) looks exactly like a missing one.
            abort_if($detail === null, 404, '', self::NO_STORE);
            $module = $detail['entry']->air_ticket_id !== null ? 'tickets' : 'visa';

            return response()->view('finance.inbox.show', $shell + $detail + [
                'module' => $module, 'financeUnread' => $detail['unread'],
                'catalogLanguageUrl' => route('staff.finance-inbox.show', ['id' => (int) $id, 'lang' => $shell['locale'] === 'ar' ? 'en' : 'ar']),
            ], 200, self::NO_STORE);
        });
    }

    public function readAll(Request $request): RedirectResponse|Response
    {
        $module = $request->input('module');
        $module = is_string($module) && in_array($module, FinanceInbox::MODULES, true) ? $module : null;

        return $this->read($request, function (array $shell) use ($request, $module): RedirectResponse {
            $this->inbox->readAll($request->session(), $module);

            return redirect()->route(self::ROUTES[$module ?? 'all'], ['lang' => $shell['locale']])->with('status', __('finance_inbox.read_all_done'));
        });
    }

    private function list(Request $request, ?string $module): Response|RedirectResponse
    {
        return $this->read($request, function (array $shell) use ($request, $module): Response {
            $filters = FinanceInbox::filters($request->query());
            $context = FinanceInbox::context($filters);
            $locale = $shell['locale'];
            $list = $this->inbox->list($request->session(), $module, $filters)
                ->withPath(route(self::ROUTES[$module ?? 'all']))->appends(['lang' => $locale] + $context);

            return response()->view('finance.inbox.index', $shell + [
                'list' => $list, 'filters' => $filters, 'context' => $context, 'module' => $module, 'listRoute' => self::ROUTES[$module ?? 'all'],
                'financeUnread' => $this->inbox->unread($request->session()),
                'catalogLanguageUrl' => route(self::ROUTES[$module ?? 'all'], ['lang' => $locale === 'ar' ? 'en' : 'ar'] + $context + ($filters['page'] > 1 ? ['page' => $filters['page']] : [])),
            ], 200, self::NO_STORE);
        });
    }

    /** Session rejection goes to sign-in, an account outside Finance gets the branded 403, a failure the static 503. */
    private function read(Request $request, callable $page): Response|RedirectResponse
    {
        $shell = [];
        try {
            $shell = $this->shell($request);

            return $page($shell);
        } catch (ValidationException) {
            return redirect()->route('login', ['lang' => $this->locale($request)]);
        } catch (AuthorizationException) {
            if ($shell === []) {
                return redirect()->route('login', ['lang' => $this->locale($request)]);
            }

            return response()->view('finance.inbox.forbidden', $shell + [
                'catalogLanguageUrl' => route('staff.home', ['lang' => $shell['locale'] === 'ar' ? 'en' : 'ar']),
            ], 403, self::NO_STORE);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('finance_inbox_unavailable', ['exception' => $error::class]);
            $locale = $this->locale($request);

            return response()->view('finance.delivery.unavailable', ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr',
                'back' => route('staff.home', ['lang' => $locale])], 503, self::NO_STORE);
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
        return $request->query('lang') === 'en' || $request->input('lang') === 'en' ? 'en' : 'ar';
    }
}
