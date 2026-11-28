<?php

namespace App\Http\Controllers;

use App\Attendance\Exports\AttendanceExportRequests;
use App\Attendance\Exports\AttendanceExportUnavailable;
use App\Attendance\Exports\AttendanceExportWorker;
use App\Attendance\Exports\AttendanceWorkbookExport;
use App\Attendance\WorkDate;
use App\Identity\OwnerSessions;
use App\Identity\StaffSessions;
use DateTimeImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\MessageBag;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * ATT6-INTEGRATION manual attendance exports for staff (staff.attendance.exports.*) and the Owner (owner.attendance.exports.*).
 * AttendanceExportRequests rechecks the real session, role and department of every request, list, retry and download, and
 * keeps each request its requester's own; this controller only maps native form fields to its documented input, works a
 * small fresh request directly (AttendanceExportWorker::runDirect) and renders. A request it cannot finish in time keeps
 * its place in the background queue; nothing is shown as ready before it is, and a refused or unknown outcome keeps the
 * form's attempt key so a repeat replays instead of asking twice.
 */
final class AttendanceExportController extends Controller
{
    private const HEADERS = ['Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer'];

    /** Seconds the creating request may spend capturing before the export continues in the background instead. */
    private const DIRECT_SECONDS = 10.0;

    private const MIME = ['pdf' => 'application/pdf', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];

    private ?string $reference = null;

    public function __construct(
        private readonly StaffSessions $sessions,
        private readonly OwnerSessions $owners,
        private readonly AttendanceExportRequests $exports,
        private readonly AttendanceExportWorker $worker,
        private readonly AttendanceWorkbookExport $workbooks,
    ) {}

    public function store(Request $request): RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        $routes = $this->routes($request);
        $fields = [];
        foreach (['kind', 'work_date', 'month', 'user', 'view', 'format', 'idempotency_key'] as $field) {
            if (is_string($request->input($field))) {
                $fields[$field] = mb_substr($request->input($field), 0, 64);
            }
        }
        $kind = $fields['kind'] ?? null;
        $back = route($routes.($kind === 'monthly' ? 'month' : 'report'), ['lang' => $locale] + array_intersect_key($fields,
            array_flip($kind === 'monthly' ? ['month', 'user', 'view'] : ['work_date']))).'#attendance-export';
        $input = ['kind' => $request->input('kind'), 'format' => $request->input('format'), 'locale' => $locale]
            + ($kind === 'monthly' ? ['month' => $request->input('month')] + ($request->filled('user') ? ['user_id' => $request->input('user')] : [])
                : ['work_date' => $request->input('work_date')]);
        try {
            $result = $this->exports->request($request->session(), $this->asOwner($request), (string) ($fields['idempotency_key'] ?? ''), $input);
        } catch (ValidationException $error) {
            if ($this->sessionEnded($error)) {
                return redirect()->route('login', ['lang' => $locale]);
            }

            return redirect()->to($back, 303)->withErrors(['export' => [collect($error->errors())->flatten()->first()]], 'export')->withInput($fields);
        } catch (AuthorizationException) {
            abort(403, '', self::HEADERS);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            $reference = $this->failed($error, 'attendance_export_request_unavailable');

            return redirect()->to($back, 303)->withErrors(['export' => [__('attendance_exports.outcome_unknown').' '.__('attendance_ui.reference', ['reference' => $reference])]], 'export')
                ->withInput($fields);
        }
        $outcome = null;
        if ($result['direct']) {
            try {
                $outcome = $this->worker->runDirect($result['id'], self::DIRECT_SECONDS);
            } catch (Throwable $error) {
                // The request is recorded; the scheduled worker takes it after its grace time. Its page shows the state.
                $this->failed($error, 'attendance_export_direct_unavailable');
            }
        }
        // A ready file is one download link away on its own page: the form's page changes, so its busy state never sticks.
        if ($outcome === 'failed' && ! $result['replayed']) {
            $request->session()->flash('export_error', __('attendance_exports.failed_now'));
        } else {
            $request->session()->flash('status', __(match (true) {
                $result['replayed'] => 'attendance_exports.replayed',
                $outcome === 'ready' => 'attendance_exports.ready_now',
                default => 'attendance_exports.queued',
            }));
        }

        return redirect()->route($routes.'exports.show', ['id' => $result['id'], 'lang' => $locale], 303);
    }

    /**
     * HR-ATT-WORKBOOK: the company workbook of HR and the Owner, generated within this request and sent as an attachment;
     * the file is removed once sent. A refused or failed attempt returns to the form with its message.
     */
    public function workbook(Request $request): BinaryFileResponse|RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        $fields = [];
        foreach (['mode', 'month', 'start', 'end'] as $field) {
            if (is_string($request->input($field))) {
                $fields[$field] = mb_substr($request->input($field), 0, 64);
            }
        }
        $back = route($this->routes($request).'exports.index', ['lang' => $locale]).'#attendance-workbook';
        $input = ['mode' => $request->input('mode'), 'locale' => $locale]
            + ($request->input('mode') === 'monthly' ? ['month' => $request->input('month')] : ['start' => $request->input('start'), 'end' => $request->input('end')]);
        try {
            $file = $this->workbooks->generate($request->session(), $this->asOwner($request), $input);
        } catch (ValidationException $error) {
            if ($this->sessionEnded($error)) {
                return redirect()->route('login', ['lang' => $locale]);
            }

            return redirect()->to($back, 303)->withErrors(['workbook' => [collect($error->errors())->flatten()->first()]], 'workbook')->withInput($fields);
        } catch (AuthorizationException) {
            abort(403, '', self::HEADERS);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            $reference = $this->failed($error, 'attendance_workbook_unavailable');

            return redirect()->to($back, 303)->withErrors(['workbook' => [__('attendance_exports.workbook.failed').' '.__('attendance_ui.reference', ['reference' => $reference])]], 'workbook')
                ->withInput($fields);
        }

        return response()->download($file['path'], $file['name'], self::HEADERS + ['Content-Type' => self::MIME['xlsx'], 'X-Content-Type-Options' => 'nosniff'],
            ResponseHeaderBag::DISPOSITION_ATTACHMENT)->deleteFileAfterSend();
    }

    public function index(Request $request): Response|RedirectResponse
    {
        return $this->screen($request, function (array $shell) use ($request): Response {
            $page = $request->query('page', '1');
            if (! is_string($page) || preg_match('/\A[1-9][0-9]{0,3}\z/', $page) !== 1 || (int) $page > 1000) {
                $page = '1';
            }
            $list = $this->guarded(fn (): array => $this->exports->page($request->session(), $shell['asOwner'], (int) $page));

            return $this->view('attendance.exports.index', $shell + ['list' => is_array($list) ? $list : null, 'reference' => $this->reference,
                'workbook' => in_array($shell['role'], ['hr', 'owner'], true) ? $this->workbookForm($request) : null,
                'catalogLanguageUrl' => route($shell['routes'].'exports.index', ['lang' => $shell['otherLocale']] + ($page === '1' ? [] : ['page' => $page]))],
                $list === false ? 503 : 200);
        });
    }

    public function show(Request $request, string $id): Response|RedirectResponse
    {
        return $this->screen($request, function (array $shell) use ($request, $id): Response {
            $export = $this->guarded(fn (): array => $this->exports->show($request->session(), $shell['asOwner'], (int) $id));

            return $this->view('attendance.exports.show', $shell + ['export' => is_array($export) ? $export : null, 'reference' => $this->reference,
                'catalogLanguageUrl' => route($shell['routes'].'exports.show', ['id' => (int) $id, 'lang' => $shell['otherLocale']])], $export === false ? 503 : 200);
        });
    }

    public function retry(Request $request, string $id): RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        $show = route($this->routes($request).'exports.show', ['id' => (int) $id, 'lang' => $locale]);
        try {
            $result = $this->exports->retry($request->session(), $this->asOwner($request), (int) $id);
        } catch (ValidationException $error) {
            if ($this->sessionEnded($error)) {
                return redirect()->route('login', ['lang' => $locale]);
            }

            return redirect()->to($show, 303)->with('export_error', collect($error->errors())->flatten()->first());
        } catch (AuthorizationException) {
            abort(404, '', self::HEADERS);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            $reference = $this->failed($error, 'attendance_export_retry_unavailable');

            return redirect()->to($show, 303)->with('export_error', __('attendance_exports.outcome_unknown').' '.__('attendance_ui.reference', ['reference' => $reference]));
        }

        return redirect()->to($show, 303)->with('status', __($result === 'queued' ? 'attendance_exports.retried' : 'attendance_exports.already_queued'));
    }

    /** The requester's own ready file, after the service rechecked everything and verified the exact bytes. */
    public function download(Request $request, string $id): BinaryFileResponse|RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        $show = route($this->routes($request).'exports.show', ['id' => (int) $id, 'lang' => $locale]);
        try {
            $file = $this->exports->download($request->session(), $this->asOwner($request), (int) $id);
        } catch (ValidationException $error) {
            if ($this->sessionEnded($error)) {
                return redirect()->route('login', ['lang' => $locale]);
            }
            throw $error;
        } catch (AuthorizationException) {
            abort(404, '', self::HEADERS);
        } catch (AttendanceExportUnavailable $error) {
            return redirect()->to($show, 303)->with('export_error', __('attendance_exports.unavailable_'.$error->reason));
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            $reference = $this->failed($error, 'attendance_export_download_unavailable');

            return redirect()->to($show, 303)->with('export_error', __('attendance_exports.download_failed').' '.__('attendance_ui.reference', ['reference' => $reference]));
        }

        return response()->download($file['path'], $file['name'], self::HEADERS + ['Content-Type' => self::MIME[$file['format']], 'X-Content-Type-Options' => 'nosniff'],
            ResponseHeaderBag::DISPOSITION_ATTACHMENT);
    }

    /** The workbook form's values: the last submitted ones after a refusal, else the current Damascus month. */
    private function workbookForm(Request $request): array
    {
        $old = $request->session()->getOldInput();
        $errors = $request->session()->get('errors');
        $month = substr(WorkDate::of(new DateTimeImmutable('now')), 0, 7);
        $value = fn (string $field, string $default): string => is_string($old[$field] ?? null) ? $old[$field] : $default;

        return ['mode' => $value('mode', 'monthly') === 'custom' ? 'custom' : 'monthly', 'month' => $value('month', $month),
            'start' => $value('start', $month.'-01'), 'end' => $value('end', WorkDate::of(new DateTimeImmutable('now'))),
            'errors' => $errors instanceof ViewErrorBag ? $errors->getBag('workbook') : new MessageBag];
    }

    /** Shell then the screen; an ended session goes to login, another person's request is not confirmed to exist. */
    private function screen(Request $request, callable $action): Response|RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        $shell = null;
        try {
            $shell = $this->shell($request, $locale);

            return $action($shell);
        } catch (ValidationException $error) {
            if ($this->sessionEnded($error) || $shell === null) {
                return redirect()->route('login', ['lang' => $locale]);
            }
            throw $error;
        } catch (AuthorizationException) {
            if ($shell === null) {
                return redirect()->route('login', ['lang' => $locale]);
            }
            abort(404, '', self::HEADERS);
        }
    }

    /** The attendance screens' staff and Owner shells, after the same current-session checks. */
    private function shell(Request $request, string $locale): array
    {
        $common = ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'otherLocale' => $locale === 'ar' ? 'en' : 'ar',
            'routes' => $this->routes($request), 'pageTitle' => __('attendance_exports.title'), 'catalogTitle' => __('attendance_exports.title')];
        if ($this->asOwner($request)) {
            $this->owners->touch($request->session());

            return OwnerController::presentation($locale, $this->owners->current($request->session()), 'attendance') + $common + [
                'role' => 'owner', 'asOwner' => true, 'shellLayout' => 'owner.layout',
            ];
        }
        $shell = $this->sessions->transactionAsCurrent($request->session(), fn (object $user): array => [
            'user' => $user,
            'department' => DB::connection('mariadb')->table('departments')->where('id', $user->current_department_id)->first(),
            'role' => DB::connection('mariadb')->table('roles')->where('id', $user->current_role_id)->value('key'),
        ]);
        $this->sessions->touch($request->session());

        return $shell + $common + ['asOwner' => false, 'shellLayout' => 'staff.layout'];
    }

    /** Runs a read; an unexpected failure is logged by class only and shown as unavailable (false), never as empty. */
    private function guarded(callable $read): mixed
    {
        try {
            return $read();
        } catch (ValidationException|AuthorizationException|HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            $this->failed($error, 'attendance_export_read_unavailable');

            return false;
        }
    }

    private function failed(Throwable $error, string $log): string
    {
        $this->reference ??= (string) Str::uuid();
        Log::warning($log, ['exception' => $error::class, 'reference' => $this->reference]);

        return $this->reference;
    }

    private function sessionEnded(ValidationException $error): bool
    {
        return array_intersect(array_keys($error->errors()), ['login', 'session']) !== [];
    }

    private function view(string $view, array $data, int $status): Response
    {
        return response()->view($view, $data, $status, self::HEADERS);
    }

    private function asOwner(Request $request): bool
    {
        return $request->routeIs('owner.attendance.*');
    }

    private function routes(Request $request): string
    {
        return $this->asOwner($request) ? 'owner.attendance.' : 'staff.attendance.';
    }

    private function locale(Request $request): string
    {
        return $request->query('lang') === 'en' ? 'en' : 'ar';
    }
}
