<?php

namespace App\ReportRecipients;

use App\Identity\IdentityEmailTransport;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * CRM-V5-22: the private copies of one sent report for the Owner's additional recipients (ReportRecipients). The report's own
 * service authorizes every call, freezes the copies in the transaction that creates the report and delivers them after its
 * mail to the Owner, whose outcome is never touched here. Each copy is its own message under its own pending|failed ->
 * sending claim, so one recipient's failure stops nobody else and nothing accepted or uncertain is sent again. The list is
 * asked again at every attempt: a disabled or removed address, or one that became the Owner's, receives nothing.
 */
final class ReportCopies
{
    public const DEPARTMENT_REPORT = 'department_report_id';

    public const DAY_SUMMARY = 'day_summary_id';

    private const SUBJECTS = [self::DEPARTMENT_REPORT => 'department_daily_report', self::DAY_SUMMARY => 'attendance_day_summary'];

    /** Inside the transaction that creates the report: one pending copy per currently active recipient. */
    public function freeze(string $source, int $id): void
    {
        $now = $this->database()->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
        $rows = $this->active()->orderBy('r.id')->pluck('r.id')->map(fn (int|string $recipient): array => ['recipient_id' => $recipient, $source => $id,
            'delivery_state' => 'pending', 'delivery_attempts' => 0, 'created_at' => $now])->all();
        if ($rows !== []) {
            $this->database()->table('report_copies')->insert($rows);
        }
    }

    /**
     * One attempt for every copy that certainly was not sent yet, outside any transaction.
     *
     * @param  callable(string, callable): array{0: string, 1: ?string, 2: ?int}  $send  ($address, $claimed) as the report's own mail
     */
    public function deliver(string $source, int $id, callable $send): void
    {
        $database = $this->database();
        foreach ($this->sendable($source, [$id])->orderBy('c.id')->get(['c.id', 'c.recipient_id', 'r.email_address']) as $copy) {
            if ($this->sendable($source, [$id])->where('c.id', $copy->id)->update(['c.delivery_state' => 'sending', 'c.attempted_at' => DB::raw('UTC_TIMESTAMP(6)'),
                'c.completed_at' => null, 'c.delivery_error' => null, 'c.delivery_attempts' => DB::raw('c.delivery_attempts + 1')]) !== 1) {
                continue;
            }
            $attemptedAt = $database->table('report_copies')->where('id', $copy->id)->value('attempted_at');
            $mine = fn (): Builder => $database->table('report_copies')->where('id', $copy->id)->where('delivery_state', 'sending')->where('attempted_at', $attemptedAt);
            try {
                [$state, $error] = $send($copy->email_address, fn (): bool => $mine()->exists() && $this->active()->where('r.id', $copy->recipient_id)->exists());
            } catch (Throwable) {
                [$state, $error] = ['unknown', 'delivery_interrupted'];
            }
            $mine()->update(['delivery_state' => $state, 'delivery_error' => $error, 'completed_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        }
    }

    /**
     * What the reports' pages say about their copies, without any address; one query for the whole page.
     *
     * @param  list<int>  $ids
     * @return array<int, array{total: int, delivered: int, uncertain: int, retryable: int}> only reports that have copies
     */
    public function counts(string $source, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $counts = [];
        foreach ($this->database()->table('report_copies as c')->whereIn('c.'.$source, $ids)->groupBy('c.'.$source)
            ->selectRaw('c.'.$source.' AS report_id, COUNT(*) AS total, SUM('.self::state('c')." = 'delivered') AS delivered, SUM(".self::state('c')." = 'unknown') AS uncertain")->get() as $row) {
            $counts[(int) $row->report_id] = ['total' => (int) $row->total, 'delivered' => (int) $row->delivered, 'uncertain' => (int) $row->uncertain, 'retryable' => 0];
        }
        foreach ($counts === [] ? [] : $this->sendable($source, array_keys($counts))->groupBy('c.'.$source)->selectRaw('c.'.$source.' AS report_id, COUNT(*) AS retryable')->get() as $row) {
            $counts[(int) $row->report_id]['retryable'] = (int) $row->retryable;
        }

        return $counts;
    }

    /** Inside the authorized transaction of a deliberate retry: who asked for it. */
    public function auditRetry(string $source, int $id, int $userId): void
    {
        $user = $this->database()->table('users')->where('id', $userId)->first(['current_role_id', 'current_department_id']);
        $this->database()->table('audit_events')->insert([
            'event_type' => 'report_mail.retried', 'actor_user_id' => $userId, 'actor_role_id' => $user->current_role_id, 'actor_department_id' => $user->current_department_id,
            'subject_type' => self::SUBJECTS[$source], 'subject_id' => $id, 'department_id' => $user->current_department_id, 'result' => 'success',
            'occurred_at' => $this->database()->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now,
        ]);
    }

    /** A claim left in flight past the identity lease reads as unknown, as for the Owner's own mail. */
    public static function state(string $alias): string
    {
        return "IF({$alias}.delivery_state = 'sending' AND {$alias}.attempted_at <= UTC_TIMESTAMP(6) - INTERVAL ".IdentityEmailTransport::LEASE_SECONDS." SECOND, 'unknown', {$alias}.delivery_state)";
    }

    /** @param  list<int>  $ids */
    private function sendable(string $source, array $ids): Builder
    {
        return $this->database()->table('report_copies as c')->join('report_recipients as r', 'r.id', '=', 'c.recipient_id')
            ->whereIn('c.'.$source, $ids)->whereIn('c.delivery_state', ['pending', 'failed'])->where($this->receives(...));
    }

    private function active(): Builder
    {
        return $this->database()->table('report_recipients as r')->where($this->receives(...));
    }

    /** Active, and not an Owner's own address, which already has the report. */
    private function receives(Builder $query): void
    {
        $query->where('r.status', 'active')->whereNotExists(fn (Builder $owner) => $owner->from('users as u')->join('roles as o', 'o.id', '=', 'u.current_role_id')
            ->where('o.key', 'owner')->where('o.is_system', 1)->whereRaw('LOWER(u.recovery_email) = r.email_address')->selectRaw('1'));
    }

    private function database(): ConnectionInterface
    {
        return DB::connection('mariadb');
    }
}
