<?php

namespace App\Identity;

use Illuminate\Database\Query\Builder;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * Own-account security notice after a completed password reset (D-127/D-247) or a signed-in change of one's own password:
 * informational only, no link or secret. One SMTP attempt per notice; an uncertain outcome is never retried.
 */
final class PasswordResetNoticeDelivery
{
    private const EVENTS = [PasswordResetConsumption::NOTICE_EVENT, PasswordResetConsumption::OWNER_NOTICE_EVENT, OwnPasswordChange::NOTICE_EVENT];

    public function __construct(private readonly IdentityEmailTransport $transport) {}

    /** @return array{completed: int, cancelled: int, unknown: int} */
    public function deliverDue(int $limit = 10): array
    {
        $database = DB::connection('mariadb');
        if ($database->getDriverName() !== 'mariadb' || $database->transactionLevel() !== 0 || $limit < 1 || $limit > 100) {
            throw new RuntimeException('email_delivery_invalid_context');
        }
        $mailer = $this->transport->mailer();
        $ids = $database->table('outbox_events')->whereIn('event_type', self::EVENTS)
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $queued) => $queued->where('state', 'queued')->whereRaw('available_at <= UTC_TIMESTAMP(6)'))
                ->orWhere(fn (Builder $expired) => $expired->where('state', 'processing')->whereRaw('locked_until <= UTC_TIMESTAMP(6)')))
            ->orderBy('id')->limit($limit)->pluck('id');
        $counts = ['completed' => 0, 'cancelled' => 0, 'unknown' => 0];
        foreach ($ids as $id) {
            $claim = $this->claim((int) $id);
            if ($claim === null) {
                continue;
            }
            if (isset($claim['terminal'])) {
                $counts[$claim['terminal']]++;

                continue;
            }
            if (! $this->confirmBeforeSend($claim)) {
                if ($this->finalize($claim, 'cancelled', 'ineligible_before_send')) {
                    $counts['cancelled']++;
                }

                continue;
            }
            $state = 'unknown';
            try {
                $text = $claim['own_change'] ? 'account_password.notice_message' : 'password_recovery.notice_message';
                $sent = $mailer->send(['html' => 'mail.identity', 'raw' => trans($text, [], $claim['locale'])], [
                    'emailLocale' => $claim['locale'], 'emailKind' => $claim['own_change'] ? 'change_notice' : 'notice', 'actionUrl' => null,
                ], function (Message $message) use ($claim): void {
                    $message->to($claim['email'])->subject(trans('password_recovery.notice_subject', [], $claim['locale']));
                });
                $state = $sent === null ? 'unknown' : 'completed';
            } catch (Throwable) {
                // SMTP may have accepted it: never report exception text or the address.
            }
            if ($this->finalize($claim, $state, $state === 'unknown' ? 'smtp_outcome_unknown' : null)) {
                $counts[$state]++;
            }
        }

        return $counts;
    }

    /** Lease commits under user -> source row -> event locks, the request/consume lock order. */
    private function claim(int $id): ?array
    {
        $database = DB::connection('mariadb');
        $event = $database->table('outbox_events')->where('id', $id)->whereIn('event_type', self::EVENTS)->first();
        $source = $event === null ? null : $this->source($event->event_type, (int) $event->aggregate_id);

        return $database->transaction(function () use ($database, $id, $event, $source): ?array {
            // No account status filter: a suspended user still gets the notice; termination clears the address.
            $user = $source === null ? null : $database->table('users')->where('id', $source->user_id)->lockForUpdate()->first();
            $change = $source === null ? null : $this->source($event->event_type, (int) $source->id, true);
            $event = $database->table('outbox_events')->where('id', $id)->whereIn('event_type', self::EVENTS)
                ->select('*')->selectRaw('locked_until <= UTC_TIMESTAMP(6) AS lease_expired, available_at <= UTC_TIMESTAMP(6) AS is_due')
                ->lockForUpdate()->first();
            if ($event === null || ($source !== null && (int) $event->aggregate_id !== (int) $source->id)) {
                return null;
            }
            if ($event->state === 'processing' && $event->lease_expired) {
                $database->table('outbox_events')->where('id', $id)->update([
                    'state' => 'unknown', 'locked_until' => null, 'completed_at' => DB::raw('UTC_TIMESTAMP(6)'),
                    'last_safe_error_code' => 'lease_expired_after_claim',
                ]);

                return ['terminal' => 'unknown'];
            }
            if ($event->state !== 'queued' || ! $event->is_due) {
                return null;
            }
            // Only the address verified when the password changed: never pending_email or a later verification.
            if ($user === null || $change === null || (int) $change->user_id !== (int) $user->id
                || $user->recovery_email === null || $user->recovery_email_verified_at === null
                || $user->recovery_email_verified_at > $change->changed_at
                || $event->aggregate_kind !== $change->kind || $event->payload_ref !== $change->kind.'s:'.$change->id
                || $event->event_key !== $event->event_type.':'.$change->id) {
                $database->table('outbox_events')->where('id', $id)->update([
                    'state' => 'cancelled', 'completed_at' => DB::raw('UTC_TIMESTAMP(6)'), 'last_safe_error_code' => 'ineligible',
                ]);

                return ['terminal' => 'cancelled'];
            }
            $database->table('outbox_events')->where('id', $id)->update([
                'state' => 'processing', 'attempt_count' => $event->attempt_count + 1,
                'locked_until' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL '.IdentityEmailTransport::LEASE_SECONDS.' SECOND'),
            ]);

            return ['id' => $id, 'own_change' => $event->event_type === OwnPasswordChange::NOTICE_EVENT, 'event_type' => $event->event_type, 'change_id' => (int) $change->id,
                'user_id' => (int) $user->id, 'attempt' => $event->attempt_count + 1,
                'email' => $user->recovery_email, 'verified_at' => $user->recovery_email_verified_at, 'locale' => $user->preferred_locale];
        }, 3);
    }

    /** The completed change behind a notice: a used reset row, or the audit record of a signed-in change. */
    private function source(string $eventType, int $id, bool $lock = false): ?object
    {
        $database = DB::connection('mariadb');
        $query = $eventType === OwnPasswordChange::NOTICE_EVENT
            ? $database->table('audit_events')->where('event_type', 'user.password_changed')->where('subject_type', 'user')->where('result', 'success')
                ->select(['id', 'subject_id as user_id', 'occurred_at as changed_at'])->selectRaw("'audit_event' AS kind")
            : $database->table('password_reset_tokens')->whereNotNull('used_at')
                ->select(['id', 'user_id', 'used_at as changed_at'])->selectRaw("'password_reset_token' AS kind");

        return $query->where('id', $id)->when($lock, fn (Builder $locked) => $locked->lockForUpdate())->first();
    }

    private function confirmBeforeSend(#[SensitiveParameter] array $claim): bool
    {
        $database = DB::connection('mariadb');
        $user = $database->table('users')->where('id', $claim['user_id'])->first();

        // Byte-exact in PHP, independent of any SQL collation.
        return $user !== null && $user->recovery_email === $claim['email'] && $user->recovery_email_verified_at === $claim['verified_at']
            && (int) $this->source($claim['event_type'], $claim['change_id'])?->user_id === $claim['user_id']
            && $database->table('outbox_events')->where('id', $claim['id'])->where('state', 'processing')
                ->where('attempt_count', $claim['attempt'])->whereRaw('locked_until > UTC_TIMESTAMP(6)')->exists();
    }

    /** Only the live lease holder may close its claim; a late worker leaves it for the next run to record as unknown. */
    private function finalize(#[SensitiveParameter] array $claim, string $state, ?string $code): bool
    {
        return DB::connection('mariadb')->table('outbox_events')->where('id', $claim['id'])
            ->where('state', 'processing')->where('attempt_count', $claim['attempt'])
            ->whereRaw('locked_until > UTC_TIMESTAMP(6)')->update([
                'state' => $state, 'completed_at' => DB::raw('UTC_TIMESTAMP(6)'), 'locked_until' => null,
                'last_safe_error_code' => $code,
            ]) === 1;
    }
}
