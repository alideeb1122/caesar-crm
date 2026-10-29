<?php

namespace App\Http\Controllers;

use App\Identity\StaffSessions;
use App\Reservations\TicketSuppliers;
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
 * Air ticket suppliers: both reservations creator roles search the active list; only the head adds a supplier, sees
 * disabled ones, disables, reactivates or deletes an unused one (S-08-B). TicketSuppliers authorizes every read and write.
 */
final class TicketSupplierController extends Controller
{
    private const HEADERS = ['Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer'];

    public function __construct(private readonly StaffSessions $sessions, private readonly TicketSuppliers $suppliers) {}

    public function index(Request $request): Response|RedirectResponse
    {
        return $this->screen($request, fn (array $shell): Response => $this->page($request, $shell));
    }

    public function store(Request $request): Response|RedirectResponse
    {
        $input = $request->request->all();
        unset($input['_token'], $input['lang']);

        return $this->screen($request, function (array $shell) use ($request, $input): Response|RedirectResponse {
            try {
                $this->suppliers->add($request->session(), $input);
            } catch (ValidationException $error) {
                if (isset($error->errors()['login'])) {
                    throw $error;
                }
                $old = array_filter($input, fn (mixed $value, mixed $field): bool => is_string($value) && in_array($field, ['name_ar', 'name_en'], true), ARRAY_FILTER_USE_BOTH);

                return $this->page($request, $shell, ['errors' => $error->errors(), 'old' => $old], 422);
            } catch (AuthorizationException $error) {
                throw $error;
            } catch (Throwable $error) {
                Log::warning('reservation_supplier_create_uncertain', ['exception' => $error::class]);

                return $this->page($request, $shell, ['outcome' => 'uncertain', 'old' => $input], 503);
            }
            $request->session()->flash('status', __('reservation_ticket_ui.supplier_added'));

            return redirect()->to(route('staff.reservation-suppliers.index', ['lang' => $shell['locale']]), 303);
        });
    }

    /** S-08-B: the head disables or reactivates one supplier (POST, CSRF); a no-op is reported, not audited. */
    public function status(Request $request, string $id): Response|RedirectResponse
    {
        $status = $request->request->get('status');

        return $this->mutate($request, fn (): string => $this->suppliers->setStatus($request->session(), (int) $id, $status)
            ? __($status === 'active' ? 'supplier_feedback.reactivated' : 'supplier_feedback.disabled')
            : __('supplier_feedback.unchanged'));
    }

    /** S-08-B: the head's confirmed delete of an unused supplier; a used one is refused with the disable alternative. */
    public function destroy(Request $request, string $id): Response|RedirectResponse
    {
        $confirmed = $request->request->get('confirm');

        return $this->mutate($request, function () use ($request, $id, $confirmed): string {
            $this->suppliers->delete($request->session(), (int) $id, $confirmed);

            return __('supplier_feedback.deleted');
        });
    }

    /** A management write, then back to the same filtered list page; refusals re-render the list with the message. */
    private function mutate(Request $request, callable $write): Response|RedirectResponse
    {
        return $this->screen($request, function (array $shell) use ($request, $write): Response|RedirectResponse {
            try {
                $message = $write();
            } catch (ValidationException $error) {
                if (isset($error->errors()['login'])) {
                    throw $error;
                }

                return $this->page($request, $shell, ['errors' => $error->errors()], 422);
            } catch (AuthorizationException $error) {
                throw $error;
            } catch (Throwable $error) {
                Log::warning('reservation_supplier_manage_uncertain', ['exception' => $error::class]);

                return $this->page($request, $shell, ['outcome' => 'uncertain'], 503);
            }
            $request->session()->flash('status', $message);

            return redirect()->to(route('staff.reservation-suppliers.index', $this->listQuery($request, $shell['locale'])), 303);
        });
    }

    private function page(Request $request, array $shell, array $extra = [], int $status = 200): Response
    {
        $q = $request->query('q');
        $filter = $request->query('status');
        $filter = is_string($filter) && in_array($filter, TicketSuppliers::STATUSES, true) ? $filter : null;
        $searchError = null;
        $page = $this->pageNumber($request->query('page'));
        try {
            $items = $this->suppliers->managed($request->session(), is_string($q) ? $q : null, $filter, $page);
        } catch (ValidationException $error) {
            if (isset($error->errors()['login'])) {
                throw $error;
            }
            $searchError = $error->errors()['q'][0] ?? null;
            $q = null;
            $items = $this->suppliers->managed($request->session(), null, $filter, 1);
        }
        $items->withPath(route('staff.reservation-suppliers.index'))->appends(array_filter(['lang' => $shell['locale'], 'q' => is_string($q) ? $q : null, 'status' => $filter]));

        return response()->view('reservations.suppliers.index', $shell + [
            'items' => $items, 'q' => is_string($q) ? $q : '', 'filter' => $filter, 'searchError' => $searchError, 'old' => [], 'outcome' => null, ...$extra,
            'listQuery' => $this->listQuery($request, $shell['locale']),
            'canManage' => $this->suppliers->canManage($request->session()),
            'errors' => (new ViewErrorBag)->put('default', new MessageBag($extra['errors'] ?? [])),
            'catalogLanguageUrl' => route('staff.reservation-suppliers.index', ['lang' => $shell['locale'] === 'ar' ? 'en' : 'ar']),
        ], $status, self::HEADERS);
    }

    private function screen(Request $request, callable $action): Response|RedirectResponse
    {
        $shell = [];
        try {
            $locale = $request->query('lang') === 'en' ? 'en' : 'ar';
            app()->setLocale($locale);
            $shell = $this->sessions->transactionAsCurrent($request->session(), fn (object $user): array => [
                'user' => $user,
                'department' => DB::connection('mariadb')->table('departments')->where('id', $user->current_department_id)->first(),
                'role' => DB::connection('mariadb')->table('roles')->where('id', $user->current_role_id)->value('key'),
            ]) + ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr'];
            $this->sessions->touch($request->session());

            return $action($shell);
        } catch (ValidationException $error) {
            return redirect()->route('login', ['lang' => $request->query('lang') === 'en' ? 'en' : 'ar']);
        } catch (AuthorizationException $error) {
            if ($shell === []) {
                return redirect()->route('login', ['lang' => $request->query('lang') === 'en' ? 'en' : 'ar']);
            }

            return response()->view('reservations.tickets.index', $shell + [
                'denied' => true, 'catalogLanguageUrl' => route('staff.home', ['lang' => $shell['locale'] === 'ar' ? 'en' : 'ar']),
            ], 403, self::HEADERS);
        }
    }

    private function pageNumber(mixed $value): int
    {
        return is_string($value) && preg_match('/\A[1-9][0-9]{0,4}\z/', $value) === 1 ? (int) $value : 1;
    }

    /** The list context a management form returns to: only a bounded search, a known status and a valid page. */
    private function listQuery(Request $request, string $locale): array
    {
        $q = $request->query('q');
        $status = $request->query('status');
        $page = $this->pageNumber($request->query('page'));

        return array_filter([
            'lang' => $locale, 'q' => is_string($q) && $q !== '' && mb_strlen($q, 'UTF-8') <= TicketSuppliers::SEARCH_MAX ? $q : null,
            'status' => is_string($status) && in_array($status, TicketSuppliers::STATUSES, true) ? $status : null, 'page' => $page > 1 ? $page : null,
        ], fn (mixed $value): bool => $value !== null);
    }
}
