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
 * Active air ticket suppliers: both reservations creator roles search the list, only the head adds a supplier from the
 * form on the same page. TicketSuppliers authorizes every read and write.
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

    private function page(Request $request, array $shell, array $extra = [], int $status = 200): Response
    {
        $q = $request->query('q');
        $searchError = null;
        try {
            $items = $this->suppliers->options($request->session(), is_string($q) ? $q : null, $this->pageNumber($request->query('page')));
        } catch (ValidationException $error) {
            if (isset($error->errors()['login'])) {
                throw $error;
            }
            $searchError = $error->errors()['q'][0] ?? null;
            $q = null;
            $items = $this->suppliers->options($request->session(), null, 1);
        }
        $items->withPath(route('staff.reservation-suppliers.index'))->appends(array_filter(['lang' => $shell['locale'], 'q' => is_string($q) ? $q : null]));

        return response()->view('reservations.suppliers.index', $shell + [
            'items' => $items, 'q' => is_string($q) ? $q : '', 'searchError' => $searchError, 'old' => [], 'outcome' => null, ...$extra,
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
}
