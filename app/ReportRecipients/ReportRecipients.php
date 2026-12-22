<?php

namespace App\ReportRecipients;

use App\Argo\ArgoMailboxes;
use App\Identity\OwnerSessions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * CRM-V5-22: the additional addresses that receive every department daily report and attendance summary mail, managed by the
 * Owner alone. The Owner's own verified address is never listed here: it always receives the report first. Settings only;
 * nothing here sends mail, and a change applies from the next report. Every command locks the Owner account row, so two tabs
 * never race, and is naturally repeatable: the same form twice finds its result and changes nothing.
 */
final class ReportRecipients
{
    /** Each copy is its own SMTP conversation inside the sender's request, so the list stays short. */
    public const MAX = 10;

    /** command => the state it leaves. */
    public const COMMANDS = ['enable' => 'active', 'disable' => 'disabled', 'remove' => 'removed'];

    public function __construct(private readonly OwnerSessions $owners) {}

    /**
     * The Owner's address, whether it is verified, and every listed recipient with its latest copy's outcome.
     *
     * @return array{owner: ?string, verified: bool, recipients: list<object>}
     */
    public function page(Session $session): array
    {
        return $this->owners->transactionAsCurrent($session, fn (object $owner): array => [
            'owner' => $owner->recovery_email, 'verified' => $owner->recovery_email !== null && $owner->recovery_email_verified_at !== null,
            'recipients' => $this->database()->table('report_recipients as r')
                ->leftJoin('report_copies as c', 'c.id', '=', DB::raw('(SELECT MAX(l.id) FROM report_copies l WHERE l.recipient_id = r.id)'))
                ->where('r.status', '<>', 'removed')->orderBy('r.id')
                ->get(['r.id', 'r.email_address', 'r.status', 'r.created_at', 'c.attempted_at', 'c.delivery_error', DB::raw(ReportCopies::state('c').' AS last_state')])->all(),
        ]);
    }

    /** @return array{id: int, changed: bool} */
    public function add(Session $session, mixed $email): array
    {
        $email = is_string($email) ? strtolower(trim($email)) : '';
        if ($email === '' || ! ArgoMailboxes::safeAddress($email)) {
            throw $this->refusal($email === '' ? 'email_required' : 'email_invalid');
        }

        return $this->owners->transactionAsCurrent($session, function (object $owner) use ($email): array {
            if ($email === strtolower((string) $owner->recovery_email)) {
                throw $this->refusal('email_owner');
            }
            $listed = $this->database()->table('report_recipients')->where('status', '<>', 'removed')->lockForUpdate()->get(['id', 'email_address', 'status']);
            $known = $listed->firstWhere('email_address', $email);
            if ($known !== null) {
                return $known->status === 'active' ? ['id' => (int) $known->id, 'changed' => false] : throw $this->refusal('email_disabled');
            }
            if ($listed->count() >= self::MAX) {
                throw $this->refusal('too_many');
            }
            $now = $this->now();
            $id = (int) $this->database()->table('report_recipients')->insertGetId(['email_address' => $email, 'status' => 'active',
                'created_by_user_id' => $owner->id, 'updated_by_user_id' => $owner->id, 'created_at' => $now, 'updated_at' => $now]);
            $this->audit($owner, 'added', $id, null, ['email' => $email, 'status' => 'active'], $now);

            return ['id' => $id, 'changed' => true];
        });
    }

    /** Enables, disables or removes one listed recipient; a removed or unknown one is not found. */
    public function change(Session $session, int $id, string $command): bool
    {
        $status = self::COMMANDS[$command];

        return $this->owners->transactionAsCurrent($session, function (object $owner) use ($id, $status): bool {
            $row = $this->database()->table('report_recipients')->where('id', $id)->lockForUpdate()->first(['id', 'email_address', 'status']);
            if ($row === null || ($row->status === 'removed' && $status !== 'removed')) {
                throw new AuthorizationException(__('report_recipients.not_found'));
            }
            if ($row->status === $status) {
                return false;
            }
            $now = $this->now();
            $this->database()->table('report_recipients')->where('id', $id)->update(['status' => $status, 'updated_by_user_id' => $owner->id, 'updated_at' => $now]);
            $this->audit($owner, $status === 'active' ? 'enabled' : $status, $id, ['email' => $row->email_address, 'status' => $row->status],
                ['email' => $row->email_address, 'status' => $status], $now);

            return true;
        });
    }

    private function audit(object $owner, string $event, int $id, ?array $before, array $after, string $now): void
    {
        $this->database()->table('audit_events')->insert([
            'event_type' => 'report_recipient.'.$event, 'actor_user_id' => $owner->id, 'actor_role_id' => $owner->current_role_id,
            'subject_type' => 'report_recipient', 'subject_id' => $id, 'before_json' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
            'after_json' => json_encode($after, JSON_THROW_ON_ERROR), 'result' => 'success', 'occurred_at' => $now,
        ]);
    }

    private function refusal(string $reason): ValidationException
    {
        return ValidationException::withMessages(['email' => __('report_recipients.refused.'.$reason, ['max' => self::MAX])]);
    }

    private function now(): string
    {
        return $this->database()->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
    }

    private function database(): ConnectionInterface
    {
        return DB::connection('mariadb');
    }
}
