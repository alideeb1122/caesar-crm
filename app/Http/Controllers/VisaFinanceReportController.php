<?php

namespace App\Http\Controllers;

use App\Identity\OwnerSessions;
use App\Identity\StaffSessions;
use App\Visa\VisaFinanceReport;
use App\Visa\VisaFinanceReportPdf;
use App\Visa\VisaFinanceReportTable;
use App\Visa\VisaFinanceReportXlsx;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use LengthException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * S15-VISA-FIN read-only visa financial report for the VISA head (own department) and the Owner (company). VisaFinanceReport
 * authorizes every read; this controller only validates the query and renders. No export exists in this slice.
 */
final class VisaFinanceReportController extends Controller
{
    private const NO_STORE = ['Cache-Control' => 'no-store, private'];

    public function __construct(private readonly StaffSessions $sessions, private readonly OwnerSessions $owners, private readonly VisaFinanceReport $report) {}

    public function index(Request $request): Response|RedirectResponse
    {
        $locale = $this->locale($request);
        $shell = [];
        try {
            $shell = $this->shell($request);
            $filters = VisaFinanceReport::filters($request->query(), 'head');
            $report = $this->report->forHead($request->session(), $filters);

            return response()->view('visa.finance-report.staff', $shell + $this->page($request, $filters, $report, 'staff.visa-finance-report.index') + [
                'deliveryRoute' => 'staff.finance-delivery.show', 'departments' => collect(),
            ], 200, self::NO_STORE);
        } catch (ValidationException) {
            return redirect()->route('login', ['lang' => $locale]);
        } catch (AuthorizationException) {
            if ($shell === []) {
                return redirect()->route('login', ['lang' => $locale]);
            }

            return response()->view('visa.finance-report.forbidden', $shell + [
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
            $presentation = OwnerController::presentation($locale, $this->owners->current($request->session()), 'visa-finance-report');
            $filters = VisaFinanceReport::filters($request->query(), 'owner');
            $report = $this->report->forOwner($request->session(), $filters);

            return response()->view('visa.finance-report.owner', $presentation + $this->page($request, $filters, $report, 'owner.visa-finance-report.index') + [
                'deliveryRoute' => 'owner.finance-delivery.show', 'pageTitle' => __('visa_finance_report.title'),
            ], 200, self::NO_STORE);
        } catch (ValidationException) {
            return redirect()->route('login', ['lang' => $locale]);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            return $this->unavailable($error, $locale, route('owner.home', ['lang' => $locale]));
        }
    }

    /** VR2-B: the head's PDF/XLSX of every line matching the page's validated filters, in the page language. */
    public function export(Request $request, string $format): Response|RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        try {
            $filters = VisaFinanceReport::filters($request->query(), 'head');
            if ($filters['invalid']) {
                return $this->invalid($request, 'staff.visa-finance-report.index');
            }

            return $this->download($request, $format, 'head', $filters, $this->report->exportForHead($request->session(), $filters));
        } catch (ValidationException) {
            return redirect()->route('login', ['lang' => $locale]);
        } catch (AuthorizationException) {
            abort(403, '', self::NO_STORE);
        } catch (LengthException) {
            return $this->tooLarge('staff.visa-finance-report.index', $locale, $filters);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            return $this->unavailable($error, $locale, route('staff.home', ['lang' => $locale]));
        }
    }

    /** VR2-B: the Owner's company PDF/XLSX, same filters and source as the Owner page. */
    public function ownerExport(Request $request, string $format): Response|RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        try {
            $this->owners->touch($request->session());
            $filters = VisaFinanceReport::filters($request->query(), 'owner');
            if ($filters['invalid']) {
                return $this->invalid($request, 'owner.visa-finance-report.index');
            }

            return $this->download($request, $format, 'owner', $filters, $this->report->exportForOwner($request->session(), $filters));
        } catch (ValidationException) {
            return redirect()->route('login', ['lang' => $locale]);
        } catch (LengthException) {
            return $this->tooLarge('owner.visa-finance-report.index', $locale, $filters);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            return $this->unavailable($error, $locale, route('owner.home', ['lang' => $locale]));
        }
    }

    /** A private attachment whose name is built only from the validated period; nothing is stored or cached. */
    private function download(Request $request, string $format, string $reader, array $filters, array $export): Response
    {
        $locale = $this->locale($request);
        $bytes = $format === 'pdf'
            ? app(VisaFinanceReportPdf::class)->render($export, $filters, $reader, $locale)
            : app(VisaFinanceReportXlsx::class)->render($export, $filters, $reader, $locale);

        return response($bytes, 200, self::NO_STORE + [
            'Content-Type' => $format === 'pdf' ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.VisaFinanceReportTable::filename($export['period'], $format).'"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** An unusable filter never exports the defaults instead: back to the page, which reports the same query as invalid. */
    private function invalid(Request $request, string $route): RedirectResponse
    {
        return redirect()->route($route, array_filter($request->query(), 'is_string'))->withHeaders(self::NO_STORE);
    }

    /** Back to the same filtered page with the refusal; the selection must be narrowed, nothing is rendered unbounded. */
    private function tooLarge(string $route, string $locale, array $filters): RedirectResponse
    {
        return redirect()->route($route, ['lang' => $locale] + VisaFinanceReport::context($filters))
            ->with('visa_finance_export', 'too_large')->withHeaders(self::NO_STORE);
    }

    /** The view data shared by both readers; the language switch keeps the validated context and page. */
    private function page(Request $request, array $filters, array $report, string $route): array
    {
        $locale = $this->locale($request);
        $context = VisaFinanceReport::context($filters);
        $report['lines']->withPath(route($route))->appends(['lang' => $locale] + $context);
        $page = $report['lines']->currentPage() > 1 ? ['page' => $report['lines']->currentPage()] : [];

        return $report + ['filters' => $filters, 'context' => $context, 'listRoute' => $route, 'exportRoute' => str_replace('.index', '.export', $route),
            'catalogLanguageUrl' => route($route, ['lang' => $locale === 'ar' ? 'en' : 'ar'] + $context + $page),
            'languageUrl' => route($route, ['lang' => $locale === 'ar' ? 'en' : 'ar'] + $context + $page)];
    }

    private function unavailable(Throwable $error, string $locale, string $back): Response
    {
        Log::warning('visa_finance_report_unavailable', ['exception' => $error::class]);

        return response()->view('visa.finance-report.unavailable', ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'back' => $back], 503, self::NO_STORE);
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
