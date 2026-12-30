<?php

namespace App\Http\Controllers;

use App\DepartmentReports\DepartmentDailyReports;
use App\Identity\StaffSessions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * DEPARTMENT-DAILY-REPORTS "my daily report" for department writers (staff.daily-report.*). DepartmentDailyReports
 * authorizes the account on every request and computes everything; this controller maps the form's three actions (save the
 * draft, preview, send today's report), the preview's send, the deliberate retry of a failed mail and the downloads. Only
 * text fields, the draft's version and (FIN-V5-29) a Finance writer's chosen workbook IDs are read from the request. A failure logs only the exception class and a reference.
 */
final class DepartmentDailyReportController extends Controller
{
    private const NO_STORE = ['Cache-Control' => 'no-store, private'];

    private const FILE_HEADERS = ['Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'no-referrer'];

    public function __construct(private readonly DepartmentDailyReports $reports, private readonly StaffSessions $sessions) {}

    public function index(Request $request): Response|RedirectResponse
    {
        return $this->screen($request, fn (array $shell): Response => response()->view('department-reports.writer',
            $shell + $this->reports->page($request->session(), $shell['locale']), 200, self::NO_STORE));
    }

    public function preview(Request $request): Response|RedirectResponse
    {
        return $this->screen($request, function (array $shell) use ($request): Response|RedirectResponse {
            try {
                $preview = $this->reports->preview($request->session());
            } catch (ValidationException $error) {
                if ($this->signedOut($error)) {
                    throw $error;
                }

                return redirect()->route('staff.daily-report.index', ['lang' => $shell['locale']])->with('report_error', $this->first($error));
            }

            return response()->view('department-reports.preview', $shell + $preview, 200, self::NO_STORE);
        });
    }

    public function store(Request $request): RedirectResponse
    {
        $locale = $this->locale($request);
        $action = in_array($request->input('action'), ['save', 'preview', 'send'], true) ? $request->input('action') : 'save';

        return $this->command($request, function () use ($request, $locale, $action): RedirectResponse {
            $input = $request->only(['title', 'summary', 'obstacles', 'lock_version']);
            // FIN-V5-29: the form marks that it showed the workbook choice, so an empty choice clears it and no other form does.
            if ($request->input('finance_workbooks_shown') === '1') {
                $input['finance_workbooks'] = $request->input('finance_workbooks', []);
            }
            $saved = $this->reports->save($request->session(), $input);

            return match ($action) {
                'preview' => redirect()->route('staff.daily-report.preview', ['lang' => $locale], 303),
                'send' => $this->sent($locale, $this->reports->send($request->session(), (string) $saved['lock_version'])),
                default => redirect()->route('staff.daily-report.index', ['lang' => $locale], 303)->with('report_status', __('department_reports.saved')),
            };
        }, true);
    }

    public function send(Request $request): RedirectResponse
    {
        return $this->command($request, fn (): RedirectResponse => $this->sent($this->locale($request), $this->reports->send($request->session(), $request->input('lock_version'))));
    }

    public function retry(Request $request, string $id): RedirectResponse
    {
        return $this->command($request, fn (): RedirectResponse => $this->sent($this->locale($request), $this->reports->retry($request->session(), (int) $id)));
    }

    public function show(Request $request, string $id): Response|RedirectResponse
    {
        return $this->screen($request, fn (array $shell): Response => response()->view('department-reports.writer-show',
            $shell + ['report' => $this->reports->writerReport($request->session(), (int) $id)], 200, self::NO_STORE));
    }

    public function file(Request $request, string $id, string $kind): BinaryFileResponse|RedirectResponse|Response
    {
        $locale = $this->locale($request);
        try {
            $file = $this->reports->writerFile($request->session(), (int) $id, $kind);
        } catch (ValidationException) {
            return redirect()->route('login', ['lang' => $locale]);
        } catch (AuthorizationException) {
            abort(404, '', self::NO_STORE);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            return $this->failed($locale, 'department_report_download_failed', $error, 'department_reports.download_failed');
        }

        return response()->download($file['path'], $file['name'], self::FILE_HEADERS + ['Content-Type' => $file['mime']], ResponseHeaderBag::DISPOSITION_ATTACHMENT);
    }

    /** The staff shell (as StaffController builds it), then the screen; an ended session signs in again, a refusal is 404. */
    private function screen(Request $request, callable $screen): Response|RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        try {
            $shell = $this->sessions->transactionAsCurrent($request->session(), fn (object $user): array => ['user' => $user,
                'department' => DB::connection('mariadb')->table('departments')->where('id', $user->current_department_id)->first(),
                'role' => DB::connection('mariadb')->table('roles')->where('id', $user->current_role_id)->value('key')]);
            $this->sessions->touch($request->session());

            return $screen($shell + ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr']);
        } catch (ValidationException) {
            return redirect()->route('login', ['lang' => $locale]);
        } catch (AuthorizationException) {
            abort(404, '', self::NO_STORE);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('department_report_unavailable', ['exception' => $error::class]);

            return response()->view('finance.delivery.unavailable', ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr',
                'back' => route('staff.home', ['lang' => $locale])], 503, self::NO_STORE);
        }
    }

    /** A POST: a refusal returns to the form with its message (and the typed text when $keepInput), a failure with a reference. */
    private function command(Request $request, callable $command, bool $keepInput = false): RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        try {
            return $command();
        } catch (ValidationException $error) {
            if ($this->signedOut($error)) {
                return redirect()->route('login', ['lang' => $locale]);
            }
            $back = redirect()->route('staff.daily-report.index', ['lang' => $locale], 303)->withErrors($error->errors());

            return $keepInput ? $back->withInput($request->only(['title', 'summary', 'obstacles'])) : $back;
        } catch (AuthorizationException) {
            abort(403, '', self::NO_STORE);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            return $this->failed($locale, 'department_report_command_failed', $error, 'department_reports.failed', $keepInput ? $request->only(['title', 'summary', 'obstacles']) : []);
        }
    }

    private function sent(string $locale, array $result): RedirectResponse
    {
        return redirect()->route('staff.daily-report.index', ['lang' => $locale], 303)->with('report_result', $result);
    }

    private function failed(string $locale, string $event, Throwable $error, string $message, array $input = []): RedirectResponse
    {
        $reference = (string) Str::uuid();
        Log::warning($event, ['exception' => $error::class, 'reference' => $reference]);

        return redirect()->route('staff.daily-report.index', ['lang' => $locale], 303)->withInput($input)->with('report_error', __($message, ['reference' => $reference]));
    }

    private function signedOut(ValidationException $error): bool
    {
        return array_intersect(array_keys($error->errors()), ['login', 'session']) !== [];
    }

    private function first(ValidationException $error): string
    {
        return (string) collect($error->errors())->flatten()->first();
    }

    private function locale(Request $request): string
    {
        return $request->query('lang') === 'en' || $request->input('lang') === 'en' ? 'en' : 'ar';
    }
}
