<?php

namespace App\Http\Controllers;

use App\DepartmentFiles\OnlyOfficeEditor;
use App\Finance\FinanceDailyReports;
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
 * FIN-DAILY-REPORT screens. FinanceDailyReports authorizes every read, start and download (the Finance group on staff routes,
 * the Owner read-only on Owner routes) and OnlyOfficeEditor authorizes the editor again under the file lock; this controller
 * validates the route shape, maps outcomes and serves private bytes as attachments.
 */
final class FinanceDailyReportController extends Controller
{
    private const NO_STORE = ['Cache-Control' => 'no-store, private'];

    public function __construct(
        private readonly StaffSessions $sessions,
        private readonly OwnerSessions $owners,
        private readonly FinanceDailyReports $reports,
        private readonly OnlyOfficeEditor $editor,
    ) {}

    public function index(Request $request): Response|RedirectResponse
    {
        return $this->read($request, function (array $shell) use ($request): Response {
            $number = fn (mixed $page): int => is_string($page) && preg_match('/\A[1-9][0-9]{0,8}\z/', $page) === 1 ? (int) $page : 1;
            $data = $this->reports->index($request->session(), $number($request->query('page')), $number($request->query('days')));
            $data['reports']->withPath(route('staff.finance-daily-report.index'))->appends(['lang' => $shell['locale']]);
            $data['days']->withPath(route('staff.finance-daily-report.index'))->appends(['lang' => $shell['locale']]);

            return response()->view('finance.daily-report.index', $shell + $data + ['editorEnabled' => $this->editor->enabled(),
                'catalogLanguageUrl' => route('staff.finance-daily-report.index', ['lang' => $shell['locale'] === 'ar' ? 'en' : 'ar']),
            ], 200, self::NO_STORE);
        });
    }

    /** Starts (or finds) the report of the posted date, then opens it in the editor; the date's earlier file is never replaced. */
    public function open(Request $request): RedirectResponse|Response
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        $back = route('staff.finance-daily-report.index', ['lang' => $locale]);
        try {
            $date = $this->reports->start($request->session(), $request->input('date'));
        } catch (ValidationException $error) {
            if (isset($error->errors()['login'])) {
                return redirect()->route('login', ['lang' => $locale]);
            }

            return redirect()->to($back, 303)->withErrors($error->errors())->withInput(['date' => $request->input('date')]);
        } catch (AuthorizationException) {
            return $this->read($request, fn (array $shell): Response => throw new AuthorizationException);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('finance_daily_report_start_failed', ['exception' => $error::class]);

            return redirect()->to($back, 303)->withErrors(['date' => __('finance_daily.start_failed')]);
        }
        if (! $this->editor->enabled()) {
            return redirect()->to($back, 303)->with('status', __('finance_daily.started_no_editor', ['date' => $date]));
        }

        return redirect()->route('staff.finance-daily-report.edit', ['date' => $date, 'lang' => $locale], 303);
    }

    public function edit(Request $request, string $date): Response|RedirectResponse
    {
        return $this->read($request, function (array $shell) use ($request, $date): Response {
            $target = $this->reports->fileFor($request->session(), $date);
            abort_if($target === null, 404, '', self::NO_STORE);
            try {
                // An annual day joins the year's one editor session like any other day: choosing a date never changes the shared file.
                $editor = $this->editor->open($request->session(), $target['file'], $shell['locale'], true);
            } catch (AuthorizationException $error) {
                // The Finance member is entitled; the editor is off or the newest version is not usable yet. Say which, on the list.
                return response()->view('finance.daily-report.waiting', $shell + ['date' => $date, 'message' => $error->getMessage(),
                    'catalogLanguageUrl' => route('staff.finance-daily-report.edit', ['date' => $date, 'lang' => $shell['locale'] === 'ar' ? 'en' : 'ar'])], 409, self::NO_STORE);
            }
            $annual = $target['annual'];

            return response()->view('finance.files.editor', $shell + $editor + [
                'editorTitle' => $annual === null ? __('finance_daily.editor_title', ['date' => $date]) : __('finance_daily.annual_editor_title', ['year' => $annual['year'], 'date' => $date]),
                'backUrl' => route('staff.finance-daily-report.index', ['lang' => $shell['locale']]), 'backLabel' => __('finance_daily.back'),
                'editorNote' => __($annual === null ? 'finance_daily.editor_note' : 'finance_daily.annual_editor_note'),
                ...($annual === null ? [] : ['editorLocation' => __('finance_daily.annual_location', ['date' => $date, 'row' => $annual['row'], 'sheet' => $annual['sheet']])]),
                'catalogLanguageUrl' => route('staff.finance-daily-report.edit', ['date' => $date, 'lang' => $shell['locale'] === 'ar' ? 'en' : 'ar']),
            ], 200, self::NO_STORE);
        });
    }

    /**
     * FIN-ANNUAL-WORKBOOK: submits an opened annual day with the save version the member saw; any refusal returns to the list
     * with its reason and changes nothing.
     */
    public function submit(Request $request, string $date): RedirectResponse|Response
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        $back = route('staff.finance-daily-report.index', ['lang' => $locale]);
        try {
            $day = $this->reports->submit($request->session(), $date, $request->input('version'));
        } catch (ValidationException $error) {
            if (isset($error->errors()['login'])) {
                return redirect()->route('login', ['lang' => $locale]);
            }

            return redirect()->to($back, 303)->withErrors($error->errors());
        } catch (AuthorizationException) {
            return $this->read($request, fn (array $shell): Response => throw new AuthorizationException);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('finance_annual_day_submit_failed', ['exception' => $error::class]);

            return redirect()->to($back, 303)->withErrors(['submit' => __('finance_daily.submit_errors.failed')]);
        }

        return redirect()->to($back, 303)->with('status', __('finance_daily.submitted', ['date' => $day]));
    }

    public function download(Request $request, string $date): BinaryFileResponse|RedirectResponse
    {
        return $this->serve($request, fn () => $this->reports->download($request->session(), $date));
    }

    /** The Owner's read-only viewer: mode "view" signed server-side, no callback, so nothing the Owner does can be saved. */
    public function ownerView(Request $request, string $date): Response|RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        try {
            $this->owners->touch($request->session());
            $owner = $this->owners->current($request->session());
            $shell = OwnerController::presentation($locale, $owner, 'finance-reports');
            abort_unless($this->editor->enabled(), 404, '', self::NO_STORE);
            $version = $this->reports->ownerView($request->session(), $date);
            abort_if($version === null, 404, '', self::NO_STORE);
            $name = (string) DB::connection('mariadb')->table('users')->where('id', $owner->id)->value($locale === 'ar' ? 'display_name_ar' : 'display_name_en');
            $view = $this->editor->viewConfig($version, $version->title, $locale, 'owner-'.$owner->id, $name);

            return response()->view('finance.daily-report.owner-view', $shell + $view + ['date' => $date, 'version' => $version,
                'pageTitle' => __('finance_daily.owner_view_title', ['date' => $date]),
                'languageUrl' => route('owner.finance-reports.daily.view', ['date' => $date, 'lang' => $locale === 'ar' ? 'en' : 'ar'])], 200, self::NO_STORE);
        } catch (OwnerReauthenticationRequired|ValidationException) {
            return redirect()->route('login', ['lang' => $locale]);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('finance_daily_report_owner_unavailable', ['exception' => $error::class]);

            return response()->view('finance.delivery.unavailable', ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr',
                'back' => route('owner.finance-reports.index', ['lang' => $locale])], 503, self::NO_STORE);
        }
    }

    public function ownerDownload(Request $request, string $date): BinaryFileResponse|RedirectResponse
    {
        return $this->serve($request, fn () => $this->reports->ownerDownload($request->session(), $date));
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
            Log::warning('finance_daily_report_unavailable', ['exception' => $error::class]);
            $locale = $this->locale($request);

            return response()->view('finance.delivery.unavailable', ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr',
                'back' => route('staff.home', ['lang' => $locale])], 503, self::NO_STORE);
        }
    }

    /** Private bytes as an attachment, never cached or sniffed; every refusal is a plain 404 that reveals nothing. */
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
            'Content-Security-Policy' => "default-src 'none'; sandbox", 'Referrer-Policy' => 'no-referrer',
            ...($file->unscanned ? ['X-Caesar-File-Scan' => 'unscanned'] : []),
        ])->setPrivate();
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
