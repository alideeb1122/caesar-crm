<?php

namespace App\Http\Controllers;

use App\Attendance\AttendanceClock;
use App\Attendance\AttendanceDailyReport;
use App\Attendance\AttendanceReads;
use App\Attendance\AttendanceScreens;
use App\Attendance\WorkDate;
use App\Identity\OwnerSessions;
use App\Identity\StaffSessions;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\MessageBag;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * S12-ATT1c attendance screens. Staff routes (staff.attendance.*) clock in/out and read; the Owner's routes (owner.attendance.*)
 * only read. Every command and read goes through AttendanceClock, AttendanceReads and AttendanceScreens, which recheck the real
 * session, role and department themselves; this controller only maps native form fields and query strings to their documented
 * inputs and renders. A failed read is shown as unavailable, never as an empty history or a zero total.
 */
final class AttendanceController extends Controller
{
    private const HEADERS = ['Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer'];

    private const RECORDERS = ['employee', 'department_head'];

    private const COMMAND_FIELDS = ['idempotency_key', 'type', 'session_id', 'version'];

    private const DEFAULT_DAYS = 7;

    /** One opaque reference per request for unexpected failures, shown to the reader and logged with the class. */
    private ?string $reference = null;

    public function __construct(
        private readonly StaffSessions $sessions,
        private readonly OwnerSessions $owners,
        private readonly AttendanceReads $reads,
        private readonly AttendanceClock $clock,
        private readonly AttendanceScreens $screens,
        private readonly AttendanceDailyReport $reports,
    ) {}

    /** The recorder's clock panel, then the scoped session history: own, the head's team, or everyone for HR and the Owner. */
    public function index(Request $request): Response|RedirectResponse
    {
        return $this->screen($request, function (array $shell) use ($request): Response {
            $errors = [];
            $today = $this->today();
            $values = ['from' => $this->field($request, 'from', $this->shift($today, 1 - self::DEFAULT_DAYS), $errors),
                'to' => $this->field($request, 'to', $today, $errors), 'page' => $this->field($request, 'page', '1', $errors)];
            foreach (['from', 'to'] as $field) {
                if (! isset($errors[$field]) && ! $this->workDate($values[$field])) {
                    $errors[$field] = [__('attendance_ui.date_invalid')];
                }
            }
            if (! isset($errors['page']) && (preg_match('/\A[1-9][0-9]{0,3}\z/', $values['page']) !== 1 || (int) $values['page'] > 1000)) {
                $errors['page'] = [__('attendance_ui.page_invalid')];
            }
            $values += $this->person($request, $shell, $errors);
            $session = $request->session();
            $current = $shell['recorder'] ? $this->guarded(fn (): array => $this->reads->current($session)) : null;
            $list = null;
            if ($errors === []) {
                $query = ['from' => $values['from'], 'to' => $values['to'], 'page' => $values['page']] + $this->personQuery($shell, $values);
                try {
                    $list = $this->guarded(fn (): array => $shell['asOwner'] ? $this->reads->sessionsForOwner($session, $query) : $this->reads->sessions($session, $query));
                } catch (ValidationException $error) {
                    if ($this->sessionEnded($error)) {
                        throw $error;
                    }
                    $errors['range'] = [collect($error->errors())->flatten()->first()];
                }
            }
            $rows = is_array($list) ? $list['rows'] : [];
            $names = $this->names($request, $shell, $rows, $values['user']);
            $choices = $this->choices($request, $shell, $values['q']);
            $context = array_filter(['view' => $shell['scope'] === 'team' ? 'team' : '', 'from' => $values['from'], 'to' => $values['to'],
                'user' => $values['user'], 'q' => $values['q'], 'page' => $values['page'] === '1' ? '' : $values['page']], fn (string $value): bool => $value !== '');
            $unavailable = $current === false || $list === false || $names === false || $choices === false;

            // "clock", not "current": the Owner shell already uses $current for its menu page.
            return $this->view('attendance.index', $shell + [
                'clock' => is_array($current) ? $current : null, 'clockUnavailable' => $current === false, 'reference' => $this->reference,
                'auxUnavailable' => $names === false || $choices === false,
                'list' => is_array($list) ? $list : null, 'listUnavailable' => $list === false, 'values' => $values,
                'names' => is_array($names) ? $names : ['users' => [], 'departments' => []], 'choices' => is_array($choices) ? $choices : [],
                'context' => $context, 'filterErrors' => $this->bag($errors), 'commandErrors' => $this->commandErrors($request),
                'forms' => is_array($current) ? $this->forms($request, $current) : [],
                'catalogLanguageUrl' => route($shell['routes'].'index', ['lang' => $shell['otherLocale']] + $context),
            ], $unavailable ? 503 : ($errors === [] ? 200 : 422));
        });
    }

    /** One work day: separate regular and overtime totals; an unknown requirement is undetermined, never zero or complete. */
    public function day(Request $request): Response|RedirectResponse
    {
        return $this->screen($request, function (array $shell) use ($request): Response {
            $errors = [];
            $values = ['work_date' => $this->field($request, 'work_date', $this->today(), $errors)];
            if (! isset($errors['work_date']) && ! $this->workDate($values['work_date'])) {
                $errors['work_date'] = [__('attendance_ui.date_invalid')];
            }
            $values += $this->person($request, $shell, $errors);
            $session = $request->session();
            // HR, the Owner and the head's team view choose a person first; a day without one has no meaning.
            $needsPerson = $shell['scope'] !== 'mine' && $values['user'] === '';
            $summary = null;
            if ($errors === [] && ! $needsPerson) {
                $query = ['work_date' => $values['work_date']] + $this->personQuery($shell, $values);
                try {
                    $summary = $this->guarded(fn (): array => $shell['asOwner'] ? $this->reads->dayForOwner($session, $query) : $this->reads->day($session, $query));
                } catch (ValidationException $error) {
                    if ($this->sessionEnded($error)) {
                        throw $error;
                    }
                    $errors['work_date'] = [collect($error->errors())->flatten()->first()];
                }
            }
            $rows = is_array($summary) ? $summary['sessions'] : [];
            $names = $this->names($request, $shell, $rows, $values['user'], is_array($summary) && $summary['proven_department_id'] !== null ? $summary['work_date'] : null);
            $choices = $this->choices($request, $shell, $values['q'], $this->period($values['work_date'], null));
            $context = array_filter(['view' => $shell['scope'] === 'team' ? 'team' : '', 'work_date' => $values['work_date'],
                'user' => $values['user'], 'q' => $values['q']], fn (string $value): bool => $value !== '');
            $unavailable = $summary === false || $names === false || $choices === false;

            return $this->view('attendance.day', $shell + [
                'summary' => is_array($summary) ? $summary : null, 'summaryUnavailable' => $summary === false, 'needsPerson' => $needsPerson,
                'reference' => $this->reference,
                'auxUnavailable' => $names === false || $choices === false,
                'values' => $values, 'names' => is_array($names) ? $names : ['users' => [], 'departments' => []],
                'choices' => is_array($choices) ? $choices : [], 'context' => $context, 'filterErrors' => $this->bag($errors),
                'catalogLanguageUrl' => route($shell['routes'].'day', ['lang' => $shell['otherLocale']] + $context),
            ], $unavailable ? 503 : ($errors === [] ? 200 : 422));
        });
    }

    /** D-122 monthly summary of one person; an empty day is "no registration" only when proven required, else unknown. */
    public function month(Request $request): Response|RedirectResponse
    {
        return $this->screen($request, function (array $shell) use ($request): Response {
            $errors = [];
            $values = ['month' => $this->field($request, 'month', substr($this->today(), 0, 7), $errors)];
            if (! isset($errors['month']) && (preg_match('/\A[1-9][0-9]{3}-(0[1-9]|1[0-2])\z/', $values['month']) !== 1 || ! $this->workDate($values['month'].'-01'))) {
                $errors['month'] = [__('attendance_reports.month_invalid')];
            }
            $values += $this->person($request, $shell, $errors);
            $session = $request->session();
            $needsPerson = $shell['scope'] !== 'mine' && $values['user'] === '';
            $month = null;
            $query = [];
            if ($errors === [] && ! $needsPerson) {
                $query = ['month' => $values['month']] + $this->personQuery($shell, $values);
                try {
                    $month = $this->guarded(fn (): array => $shell['asOwner'] ? $this->reads->monthForOwner($session, $query) : $this->reads->month($session, $query));
                } catch (ValidationException $error) {
                    if ($this->sessionEnded($error)) {
                        throw $error;
                    }
                    $errors['month'] = [collect($error->errors())->flatten()->first()];
                }
            }
            $proven = is_array($month) ? array_values(array_filter($month['days'], fn (array $day): bool => $day['proven_department_id'] !== null)) : [];
            $names = $this->names($request, $shell, [], $values['user'], $proven === [] ? null : $proven[0]['work_date']);
            $choices = $this->choices($request, $shell, $values['q'], $this->period(null, $values['month']));
            $context = array_filter(['view' => $shell['scope'] === 'team' ? 'team' : '', 'month' => $values['month'],
                'user' => $values['user'], 'q' => $values['q']], fn (string $value): bool => $value !== '');
            $unavailable = $month === false || $names === false || $choices === false;

            return $this->view('attendance.month', $shell + [
                'month' => is_array($month) ? $month : null, 'monthUnavailable' => $month === false, 'needsPerson' => $needsPerson,
                'reference' => $this->reference, 'auxUnavailable' => $names === false || $choices === false,
                'values' => $values, 'names' => is_array($names) ? $names : ['users' => [], 'departments' => []],
                'choices' => is_array($choices) ? $choices : [], 'context' => $context, 'filterErrors' => $this->bag($errors),
                'exportForm' => $this->exportForm($request, ['kind' => 'monthly', 'month' => $values['month']]
                    + (isset($query['user_id']) ? ['user' => (string) $query['user_id']] : []) + ($shell['scope'] === 'team' ? ['view' => 'team'] : [])),
                'catalogLanguageUrl' => route($shell['routes'].'month', ['lang' => $shell['otherLocale']] + $context),
            ], $unavailable ? 503 : ($errors === [] ? 200 : 422));
        });
    }

    /** D-122 daily report over people with a visible session or proven required on one work day; heads, HR and the Owner only. */
    public function report(Request $request): Response|RedirectResponse
    {
        return $this->screen($request, function (array $shell) use ($request): Response {
            if ($shell['viewer']->role === 'employee') {
                return $this->message($shell, 'attendance_ui.denied', 403);
            }
            $errors = [];
            $values = ['work_date' => $this->field($request, 'work_date', $this->today(), $errors), 'page' => $this->field($request, 'page', '1', $errors)];
            if (! isset($errors['work_date']) && ! $this->workDate($values['work_date'])) {
                $errors['work_date'] = [__('attendance_ui.date_invalid')];
            }
            if (! isset($errors['page']) && (preg_match('/\A[1-9][0-9]{0,3}\z/', $values['page']) !== 1 || (int) $values['page'] > 1000)) {
                $errors['page'] = [__('attendance_ui.page_invalid')];
            }
            $session = $request->session();
            $report = null;
            if ($errors === []) {
                $query = ['work_date' => $values['work_date'], 'page' => $values['page']];
                $report = $this->guarded(fn (): array => $shell['asOwner'] ? $this->reports->forOwner($session, $query) : $this->reports->forStaff($session, $query));
            }
            $rows = is_array($report) ? array_merge(...array_column($report['days'], 'sessions') ?: [[]]) : [];
            $users = is_array($report) ? array_column($report['days'], 'user_id') : [];
            $departments = [...array_column($rows, 'department_id'), ...(is_array($report) ? array_filter(array_column($report['days'], 'proven_department_id')) : [])];
            $names = $rows === [] && $users === [] ? ['users' => [], 'departments' => []]
                : $this->guarded(fn (): array => $this->screens->names($session, $shell['asOwner'], false, $users, $departments, $values['work_date']));
            $context = ['work_date' => $values['work_date']] + ($values['page'] === '1' ? [] : ['page' => $values['page']]);
            $unavailable = $report === false || $names === false;

            return $this->view('attendance.report', $shell + [
                'report' => is_array($report) && is_array($names) ? $report : null, 'reportUnavailable' => $unavailable, 'reference' => $this->reference,
                'values' => $values, 'names' => is_array($names) ? $names : ['users' => [], 'departments' => []], 'filterErrors' => $this->bag($errors),
                'exportForm' => $this->exportForm($request, ['kind' => 'daily', 'work_date' => $values['work_date']]),
                'catalogLanguageUrl' => route($shell['routes'].'report', ['lang' => $shell['otherLocale']] + $context),
            ], $unavailable ? 503 : ($errors === [] ? 200 : 422));
        });
    }

    public function clockIn(Request $request): RedirectResponse|JsonResponse
    {
        return $this->command($request, 'clock_in', fn (): array => $this->clock->clockIn($request->session(), $this->key($request), ['type' => $request->input('type')]));
    }

    /** The fixed intent of the shown session: its ID, the version it was shown at and its type. */
    public function clockOut(Request $request): RedirectResponse|JsonResponse
    {
        return $this->command($request, 'clock_out', fn (): array => $this->clock->clockOut($request->session(), $this->key($request), [
            'session_id' => $request->input('session_id'), 'version' => $request->input('version'), 'type' => $request->input('type'),
        ]));
    }

    /** The actor's own attempt after an unknown network result; null means not applied yet, never proof it will not be. */
    public function attempt(Request $request): JsonResponse
    {
        app()->setLocale($this->locale($request));
        $command = $request->query('command');
        $key = $request->query('key');
        try {
            $outcome = $this->clock->attempt($request->session(), is_string($command) ? $command : '', is_string($key) ? $key : '');
        } catch (Throwable $error) {
            return $this->jsonError($error, 'attendance_attempt_unavailable');
        }
        if ($outcome !== null) {
            $request->session()->flash('status', __('attendance_ui.recorded'));
        }

        return response()->json(['outcome' => $outcome], 200, self::HEADERS);
    }

    /**
     * Bounded person choices for the searchable history filter (HR, the Owner and heads); AttendanceScreens rechecks the
     * session and limits them to people with attendance rows the viewer may already see. An employee is refused there.
     */
    public function options(Request $request): JsonResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        $search = $request->query('q');
        $search = is_string($search) ? trim($search) : '';
        if (mb_strlen($search) < 2 || mb_strlen($search) > 100) {
            return response()->json(['message' => __('attendance_ui.search_short')], 422, self::HEADERS);
        }
        try {
            $workDate = $request->query('work_date');
            $month = $request->query('month');
            $rows = $this->screens->choices($request->session(), $this->asOwner($request), $search,
                $this->period(is_string($workDate) ? $workDate : null, is_string($month) ? $month : null));
        } catch (Throwable $error) {
            return $this->jsonError($error, 'attendance_options_unavailable');
        }

        return response()->json(['items' => array_map(fn (object $row): array => ['id' => (int) $row->id, 'label' => self::label($row, $locale)], $rows)],
            200, self::HEADERS);
    }

    /** "name · code" in the reader's language, falling back to the other language. */
    public static function label(?object $row, string $locale): string
    {
        if ($row === null) {
            return __('attendance_ui.unknown');
        }
        $isUser = property_exists($row, 'account_code');
        [$ar, $en] = $isUser ? [$row->display_name_ar, $row->display_name_en] : [$row->name_ar, $row->name_en];
        $name = ($locale === 'ar' ? $ar : $en) ?: ($ar ?: $en);

        return $name.' · '.($isUser ? $row->account_code : $row->code);
    }

    /**
     * Runs one clock command. JSON callers get the frozen result or a definite refusal; anything else is an unknown outcome
     * the script keeps pending under the same key. Native forms return to the panel (PRG) with the same key on failure.
     */
    private function command(Request $request, string $command, callable $action): RedirectResponse|JsonResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        $json = $request->expectsJson();
        $back = route('staff.attendance.index', ['lang' => $locale]).'#attendance-clock';
        $input = ['command' => $command];
        foreach (self::COMMAND_FIELDS as $field) {
            if (is_string($request->input($field))) {
                $input[$field] = mb_substr($request->input($field), 0, 64);
            }
        }
        try {
            $result = $action();
        } catch (ValidationException $error) {
            if ($this->sessionEnded($error)) {
                return $json ? response()->json(['message' => __('login.reauthenticate')], 401, self::HEADERS) : redirect()->route('login', ['lang' => $locale]);
            }
            $message = collect($error->errors())->flatten()->first();

            return $json ? response()->json(['message' => $message, 'refused' => true, 'field' => array_key_first($error->errors())], 422, self::HEADERS)
                : redirect()->to($back, 303)->withErrors(['command' => [$message]])->withInput($input);
        } catch (AuthorizationException) {
            return $json ? response()->json(['message' => __('attendance_ui.denied')], 403, self::HEADERS) : abort(403, '', self::HEADERS);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            $reference = $this->failed($error, 'attendance_command_unavailable');
            $suffix = ' '.__('attendance_ui.reference', ['reference' => $reference]);

            return $json ? response()->json(['message' => __('attendance_ui.outcome_unknown').$suffix, 'unknown' => true, 'reference' => $reference], 503, self::HEADERS)
                : redirect()->to($back, 303)->withErrors(['command' => [__('attendance_ui.outcome_unknown_native').$suffix]])->withInput($input);
        }
        $message = __($result['replayed'] ? 'attendance_ui.replayed' : 'attendance_ui.'.($command === 'clock_in' ? 'clocked_in' : 'clocked_out'));
        $request->session()->flash('status', $message);

        return $json ? response()->json(['message' => $message] + $result, 200, self::HEADERS) : redirect()->to($back, 303);
    }

    /**
     * Each clock form carries its own attempt key. A rejected or unknown submission returns with its input, so the form with
     * the same intent keeps the same key and a repeat is a replay, never a second movement.
     */
    private function forms(Request $request, array $current): array
    {
        $old = $request->session()->getOldInput();
        $open = $current['open'];
        $intents = $open === null
            ? ['regular' => ['command' => 'clock_in', 'type' => 'regular']] + ($current['overtime_allowed'] ? ['overtime' => ['command' => 'clock_in', 'type' => 'overtime']] : [])
            : ['out' => ['command' => 'clock_out', 'session_id' => (string) $open['id'], 'version' => (string) $open['version'], 'type' => $open['session_type']]];
        $forms = [];
        foreach ($intents as $name => $intent) {
            $same = array_intersect_key($old, $intent) == $intent && is_string($old['idempotency_key'] ?? null) && preg_match('/\A[A-Za-z0-9-]{16,64}\z/', $old['idempotency_key']) === 1;
            $forms[$name] = $intent + ['idempotency_key' => $same ? $old['idempotency_key'] : bin2hex(random_bytes(16))];
        }

        return $forms;
    }

    /**
     * The export disclosure of one shown report (ATT6-INTEGRATION): the report's fixed fields and a fresh attempt key. A refused
     * or unknown export returns with its input, so the same report keeps the same key and a repeat replays the first request.
     */
    private function exportForm(Request $request, array $fields): array
    {
        $old = $request->session()->getOldInput();
        $same = array_intersect_key($old, $fields + ['user' => '', 'view' => '']) == $fields && is_string($old['idempotency_key'] ?? null)
            && preg_match('/\A[A-Za-z0-9-]{16,64}\z/', $old['idempotency_key']) === 1;
        $errors = $request->session()->get('errors');

        return ['kind' => $fields['kind'], 'fields' => $fields, 'idempotency_key' => $same ? $old['idempotency_key'] : bin2hex(random_bytes(16)),
            'format' => $same && in_array($old['format'] ?? null, ['pdf', 'xlsx'], true) ? $old['format'] : 'xlsx',
            'errors' => $errors instanceof ViewErrorBag ? $errors->getBag('export') : new MessageBag];
    }

    /** The person filter of HR, the Owner and the head's team view; a malformed identifier is a field error, not "everyone". */
    private function person(Request $request, array $shell, array &$errors): array
    {
        if ($shell['scope'] === 'mine') {
            return ['user' => '', 'q' => ''];
        }
        $user = $this->field($request, 'user', '', $errors);
        if ($user !== '' && ! isset($errors['user']) && preg_match('/\A[1-9][0-9]{0,17}\z/', $user) !== 1) {
            $errors['user'] = [__('attendance_ui.user_invalid')];
        }
        $search = $request->query('q');

        return ['user' => $user, 'q' => is_string($search) ? mb_substr(trim($search), 0, 100) : ''];
    }

    /** A head's personal history names the head explicitly; the team view never falls back to it. */
    private function personQuery(array $shell, array $values): array
    {
        if ($shell['scope'] === 'mine') {
            return $shell['viewer']->role === 'department_head' ? ['user_id' => $shell['viewer']->id] : [];
        }

        return $values['user'] === '' ? [] : ['user_id' => $values['user']];
    }

    /** $provenDate: a date the read proved the person required, so the name also resolves through that proof only. */
    private function names(Request $request, array $shell, array $rows, string $user, ?string $provenDate = null): array|false
    {
        $users = array_column($rows, 'user_id');
        if ($user !== '' && preg_match('/\A[1-9][0-9]{0,17}\z/', $user) === 1) {
            $users[] = (int) $user;
        }

        return $this->guarded(fn (): array => $this->screens->names($request->session(), $shell['asOwner'], $shell['scope'] === 'mine',
            $users, array_column($rows, 'department_id'), $provenDate));
    }

    private function choices(Request $request, array $shell, string $search, array $period = []): array|false|null
    {
        return $shell['scope'] === 'mine' ? null : $this->guarded(fn (): array => $this->screens->choices($request->session(), $shell['asOwner'], $search, $period));
    }

    /**
     * The dates of a report screen's period (one work date or the days of one month) for its person choices; an invalid or
     * missing period gives none, so the choices stay session-based.
     */
    private function period(?string $workDate, ?string $month): array
    {
        if ($workDate !== null) {
            return $this->workDate($workDate) ? [$workDate] : [];
        }
        if ($month === null || preg_match('/\A[1-9][0-9]{3}-(0[1-9]|1[0-2])\z/', $month) !== 1 || ! $this->workDate($month.'-01')) {
            return [];
        }
        $dates = [];
        for ($date = new DateTimeImmutable($month.'-01'); $date->format('Y-m') === $month && $this->workDate($date->format('Y-m-d')); $date = $date->modify('+1 day')) {
            $dates[] = $date->format('Y-m-d');
        }

        return $dates;
    }

    /** Shell, current attendance viewer, then the screen; an ended session goes to login, an ineligible account sees 403. */
    private function screen(Request $request, callable $action): Response|RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        $shell = null;
        try {
            $shell = $this->shell($request, $locale);
            $viewer = $this->screens->viewer($request->session(), $shell['asOwner']);
            $shell['viewer'] = $viewer;
            $shell['scope'] = match ($viewer->role) {
                'employee' => 'mine', 'department_head' => $request->query('view') === 'team' ? 'team' : 'mine', default => 'all',
            };
            // The read contract treats the head's explicit own ID as personal history across departments.
            // Label that scope honestly instead of presenting personal history as a department report.
            if ($viewer->role === 'department_head' && $request->query('user') === (string) $viewer->id) {
                $shell['scope'] = 'mine';
            }
            $shell['recorder'] = ! $shell['asOwner'] && in_array($viewer->role, self::RECORDERS, true);

            return $action($shell);
        } catch (ValidationException $error) {
            if ($this->sessionEnded($error) || $shell === null || ! isset($shell['viewer'])) {
                return redirect()->route('login', ['lang' => $locale]);
            }

            return $this->message($shell, 'attendance_ui.range_invalid', 422);
        } catch (AuthorizationException) {
            return $shell === null ? redirect()->route('login', ['lang' => $locale]) : $this->message($shell, 'attendance_ui.denied', 403);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            if ($shell === null) {
                throw $error;
            }
            $this->failed($error, 'attendance_read_unavailable');

            return $this->message($shell, 'attendance_ui.unavailable', 503);
        }
    }

    /** Logs an unexpected failure by class and one opaque reference only (no SQL, payload or message), shown to the reader. */
    private function failed(Throwable $error, string $log): string
    {
        $this->reference ??= (string) Str::uuid();
        Log::warning($log, ['exception' => $error::class, 'reference' => $this->reference]);

        return $this->reference;
    }

    /** The same staff and Owner shells as the calendar screens, after the same current-session checks. */
    private function shell(Request $request, string $locale): array
    {
        $common = ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'otherLocale' => $locale === 'ar' ? 'en' : 'ar',
            'routes' => $this->routes($request), 'pageTitle' => __('attendance_ui.title'), 'catalogTitle' => __('attendance_ui.title')];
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

    /** Runs a read; an unexpected failure is logged by class only and reported as unavailable (false), never as empty. */
    private function guarded(callable $read): mixed
    {
        try {
            return $read();
        } catch (ValidationException|AuthorizationException|HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            $this->failed($error, 'attendance_read_unavailable');

            return false;
        }
    }

    private function message(array $shell, string $key, int $status): Response
    {
        return $this->view('attendance.message', $shell + ['messageKey' => $key, 'reference' => $this->reference, 'errors' => new ViewErrorBag], $status);
    }

    private function jsonError(Throwable $error, string $log): JsonResponse
    {
        if ($error instanceof ValidationException && $this->sessionEnded($error)) {
            return response()->json(['message' => __('login.reauthenticate')], 401, self::HEADERS);
        }
        if ($error instanceof ValidationException) {
            return response()->json(['message' => collect($error->errors())->flatten()->first()], 422, self::HEADERS);
        }
        if ($error instanceof AuthorizationException) {
            return response()->json(['message' => __('attendance_ui.denied')], 403, self::HEADERS);
        }
        $reference = $this->failed($error, $log);

        return response()->json(['message' => __('attendance_ui.check_failed').' '.__('attendance_ui.reference', ['reference' => $reference]),
            'reference' => $reference], 503, self::HEADERS);
    }

    private function commandErrors(Request $request): MessageBag
    {
        $bag = $request->session()->get('errors');

        return $bag instanceof ViewErrorBag ? $bag->getBag('default') : new MessageBag;
    }

    private function sessionEnded(ValidationException $error): bool
    {
        return array_intersect(array_keys($error->errors()), ['login', 'session']) !== [];
    }

    /** A query field as submitted (bounded for redisplay); an array or other non-string is a field error, not the default. */
    private function field(Request $request, string $name, string $default, array &$errors): string
    {
        $value = $request->query($name);
        if ($value === null) {
            return $default;
        }
        if (! is_string($value)) {
            $errors[$name] = [__('attendance_ui.'.($name === 'user' ? 'user' : ($name === 'page' ? 'page' : 'date')).'_invalid')];

            return '';
        }

        return mb_substr(trim($value), 0, 40);
    }

    private function workDate(string $value): bool
    {
        try {
            WorkDate::bounds($value);

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    private function key(Request $request): string
    {
        $key = $request->input('idempotency_key');

        return is_string($key) ? $key : '';
    }

    /** The current Damascus work date from the server clock (D-118 06:00 boundary). */
    private function today(): string
    {
        return WorkDate::of(Date::now('UTC')->toDateTimeImmutable());
    }

    private function shift(string $date, int $days): string
    {
        return (new DateTimeImmutable($date, new DateTimeZone('UTC')))->modify($days.' days')->format('Y-m-d');
    }

    private function view(string $view, array $data, int $status = 200): Response
    {
        return response()->view($view, $data, $status, self::HEADERS);
    }

    private function bag(array $errors): ViewErrorBag
    {
        return (new ViewErrorBag)->put('default', new MessageBag($errors));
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
