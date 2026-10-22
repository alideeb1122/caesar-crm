<?php

namespace App\Finance;

use App\Identity\IdentityEmailTransport;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Automatic delivery of approved_change finance notifications, one independent attempt per recipient (D-146/D-156/D-164).
 * A recipient is claimed by opening an attempt; the attempt is its 300 s lease, counted from started_at. Claim, expiry and
 * completion each lock notification, then recipient, then attempts, and read the database clock after the locks. SMTP runs
 * outside every transaction. Only a confirmed non-delivery is retried, after the configured delay; delivered and unknown
 * recipients are never sent again automatically and an expired attempt becomes unknown.
 */
final class FinanceDelivery
{
    private const LEASE_SECONDS = IdentityEmailTransport::LEASE_SECONDS;

    private const PENDING = ['queued', 'retry_wait'];

    public function __construct(private readonly FinanceMessage $message) {}

    /**
     * Expired attempts first, then due recipients; together at most $limit of them.
     *
     * @return array{delivered: int, failed: int, unknown: int}
     */
    public function deliverDue(int $limit = 10): array
    {
        $database = DB::connection('mariadb');
        if ($database->getDriverName() !== 'mariadb' || $database->transactionLevel() !== 0 || $limit < 1 || $limit > 100) {
            throw new RuntimeException('finance_delivery_invalid_context');
        }
        $delays = $this->delays();
        $this->message->transport();
        $counts = ['delivered' => 0, 'failed' => 0, 'unknown' => 0];

        $expired = $database->table('finance_delivery_attempts')->whereNull('finished_at')
            ->whereRaw('started_at <= UTC_TIMESTAMP(6) - INTERVAL '.self::LEASE_SECONDS.' SECOND')->orderBy('id')->limit($limit)->pluck('id');
        foreach ($expired as $attempt) {
            if ($this->complete((int) $attempt, null, null, $delays) === 'unknown') {
                $counts['unknown']++;
            }
        }

        foreach ($this->due($limit - $expired->count(), $delays) as $recipient) {
            $claim = $this->claim((int) $recipient, $delays);
            if ($claim === null) {
                continue;
            }
            [$result, $code] = $this->message->send($claim['notification'], $claim['email'], $claim['number'], fn (): bool => $this->held($claim['attempt']));
            $counts[$this->complete($claim['attempt'], $result, $code, $delays) ?? 'unknown']++;
        }

        return $counts;
    }

    /** D-146: validated company delays; exactly three attempts, the first immediate, never request-controlled. */
    private function delays(): array
    {
        $delays = config('finance.delivery_delays');
        if (! is_array($delays) || ! array_is_list($delays) || count($delays) !== 3 || $delays[0] !== 0) {
            throw new RuntimeException('finance_delivery_policy_invalid');
        }
        foreach ([1, 2] as $index) {
            if (! is_int($delays[$index]) || $delays[$index] < 1 || $delays[$index] > 86400 || $delays[$index] < $delays[$index - 1]) {
                throw new RuntimeException('finance_delivery_policy_invalid');
            }
        }

        return $delays;
    }

    /**
     * Pending recipients whose own due time has come, earliest first. Only approved_change is produced and rendered today,
     * so other event types are excluded here and never consume the batch.
     *
     * @return list<int>
     */
    private function due(int $limit, array $delays): array
    {
        if ($limit < 1) {
            return [];
        }
        // Same rule as dueAt(): own automatic attempt count and last automatic result; a spent budget or a last result other
        // than failed is never selected. The delays are validated integers.
        $automatic = "FROM finance_delivery_attempts a WHERE a.finance_recipient_id = r.id AND BINARY a.trigger_kind = 'automatic'";
        $count = "(SELECT COUNT(*) $automatic)";
        $last = "(SELECT a.result $automatic ORDER BY a.attempt_number DESC LIMIT 1)";
        $due = "IF($count = 0, n.created_at + INTERVAL $delays[0] SECOND, "
            ."(SELECT a.finished_at $automatic ORDER BY a.attempt_number DESC LIMIT 1) + INTERVAL ELT($count, $delays[1], $delays[2]) SECOND)";

        return DB::connection('mariadb')->table('finance_recipients as r')->join('finance_notifications as n', 'n.id', '=', 'r.finance_notification_id')
            ->where('n.event_type', 'approved_change')->where('n.next_attempt_at', '<=', DB::raw('UTC_TIMESTAMP(6)'))
            ->whereIn('r.delivery_status', self::PENDING)->whereRaw("$count < ".count($delays))
            ->whereRaw("($count = 0 OR BINARY $last = 'failed')")->whereRaw("$due <= UTC_TIMESTAMP(6)")
            ->orderByRaw($due)->orderBy('r.id')->limit($limit)->pluck('r.id')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * Fresh check right before the message is handed to SMTP, in the claim lock order and by the database clock after the
     * locks: the attempt is still open, its lease leaves room for the SMTP timeout and the notification is not superseded.
     */
    private function held(int $attemptId): bool
    {
        $database = DB::connection('mariadb');
        $recipientId = $database->table('finance_delivery_attempts')->where('id', $attemptId)->value('finance_recipient_id');
        $notificationId = $database->table('finance_recipients')->where('id', $recipientId)->value('finance_notification_id');

        return $notificationId !== null && $database->transaction(function () use ($database, $attemptId, $recipientId, $notificationId): bool {
            $notification = $database->table('finance_notifications')->where('id', $notificationId)->lockForUpdate()->first(['status']);
            $recipient = $database->table('finance_recipients')->where('id', $recipientId)->lockForUpdate()->first(['delivery_status']);
            $attempt = $database->table('finance_delivery_attempts')->where('id', $attemptId)->lockForUpdate()->first(['started_at', 'finished_at']);
            $now = $this->now();

            return $notification->status !== 'superseded_by_correction' && $recipient->delivery_status === 'processing' && $attempt->finished_at === null
                && $now < $this->plus($attempt->started_at, self::LEASE_SECONDS - (int) config('mail.mailers.smtp.timeout'));
        }, 3);
    }

    /** Opens the next automatic attempt when the recipient is still pending and due by the database clock after the locks. */
    private function claim(int $recipientId, array $delays): ?array
    {
        $database = DB::connection('mariadb');
        $notificationId = $database->table('finance_recipients')->where('id', $recipientId)->value('finance_notification_id');

        return $database->transaction(function () use ($database, $notificationId, $recipientId, $delays): ?array {
            $notification = $database->table('finance_notifications')->where('id', $notificationId)->where('event_type', 'approved_change')->lockForUpdate()
                ->first(['id', 'visa_request_id', 'status', 'created_at', 'payload_snapshot']);
            $recipient = $database->table('finance_recipients')->where('id', $recipientId)->where('finance_notification_id', $notificationId)->lockForUpdate()->first();
            $attempts = $database->table('finance_delivery_attempts')->where('finance_recipient_id', $recipientId)->orderBy('attempt_number')->lockForUpdate()->get();
            $now = $this->now();
            if ($notification === null || $recipient === null || $notification->status === 'superseded_by_correction'
                || ! in_array($recipient->delivery_status, self::PENDING, true) || $attempts->contains('finished_at', null)) {
                return null;
            }
            $due = $this->dueAt($notification, $attempts->all(), $delays);
            if ($due === null || $due > $now) {
                return null;
            }
            $number = (int) $attempts->max('attempt_number') + 1;
            $attempt = (int) $database->table('finance_delivery_attempts')->insertGetId([
                'finance_recipient_id' => $recipientId, 'attempt_number' => $number, 'trigger_kind' => 'automatic', 'actor_user_id' => null,
                'scheduled_at' => $due, 'started_at' => $now, 'finished_at' => null, 'result' => null, 'safe_error_code' => null,
            ]);
            $database->table('finance_recipients')->where('id', $recipientId)->update(['delivery_status' => 'processing']);
            $this->aggregate((int) $notification->id, $delays);

            return ['attempt' => $attempt, 'number' => $number, 'email' => $recipient->email_snapshot, 'notification' => $notification];
        }, 3);
    }

    /**
     * Closes an open attempt once. A null result is lease recovery. An attempt whose lease ran out by the fresh clock becomes
     * unknown whatever the sender reported; a closed attempt is never rewritten. Returns the recorded result, or null.
     */
    private function complete(int $attemptId, ?string $result, ?string $code, array $delays): ?string
    {
        $database = DB::connection('mariadb');
        $recipientId = $database->table('finance_delivery_attempts')->where('id', $attemptId)->value('finance_recipient_id');
        $notificationId = $database->table('finance_recipients')->where('id', $recipientId)->value('finance_notification_id');
        if ($notificationId === null) {
            return null;
        }

        return $database->transaction(function () use ($database, $attemptId, $recipientId, $notificationId, $result, $code, $delays): ?string {
            $database->table('finance_notifications')->where('id', $notificationId)->lockForUpdate()->first(['id']);
            $database->table('finance_recipients')->where('id', $recipientId)->lockForUpdate()->first(['id']);
            $attempts = $database->table('finance_delivery_attempts')->where('finance_recipient_id', $recipientId)->orderBy('attempt_number')->lockForUpdate()->get();
            $now = $this->now();
            $attempt = $attempts->firstWhere('id', $attemptId);
            if ($attempt === null || $attempt->finished_at !== null) {
                return null;
            }
            if ($this->plus($attempt->started_at, self::LEASE_SECONDS) <= $now) {
                [$result, $code] = ['unknown', 'lease_expired'];
            } elseif ($result === null) {
                return null;
            }
            $database->table('finance_delivery_attempts')->where('id', $attemptId)->whereNull('finished_at')
                ->update(['finished_at' => $now, 'result' => $result, 'safe_error_code' => $result === 'delivered' ? null : $code]);
            $automatic = $attempts->where('trigger_kind', 'automatic')->count();
            $database->table('finance_recipients')->where('id', $recipientId)->update(match ($result) {
                'delivered' => ['delivery_status' => 'delivered', 'delivered_at' => $now],
                'failed' => ['delivery_status' => $automatic < count($delays) ? 'retry_wait' : 'failed_attention'],
                default => ['delivery_status' => 'unknown'],
            });
            $this->aggregate((int) $notificationId, $delays);

            return $result;
        }, 3);
    }

    /**
     * Recomputes the notification from all of its recipients while it is locked. Any pending recipient keeps it due at the
     * earliest recipient due time (partial when someone already received it); otherwise an open attempt keeps it processing,
     * then failed_attention, then unknown. delivered only when every recipient was accepted.
     */
    private function aggregate(int $notificationId, array $delays): void
    {
        $database = DB::connection('mariadb');
        $notification = $database->table('finance_notifications')->where('id', $notificationId)->first(['id', 'created_at', 'status']);
        // Completion still closes an old in-flight attempt, but must not revive an event replaced by a correction.
        if ($notification->status === 'superseded_by_correction') {
            return;
        }
        $recipients = $database->table('finance_recipients')->where('finance_notification_id', $notificationId)->get(['id', 'delivery_status', 'delivered_at']);
        $statuses = $recipients->pluck('delivery_status');
        $attempts = $database->table('finance_delivery_attempts')->whereIn('finance_recipient_id', $recipients->whereIn('delivery_status', self::PENDING)->pluck('id'))
            ->orderBy('attempt_number')->get()->groupBy('finance_recipient_id');
        $next = $recipients->whereIn('delivery_status', self::PENDING)
            ->map(fn (object $recipient): ?string => $this->dueAt($notification, $attempts->get($recipient->id)?->all() ?? [], $delays))->filter()->min();
        $status = match (true) {
            $statuses->every(fn (string $status): bool => $status === 'delivered') => 'delivered',
            $next !== null && $statuses->contains('delivered') => 'partial',
            $next !== null && $statuses->contains('processing') => 'processing',
            $next !== null => $statuses->contains('retry_wait') ? 'retry_wait' : 'queued',
            $statuses->contains('processing') => 'processing',
            $statuses->contains('failed_attention') => 'failed_attention',
            default => 'unknown',
        };
        $database->table('finance_notifications')->where('id', $notificationId)->update([
            'status' => $status, 'next_attempt_at' => $status === 'delivered' ? null : $next,
            'delivered_at' => $status === 'delivered' ? $recipients->max('delivered_at') : null,
        ]);
    }

    /** First attempt from the notification, later ones from the previous automatic failure; null when the budget is spent. */
    private function dueAt(object $notification, array $attempts, array $delays): ?string
    {
        $automatic = array_values(array_filter($attempts, fn (object $attempt): bool => $attempt->trigger_kind === 'automatic'));
        if (count($automatic) >= count($delays) || ($automatic !== [] && end($automatic)->result !== 'failed')) {
            return null;
        }
        $from = $automatic === [] ? $notification->created_at : end($automatic)->finished_at;

        return $from === null ? null : $this->plus($from, $delays[count($automatic)]);
    }

    private function now(): string
    {
        return DB::connection('mariadb')->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
    }

    /** DATETIME(6) text plus whole seconds; the fixed-width format compares correctly as a string. */
    private function plus(string $time, int $seconds): string
    {
        return (new DateTimeImmutable($time, new DateTimeZone('UTC')))->modify('+'.$seconds.' seconds')->format('Y-m-d H:i:s.u');
    }
}
