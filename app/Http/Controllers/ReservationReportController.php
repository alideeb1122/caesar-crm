<?php

namespace App\Http\Controllers;

use App\Identity\OwnerSessions;
use App\Identity\StaffSessions;
use App\Reservations\ReservationReport;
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
 * S18-RES-REPORTS phase A: read-only reservations report (air tickets and ground transport) for the RESERVATIONS head (own
 * department) and the Owner (company). ReservationReport authorizes every read; this controller only validates and renders.
 * No export exists in this phase.
 */
final class ReservationReportController extends Controller
{
    private const NO_STORE = ['Cache-Control' => 'no-store, private'];

    public function __construct(private readonly StaffSessions $sessions, private readonly OwnerSessions $owners, private readonly ReservationReport $report) {}

    public function index(Request $request): Response|RedirectResponse
    {
        $locale = $this->locale($request);
        $shell = [];
        try {
            $shell = $this->shell($request);
            $filters = ReservationReport::filters($request->query(), 'head');
            $report = $this->report->forHead($request->session(), $filters);

            return response()->view('reservations.report.staff', $shell + $this->page($request, $filters, $report, 'staff.reservation-report.index') + [
                'ticketRoutes' => 'staff.reservation-tickets.', 'groundRoutes' => 'staff.reservation-ground.',
            ], 200, self::NO_STORE);
        } catch (ValidationException) {
            return redirect()->route('login', ['lang' => $locale]);
        } catch (AuthorizationException) {
            if ($shell === []) {
                return redirect()->route('login', ['lang' => $locale]);
            }

            return response()->view('reservations.report.forbidden', $shell + [
                'catalogLanguageUrl' => route('staff.home', ['lang' => $locale === 'ar' ? 'en' : 'ar']),
            ], 403, self::NO_STORE);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            return $this->unavailable($error, $locale, route('staff.home', ['lang' => $locale]));
        }
    }

    public function owner(Request $request): Response|RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        try {
            $this->owners->touch($request->session());
            $presentation = OwnerController::presentation($locale, $this->owners->current($request->session()), 'reservation-report');
            $filters = ReservationReport::filters($request->query(), 'owner');
            $report = $this->report->forOwner($request->session(), $filters);

            return response()->view('reservations.report.owner', $presentation + $this->page($request, $filters, $report, 'owner.reservation-report.index') + [
                'ticketRoutes' => 'owner.reservation-tickets.', 'groundRoutes' => 'owner.reservation-ground.', 'pageTitle' => __('reservation_report.title'),
            ], 200, self::NO_STORE);
        } catch (ValidationException) {
            return redirect()->route('login', ['lang' => $locale]);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            return $this->unavailable($error, $locale, route('owner.home', ['lang' => $locale]));
        }
    }

    /** The view data shared by both readers; each section pages on its own and keeps the other's page. */
    private function page(Request $request, array $filters, array $report, string $route): array
    {
        $locale = $this->locale($request);
        $context = ReservationReport::context($filters);
        $pages = array_filter(['tickets_page' => $report['tickets']->currentPage(), 'ground_page' => $report['ground']->currentPage()], fn (int $page): bool => $page > 1);
        $report['tickets']->withPath(route($route))->appends(['lang' => $locale] + $context + array_diff_key($pages, ['tickets_page' => true]));
        $report['ground']->withPath(route($route))->appends(['lang' => $locale] + $context + array_diff_key($pages, ['ground_page' => true]));

        return $report + ['filters' => $filters, 'context' => $context, 'listRoute' => $route,
            'catalogLanguageUrl' => route($route, ['lang' => $locale === 'ar' ? 'en' : 'ar'] + $context + $pages),
            'languageUrl' => route($route, ['lang' => $locale === 'ar' ? 'en' : 'ar'] + $context + $pages)];
    }

    private function unavailable(Throwable $error, string $locale, string $back): Response
    {
        Log::warning('reservation_report_unavailable', ['exception' => $error::class]);

        return response()->view('reservations.report.unavailable', ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'back' => $back], 503, self::NO_STORE);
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
