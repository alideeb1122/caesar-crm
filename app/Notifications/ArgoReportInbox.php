<?php

namespace App\Notifications;

use App\Argo\ArgoAccess;
use App\Argo\ArgoReports;
use App\Identity\StaffSessions;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * CRM-V5-22 notices in the staff inbox: a new internal Argo report for the RESERVATIONS heads, an answer for its submitter.
 * Stored summaries name the reference only; the title and the link are shown only while the reader may still open the report.
 */
final class ArgoReportInbox
{
    public const KINDS = ArgoReports::KINDS;

    public function __construct(private readonly StaffSessions $staff) {}

    public function unread(Session $session): int
    {
        return $this->staff->transactionAsCurrent($session, fn (object $user): int => $this->own($user)->whereNull('n.read_at')->count());
    }

    public function read(Session $session, int $id): string
    {
        return $this->staff->transactionAsCurrent($session, function (object $user) use ($id): string {
            $row = $this->own($user)->where('n.id', $id)->lockForUpdate()->first(['n.id', 'n.read_at']);
            if ($row === null) {
                return 'not_found';
            }
            if ($row->read_at !== null) {
                return 'already';
            }
            DB::connection('mariadb')->table('user_notifications')->where('id', $id)->whereNull('read_at')
                ->update(['read_at' => DB::raw('GREATEST(created_at, UTC_TIMESTAMP(6))')]);

            return 'read';
        });
    }

    /** Receives only the current user's own rows, within NotificationCenter's fresh session transaction. */
    public function present(Collection $rows, object $user): Collection
    {
        if ($rows->isEmpty()) {
            return collect();
        }
        $database = DB::connection('mariadb');
        $role = $database->table('roles')->where('id', $user->current_role_id)->where('is_system', 1)->value('key');
        $department = $database->table('departments')->where('id', $user->current_department_id)->first(['id', 'code', 'status']);
        $head = ArgoAccess::eligible($role, $department);
        $open = ! $head && ! ArgoAccess::reports($role, $department) ? collect() : $database->table('argo_reports')->where('department_id', $department->id)
            ->when(! $head, fn (Builder $own) => $own->where('submitted_by_user_id', $user->id))->whereIn('id', $rows->pluck('argo_report_id')->all())->get(['id', 'reference', 'title'])->keyBy('id');

        return $rows->map(function (object $row) use ($open, $head): object {
            $report = $open->get($row->argo_report_id);

            return (object) [
                'id' => (int) $row->id, 'type' => 'argo_report', 'title_key' => $row->title_key, 'summary' => $row->safe_summary,
                'created_at' => $row->created_at, 'read_at' => $row->read_at, 'state' => $row->read_at === null ? 'unread' : 'read',
                'followed_at' => null, 'followable' => false, 'open_key' => 'argo_reports.open',
                'details' => $report === null ? null : ['title' => $report->title],
                'open' => $report === null ? null : [$head ? 'staff.argo.reports.show' : 'staff.argo-reports.show', ['reference' => $report->reference]],
            ];
        });
    }

    private function own(object $user): Builder
    {
        return DB::connection('mariadb')->table('user_notifications as n')->join('notification_events as e', 'e.id', '=', 'n.notification_event_id')
            ->where('n.recipient_user_id', $user->id)->whereIn('e.kind', self::KINDS);
    }
}
