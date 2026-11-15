<?php

namespace App\Http\Controllers;

use App\Identity\OwnerSessions;
use App\Identity\StaffSessions;
use App\Reservations\ReservationReport;
use App\Reservations\ReservationReportCsv;
use App\Reservations\ReservationReportPdf;
use App\Reservations\ReservationReportTable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * S18-RES-REPORTS phase A: read-only reservations report (air tickets and ground transport) for the RESERVATIONS head (own
 * department) and the Owner (company). ReservationReport authorizes every read; this controller only validates and renders.
 * Phase B adds the PDF and per-section CSV downloads from the same read; there is no employee report or export.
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

    /** Phase B: the head's PDF (both sections) or one section's CSV of every row matching the page's validated filters. */
    public function export(Request $request, string $format): SymfonyResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        try {
            $filters = ReservationReport::filters($request->query(), 'head');
            if ($filters['invalid']) {
                return $this->invalid($request, 'staff.reservation-report.index');
            }

            return $this->report->exportForHead($request->session(), $filters, fn (array $export): SymfonyResponse => $this->download($format, $filters, $export, $locale));
        } catch (ValidationException) {
            return redirect()->route('login', ['lang' => $locale]);
        } catch (AuthorizationException) {
            abort(403, '', self::NO_STORE);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            return $this->unavailable($error, $locale, route('staff.home', ['lang' => $locale]));
        }
    }

    /** Phase B: the Owner's company PDF/CSV, same filters and source as the Owner page. */
    public function ownerExport(Request $request, string $format): SymfonyResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        try {
            $this->owners->touch($request->session());
            $filters = ReservationReport::filters($request->query(), 'owner');
            if ($filters['invalid']) {
                return $this->invalid($request, 'owner.reservation-report.index');
            }

            return $this->report->exportForOwner($request->session(), $filters, fn (array $export): SymfonyResponse => $this->download($format, $filters, $export, $locale));
        } catch (ValidationException) {
            return redirect()->route('login', ['lang' => $locale]);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            return $this->unavailable($error, $locale, route('owner.home', ['lang' => $locale]));
        }
    }

    /**
     * A private attachment rendered inside the authorized read, so no row is read after authorization ends; its name is built
     * only from the validated period. $format is 'pdf', 'tickets-csv' or 'ground-csv' (the route allows nothing else).
     */
    private function download(string $format, array $filters, array $export, string $locale): SymfonyResponse
    {
        $headers = self::NO_STORE + ['X-Content-Type-Options' => 'nosniff'];
        if ($format === 'pdf') {
            return response(app(ReservationReportPdf::class)->render($export, $filters, $locale), 200, $headers + ['Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="'.ReservationReportTable::filename('all', $export['period'], 'pdf').'"']);
        }
        $section = substr($format, 0, -4);
        // Every row is already in the private file when this returns; sending it reads the file, never the database.
        $path = app(ReservationReportCsv::class)->file($export, $section, $locale);
        register_shutdown_function(static function () use ($path): void {
            if (is_file($path)) {
                @unlink($path);
            }
        });

        return (new BinaryFileResponse($path, 200, $headers + ['Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.ReservationReportTable::filename($section, $export['period'], 'csv').'"'], false, null, false, false))
            ->deleteFileAfterSend();
    }

    /** An unusable filter never exports the defaults instead: back to the page, which names the ignored value. */
    private function invalid(Request $request, string $route): RedirectResponse
    {
        return redirect()->route($route, array_filter($request->query(), 'is_string'))->withHeaders(self::NO_STORE);
    }

    /** The view data shared by both readers; each section pages on its own and keeps the other's page. */
    private function page(Request $request, array $filters, array $report, string $route): array
    {
        $locale = $this->locale($request);
        $context = ReservationReport::context($filters);
        $pages = array_filter(['tickets_page' => $report['tickets']->currentPage(), 'ground_page' => $report['ground']->currentPage()], fn (int $page): bool => $page > 1);
        $report['tickets']->withPath(route($route))->appends(['lang' => $locale] + $context + array_diff_key($pages, ['tickets_page' => true]));
        $report['ground']->withPath(route($route))->appends(['lang' => $locale] + $context + array_diff_key($pages, ['ground_page' => true]));

        return $report + ['filters' => $filters, 'context' => $context, 'listRoute' => $route, 'exportRoute' => str_replace('.index', '.export', $route),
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
