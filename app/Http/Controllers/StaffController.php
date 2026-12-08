<?php

namespace App\Http\Controllers;

use App\Attendance\AttendanceDaySummaries;
use App\Attendance\AttendanceToday;
use App\Complaints\ComplaintAccess;
use App\Complaints\EmployeeComplaints;
use App\Dashboards\DashboardHome;
use App\Dashboards\ExecutiveSummary;
use App\DepartmentReports\DepartmentDailyReports;
use App\DepartmentReports\DepartmentReportAccess;
use App\Finance\FinanceDailyReports;
use App\Finance\FinanceInbox;
use App\Finance\FinanceWorkspaceAccess;
use App\Identity\StaffSessions;
use App\Notifications\NotificationCenter;
use App\Reservations\ReservationWorkspace;
use App\Reservations\TicketCreatorAccess;
use App\Visa\VisaRequestSearch;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Throwable;

final class StaffController extends Controller
{
    public function __construct(private readonly StaffSessions $sessions) {}

    public function home(Request $request): Response|RedirectResponse
    {
        return $this->page($request, 'home');
    }

    public function sessions(Request $request): Response|RedirectResponse
    {
        return $this->page($request, 'sessions');
    }

    public function logout(Request $request): RedirectResponse
    {
        $this->sessions->logout($request->session());

        return redirect()->route('login', ['lang' => $this->locale($request)]);
    }

    public function revoke(Request $request, string $id): RedirectResponse
    {
        app()->setLocale($this->locale($request));
        try {
            $this->sessions->revokeOwn($request->session(), (int) $id);
        } catch (ValidationException $error) {
            return redirect()->route(isset($error->errors()['login']) ? 'login' : 'staff.sessions', ['lang' => $this->locale($request)])->withErrors($error->errors());
        }

        return redirect()->route('staff.sessions', ['lang' => $this->locale($request)])->with('status', __('owner.revoked'));
    }

    public function revokeAll(Request $request): RedirectResponse
    {
        try {
            $this->sessions->revokeAll($request->session());
        } catch (ValidationException) {
            // Stale sessions cannot revoke anything; return safely to sign-in.
        }

        return redirect()->route('login', ['lang' => $this->locale($request)]);
    }

    public function status(Request $request): HttpResponse
    {
        try {
            return response()->json($this->sessions->status($request->session()));
        } catch (ValidationException) {
            return response()->json(['message' => __('login.reauthenticate')], 401);
        }
    }

    public function activity(Request $request): HttpResponse
    {
        try {
            $this->sessions->touch($request->session());

            return response()->json($this->sessions->status($request->session()));
        } catch (ValidationException) {
            return response()->json(['message' => __('login.reauthenticate')], 401);
        }
    }

    private function page(Request $request, string $view): Response|RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        try {
            $data = $this->sessions->transactionAsCurrent($request->session(), function (object $user): array {
                return [
                    'user' => $user,
                    'department' => DB::connection('mariadb')->table('departments')->where('id', $user->current_department_id)->first(),
                    'role' => DB::connection('mariadb')->table('roles')->where('id', $user->current_role_id)->value('key'),
                ];
            });
            $data['sessions'] = $view === 'sessions' ? $this->sessions->listOwn($request->session()) : [];
            $data['visaSummary'] = $view === 'home' ? $this->visaSummary($request, $data) : null;
            $data['reminderSummary'] = $view === 'home' ? $this->reminderSummary($request, $data) : null;
            $data['reservationSummary'] = $view === 'home' ? $this->reservationSummary($request, $data) : null;
            $data['financeAttention'] = $view === 'home' ? $this->financeAttention($request, $data) : null;
            $data['financeInbox'] = $view === 'home' ? $this->financeInbox($request, $data) : null;
            $data['financeUnread'] = is_array($data['financeInbox']) ? $data['financeInbox'] : null;
            $data['financeDaily'] = $view === 'home' ? $this->financeDaily($request, $data) : null;
            $data['financeRecent'] = $view === 'home' && is_array($data['financeInbox']) && array_sum($data['financeInbox']) > 0 ? $this->financeRecent($request) : [];
            $data['dashboard'] = $view === 'home' ? $this->executiveSummary($request, $data) : null;
            $data['complaintsWaiting'] = $view === 'home' ? $this->complaintsWaiting($request, $data) : null;
            $data['complaintsAwaitingMe'] = $view === 'home' ? $this->complaintsAwaitingMe($request, $data) : null;
            $data['hrToday'] = $view === 'home' ? $this->hrToday($request, $data) : null;
            $data['dailyReport'] = $view === 'home' ? $this->dailyReport($request, $data) : null;
            $this->sessions->touch($request->session());
        } catch (ValidationException $error) {
            return redirect()->route('login', ['lang' => $locale])->withErrors($error->errors());
        }

        return response()->view('staff.'.$view, $data + ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr'])
            ->header('Cache-Control', 'no-store, private');
    }

    /**
     * DEPARTMENT-DAILY-REPORTS: today's report state for the home entry of a department writer; null for everyone else. A
     * read failure keeps the entry with an unknown state instead of hiding it.
     */
    private function dailyReport(Request $request, array $data): ?array
    {
        if (! DepartmentReportAccess::writes($data['role'], $data['department'])) {
            return null;
        }
        try {
            return app(DepartmentDailyReports::class)->entry($request->session());
        } catch (ValidationException $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('department_report_entry_unavailable', ['exception' => $error::class]);

            return ['date' => null, 'state' => 'unavailable'];
        }
    }

    /**
     * EMP-COMPLAINTS: HR's count of complaints not yet acknowledged, the in-app notice of a new complaint; null for every
     * other account. A count only: no subject, reference or sender, and no shared notification row.
     */
    private function complaintsWaiting(Request $request, array $data): int|string|null
    {
        if (! ComplaintAccess::handles($data['role'], $data['department'])) {
            return null;
        }
        try {
            return app(EmployeeComplaints::class)->waiting($request->session());
        } catch (ValidationException $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('complaints_summary_unavailable', ['exception' => $error::class]);

            return 'unavailable';
        }
    }

    /**
     * HR-WORKSPACE: how many of the submitter's own complaints wait for their clarification; null when none or for anyone
     * who cannot submit. Read through the submitter's own link only.
     */
    private function complaintsAwaitingMe(Request $request, array $data): int|string|null
    {
        if (! ComplaintAccess::submits($data['role'], $data['department'])) {
            return null;
        }
        try {
            $count = app(EmployeeComplaints::class)->awaitingMe($request->session());

            return $count > 0 ? $count : null;
        } catch (ValidationException $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('complaints_awaiting_unavailable', ['exception' => $error::class]);

            return null;
        }
    }

    /**
     * HR-WORKSPACE: the HR home's attendance today (AttendanceToday, HR role only), the account's latest sent summaries and
     * a fresh form key for "send today's summary"; null for every other account, so no company attendance reaches anyone
     * else's page. A read failure yields 'unavailable' for that part, never an empty list shown as nobody at work.
     */
    private function hrToday(Request $request, array $data): ?array
    {
        if ($data['role'] !== 'hr' || ($data['department']->code ?? null) !== 'HR' || ($data['department']->status ?? null) !== 'active') {
            return null;
        }
        $read = function (callable $action, string $log): array|string {
            try {
                return $action();
            } catch (ValidationException $error) {
                throw $error;
            } catch (Throwable $error) {
                Log::warning($log, ['exception' => $error::class]);

                return 'unavailable';
            }
        };

        return [
            'snapshot' => $read(fn (): array => app(AttendanceToday::class)->forHr($request->session()), 'hr_today_unavailable'),
            'summaries' => $read(fn (): array => app(AttendanceDaySummaries::class)->recent($request->session()), 'hr_summaries_unavailable'),
            'key' => bin2hex(random_bytes(16)),
        ];
    }

    /**
     * The VISA employee or head workspace summary, read through its own fresh role check; null for every other role or
     * department. A read failure yields 'unavailable', so the page never shows a missing count as zero.
     */
    private function visaSummary(Request $request, array $data): array|string|null
    {
        if (($data['department']->code ?? null) !== 'VISA' || ($data['department']->status ?? null) !== 'active'
            || ! in_array($data['role'], ['employee', 'department_head'], true)) {
            return null;
        }
        try {
            $search = app(VisaRequestSearch::class);

            return $data['role'] === 'employee' ? $search->employeeSummary($request->session()) : $search->headSummary($request->session());
        } catch (ValidationException $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('visa_workspace_summary_unavailable', ['exception' => $error::class]);

            return 'unavailable';
        }
    }

    /**
     * The RESERVATIONS employee or head summary (S-08-A), read through ReservationWorkspace's own fresh role check; null for
     * every other role or department. A read failure yields 'unavailable', never a missing count shown as zero.
     */
    private function reservationSummary(Request $request, array $data): array|string|null
    {
        if (($data['department']->code ?? null) !== 'RESERVATIONS' || ($data['department']->status ?? null) !== 'active'
            || ! in_array($data['role'], TicketCreatorAccess::ROLES, true)) {
            return null;
        }
        try {
            return app(ReservationWorkspace::class)->summary($request->session());
        } catch (ValidationException $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('reservation_workspace_summary_unavailable', ['exception' => $error::class]);

            return 'unavailable';
        }
    }

    /**
     * FIN-WORKSPACE: unread Finance inbox counts, read through FinanceInbox's own fresh Finance check; null for every other
     * role or department. A read failure yields 'unavailable', never a missing count shown as zero.
     */
    private function financeInbox(Request $request, array $data): array|string|null
    {
        if (($data['department']->code ?? null) !== FinanceWorkspaceAccess::DEPARTMENT || ($data['department']->status ?? null) !== 'active'
            || ! in_array($data['role'], FinanceWorkspaceAccess::ROLES, true)) {
            return null;
        }
        try {
            return app(FinanceInbox::class)->unread($request->session());
        } catch (ValidationException $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('finance_inbox_summary_unavailable', ['exception' => $error::class]);

            return 'unavailable';
        }
    }

    /**
     * FIN-DAILY-REPORT: today's comprehensive report and the headline figures, read through FinanceDailyReports' own fresh Finance
     * check; null for every other role or department. A read failure yields 'unavailable', never an empty report or zero.
     */
    private function financeDaily(Request $request, array $data): array|string|null
    {
        if (! $this->financeMember($data)) {
            return null;
        }
        try {
            return app(FinanceDailyReports::class)->home($request->session());
        } catch (ValidationException $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('finance_daily_home_unavailable', ['exception' => $error::class]);

            return 'unavailable';
        }
    }

    /** The five newest unread inbox entries through FinanceInbox's own scoped list; nothing when that read fails. */
    private function financeRecent(Request $request): array
    {
        try {
            $filters = ['q' => '', 'state' => '', 'unread' => true, 'page' => 1, 'invalid' => false];

            return array_slice(app(FinanceInbox::class)->list($request->session(), null, $filters)->items(), 0, 5);
        } catch (ValidationException $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('finance_inbox_recent_unavailable', ['exception' => $error::class]);

            return [];
        }
    }

    private function financeMember(array $data): bool
    {
        return ($data['department']->code ?? null) === FinanceWorkspaceAccess::DEPARTMENT && ($data['department']->status ?? null) === 'active'
            && in_array($data['role'], FinanceWorkspaceAccess::ROLES, true);
    }

    /**
     * The user's pending trip reminders (S-07-R1): shown to active RESERVATIONS staff, and to anyone else only while they
     * have one. A read failure yields 'unavailable' for the same readers, never a missing count shown as zero.
     */
    private function reminderSummary(Request $request, array $data): int|string|null
    {
        $reservations = ($data['department']->code ?? null) === 'RESERVATIONS' && ($data['department']->status ?? null) === 'active'
            && in_array($data['role'], ['employee', 'department_head'], true);
        try {
            $count = app(NotificationCenter::class)->pendingReminders($request->session());
        } catch (ValidationException $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('reminder_summary_unavailable', ['exception' => $error::class]);

            return $reservations ? 'unavailable' : null;
        }

        return $reservations || $count > 0 ? $count : null;
    }

    /**
     * The head's executive summary (DashboardHome), scoped by ExecutiveSummary's own fresh check of the current department,
     * never by the query; null for every other reader, including a head refused by that check.
     */
    private function executiveSummary(Request $request, array $data): ?array
    {
        if ($data['role'] !== 'department_head' || ! isset(ExecutiveSummary::HEAD_SECTIONS[$data['department']->code ?? ''])
            || ($data['department']->status ?? null) !== 'active') {
            return null;
        }
        try {
            return app(DashboardHome::class)->read('head', $request->session(), $request->query());
        } catch (AuthorizationException) {
            return null;
        }
    }

    private function locale(Request $request): string
    {
        return $request->query('lang') === 'en' ? 'en' : 'ar';
    }

    private function financeAttention(Request $request, array $data): int|string|null
    {
        try {
            $count = app(NotificationCenter::class)->pendingFinanceAttention($request->session());

            return $count > 0 ? $count : null;
        } catch (ValidationException $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('finance_attention_summary_unavailable', ['exception' => $error::class]);

            return in_array($data['department']->code ?? null, ['VISA', 'RESERVATIONS'], true) ? 'unavailable' : null;
        }
    }
}
