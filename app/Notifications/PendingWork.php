<?php

namespace App\Notifications;

use App\Argo\ArgoAccess;
use App\Argo\ArgoReports;
use App\ArgoWorkspace\FollowUps;
use App\ArgoWorkspace\Reach;
use App\ArgoWorkspace\WorkspaceAccess;
use App\Attendance\AttendanceHrScreens;
use App\Attendance\LeaveRequests;
use App\Complaints\ComplaintAccess;
use App\Complaints\EmployeeComplaints;
use App\Identity\OwnerSessions;
use App\Identity\StaffSessions;
use App\Visa\VisaChangeReviews;
use App\Visa\VisaRequestSearch;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;

/**
 * CRM-V5-22: the live menu counts of work waiting for the current user, one key per menu entry, polled with the bell. Every
 * count is its own service's authorized count of rows that user must act on, so it clears when the work is done and never by
 * reading a list. The role only decides which services are asked; a key that does not apply is absent. Nothing about
 * complaints is written to the shared notification tables, so their counts come from here alone.
 */
final class PendingWork
{
    public function __construct(
        private readonly StaffSessions $staff,
        private readonly OwnerSessions $owners,
        private readonly NotificationCenter $center,
        private readonly EmployeeComplaints $complaints,
        private readonly LeaveRequests $leaves,
        private readonly AttendanceHrScreens $attendance,
        private readonly VisaRequestSearch $visa,
        private readonly VisaChangeReviews $changes,
        private readonly ArgoReports $reports,
        private readonly WorkspaceAccess $argo,
        private readonly FollowUps $followups,
    ) {}

    /** @return array<string, int> */
    public function staff(Session $session): array
    {
        [$role, $department, $followups] = $this->staff->transactionAsCurrent($session, fn (object $user): array => [
            DB::connection('mariadb')->table('roles')->where('id', $user->current_role_id)->where('is_system', 1)->value('key'),
            DB::connection('mariadb')->table('departments')->where('id', $user->current_department_id)->first(['id', 'code', 'status']),
            $this->followups->due($this->argo->reach((int) $user->id), (int) $user->id),
        ]);
        $code = ($department->status ?? null) === 'active' ? $department->code : null;

        return array_filter([
            'complaints' => ComplaintAccess::submits($role, $department) ? $this->complaints->awaitingMe($session) : null,
            'complaints_hr' => ComplaintAccess::handles($role, $department) ? $this->complaints->waiting($session) : null,
            'leave_decisions' => $code !== null && in_array($role, ['department_head', 'hr'], true) ? $this->leaves->waiting('staff', $session) : null,
            'attendance_reviews' => $role === 'hr' && $code === 'HR' ? $this->attendance->waiting($session) : null,
            'visa_reviews' => $role === 'department_head' && $code === 'VISA' ? $this->visa->waitingCount($session) : null,
            'visa_changes' => $role === 'department_head' && $code === 'VISA' ? $this->changes->waiting($session) : null,
            'ground_reminders' => $code === 'RESERVATIONS' && in_array($role, ['employee', 'department_head'], true) ? $this->center->pendingReminders($session) : null,
            'argo_reports' => ArgoAccess::eligible($role, $department) ? $this->reports->waiting($session) : null,
            'argo_updates' => ArgoAccess::reports($role, $department) ? $this->reports->updated($session) : null,
            'argo_followups' => $followups,
        ], fn (?int $count): bool => $count !== null);
    }

    /** @return array<string, int> */
    public function owner(Session $session): array
    {
        return array_filter([
            'leave_decisions' => $this->leaves->waiting('owner', $session),
            'argo_followups' => $this->owners->transactionAsCurrent($session, fn (object $owner): ?int => $this->followups->due(Reach::owner((int) $owner->id), (int) $owner->id)),
        ], fn (?int $count): bool => $count !== null);
    }
}
