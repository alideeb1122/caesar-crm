<?php

namespace App\Http\Controllers;

use App\DepartmentFiles\OnlyOfficeEditor;
use App\Finance\FinanceDailyReports;
use App\Finance\FinanceReports;
use App\Identity\OwnerReauthenticationRequired;
use App\Identity\OwnerSessions;
use App\Identity\StaffSessions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * FIN-REPORTS screens. FinanceReports authorizes every read, upload and download (the Finance group on staff routes, the
 * Owner on Owner routes); this controller validates the query shape, maps outcomes and serves private bytes as attachments.
 */
final class FinanceReportController extends Controller
{
    private const NO_STORE = ['Cache-Control' => 'no-store, private'];

    public function __construct(private readonly StaffSessions $sessions, private readonly OwnerSessions $owners, private readonly FinanceReports $reports) {}

    public function index(Request $request): Response|RedirectResponse
    {
        return $this->read($request, function (array $shell) use ($request): Response {
            $filters = FinanceReports::filters($request->query());
            $context = FinanceReports::context($filters);
            $data = $this->reports->forStaff($request->session(), $filters);
            $data['history']->withPath(route('staff.finance-reports.index'))->appends(['lang' => $shell['locale']] + $context);

            return response()->view('finance.reports.index', $shell + $data + ['filters' => $filters, 'context' => $context,
                'catalogLanguageUrl' => route('staff.finance-reports.index', ['lang' => $shell['locale'] === 'ar' ? 'en' : 'ar'] + $context),
            ], 200, self::NO_STORE);
        });
    }

    public function store(Request $request): RedirectResponse|Response
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        $type = in_array($request->input('type'), ['daily', 'weekly', 'monthly'], true) ? $request->input('type') : 'daily';
        // Refused input returns to its own upload form; old('type') tells the screen which form shows the errors.
        $back = route('staff.finance-reports.index', ['lang' => $locale]).'#finance-report-upload-'.$type;
        try {
            $saved = $this->reports->upload($request->session(), $request->only(['type', 'period']), $request->file('file'));
        } catch (ValidationException $error) {
            if (isset($error->errors()['login'])) {
                return redirect()->route('login', ['lang' => $locale]);
            }

            return redirect()->to($back, 303)->withErrors($error->errors())->withInput(['type' => $type, 'period' => $request->input('period')]);
        } catch (AuthorizationException) {
            return $this->read($request, fn (array $shell): Response => throw new AuthorizationException);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('finance_report_upload_failed', ['exception' => $error::class]);

            return redirect()->to($back, 303)->withErrors(['file' => __('finance_reports.save_failed')])->withInput(['type' => $type]);
        }

        return redirect()->to(route('staff.finance-reports.index', ['lang' => $locale]), 303)->with('status', __('finance_reports.uploaded', [
            'period' => __('finance_reports.periods.'.$saved['type'], ['start' => $saved['start'], 'end' => $saved['end'], 'month' => substr($saved['start'], 0, 7)]),
        ]));
    }

    public function download(Request $request, string $id): BinaryFileResponse|RedirectResponse
    {
        return $this->serve($request, fn () => $this->reports->download($request->session(), (int) $id));
    }

    public function ownerIndex(Request $request): Response|RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        try {
            $this->owners->touch($request->session());
            $shell = OwnerController::presentation($locale, $this->owners->current($request->session()), 'finance-reports');
            $filters = FinanceReports::filters($request->query());
            $context = FinanceReports::context($filters);
            $data = $this->reports->forOwner($request->session(), $filters);
            $data['history']->withPath(route('owner.finance-reports.index'))->appends(['lang' => $locale] + $context);
            // FIN-DAILY-REPORT: the read-only comprehensive report section; its failure never hides the report history below.
            try {
                $daily = app(FinanceDailyReports::class)->forOwner($request->session());
            } catch (OwnerReauthenticationRequired|ValidationException $error) {
                throw $error;
            } catch (Throwable $error) {
                Log::warning('finance_daily_report_owner_section_unavailable', ['exception' => $error::class]);
                $daily = 'unavailable';
            }

            return response()->view('owner.finance-reports', $shell + $data + ['daily' => $daily, 'dailyViewer' => app(OnlyOfficeEditor::class)->enabled(),
                'filters' => $filters, 'context' => $context, 'pageTitle' => __('finance_reports.owner_title'),
                'languageUrl' => route('owner.finance-reports.index', ['lang' => $locale === 'ar' ? 'en' : 'ar'] + $context)], 200, self::NO_STORE);
        } catch (OwnerReauthenticationRequired|ValidationException) {
            return redirect()->route('login', ['lang' => $locale]);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('finance_reports_owner_unavailable', ['exception' => $error::class]);

            return response()->view('finance.delivery.unavailable', ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr',
                'back' => route('owner.home', ['lang' => $locale])], 503, self::NO_STORE);
        }
    }

    public function ownerDownload(Request $request, string $id): BinaryFileResponse|RedirectResponse
    {
        return $this->serve($request, fn () => $this->reports->ownerDownload($request->session(), (int) $id));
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

            return response()->view('finance.reports.forbidden', $shell + [
                'catalogLanguageUrl' => route('staff.home', ['lang' => $shell['locale'] === 'ar' ? 'en' : 'ar']),
            ], 403, self::NO_STORE);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('finance_reports_unavailable', ['exception' => $error::class]);
            $locale = $this->locale($request);

            return response()->view('finance.delivery.unavailable', ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr',
                'back' => route('staff.home', ['lang' => $locale])], 503, self::NO_STORE);
        }
    }

    /** Private bytes as an attachment, never cached or sniffed, labelled unscanned; every refusal is a plain 404. */
    private function serve(Request $request, callable $read): BinaryFileResponse|RedirectResponse
    {
        app()->setLocale($this->locale($request));
        try {
            $file = $read();
        } catch (OwnerReauthenticationRequired|ValidationException) {
            return redirect()->route('login', ['lang' => $this->locale($request)]);
        } catch (AuthorizationException) {
            abort(404);
        }
        abort_if($file === null, 404);

        return response()->download($file->path, $file->original_name, [
            'Content-Type' => $file->mime_type, 'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox", 'Referrer-Policy' => 'no-referrer', 'X-Caesar-File-Scan' => 'unscanned',
        ]);
    }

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
