<?php

namespace App\Reservations;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Scheduled pre-trip reminders of ground transport orders (S-07-R1; D-054, D-258). One reminder is planned per order version,
 * frozen from the order's real UTC trip instant and its 12/24-hour offset, in the same save that creates the order. The worker
 * emits each due reminder once as a shared notification event with one inbox row per recipient: the active creator wherever
 * they work now and the active heads of the order's original department, deduplicated and never the Owner. It never depends on
 * a page being opened or on the finance notice. A due reminder whose trip has already started is cancelled, never sent late;
 * one whose order version, trip or offset no longer matches is cancelled and the current version is planned instead.
 * Following a reminder is personal (NotificationCenter) and never touches the order, finance or other recipients.
 *
 * Lock order: emission locks the candidate users, then the department, the order and the reminder, so identity rows come
 * before the order as in the staff commands and FinanceAlerts; planning locks the order, then its reminders. Each worker step
 * is its own short transaction, outside any other transaction, with no file, network or SMTP work.
 */
final class GroundReminders
{
    public const KIND = 'ground_trip_reminder';

    public const TITLE = 'notifications.ground_trip.title';

    public function __construct(private readonly TicketCreatorAccess $access) {}

    /**
     * Plans the reminder of the order's current version inside the caller's transaction and cancels any pending reminder of an
     * older version. A trip that has already started gets a cancelled reminder, so it is never sent and never planned again.
     *
     * @return string planned, passed (recorded as cancelled) or exists
     */
    public function plan(int $orderId): string
    {
        $database = DB::connection('mariadb');
        if ($database->getDriverName() !== 'mariadb' || $database->transactionLevel() < 1) {
            throw new RuntimeException('ground_reminder_invalid_context');
        }
        $order = $database->table('ground_transport_orders')->where('id', $orderId)->lockForUpdate()->first(['id', 'version', 'trip_at_utc', 'reminder_offset_hours']);
        if ($order === null) {
            throw new RuntimeException('ground_reminder_order_missing');
        }
        $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
        $reminders = $database->table('ground_trip_reminders')->where('ground_transport_order_id', $orderId)->orderBy('id')->lockForUpdate()->get(['id', 'order_version', 'status']);
        foreach ($reminders as $reminder) {
            if ($reminder->status === 'pending' && (int) $reminder->order_version !== (int) $order->version) {
                $this->cancel((int) $reminder->id, 'superseded', $now);
            }
        }
        if ($reminders->contains(fn (object $reminder): bool => (int) $reminder->order_version === (int) $order->version)) {
            return 'exists';
        }
        $trip = new DateTimeImmutable($order->trip_at_utc, new DateTimeZone('UTC'));
        $passed = $order->trip_at_utc <= $now;
        $due = $trip->modify('-'.(int) $order->reminder_offset_hours.' hours')->format('Y-m-d H:i:s.u');
        $database->table('ground_trip_reminders')->insert([
            'ground_transport_order_id' => $order->id, 'order_version' => $order->version, 'trip_at_utc' => $trip->format('Y-m-d H:i:s.u'),
            'offset_hours' => $order->reminder_offset_hours,
            // Accepted historical trips can precede the first representable deadline; they are cancelled, not invalid orders.
            'due_at_utc' => $due < '1000-01-01 00:00:00.000000' ? null : $due,
            'event_key' => self::KIND.':'.$order->id.':v'.$order->version,
            'status' => $passed ? 'cancelled' : 'pending', 'cancel_reason' => $passed ? 'trip_passed' : null,
            'created_at' => $now, 'notified_at' => null, 'cancelled_at' => $passed ? $now : null,
        ]);

        return $passed ? 'passed' : 'planned';
    }

    /**
     * Plans the current version of at most $limit orders that have none, oldest order first. Every planned order leaves the
     * candidate set, so orders saved before reminders existed are caught up in bounded batches. A failing order does not hold
     * back the rest of that batch; a persistently failing full batch still needs intervention before later orders can be planned.
     *
     * @return array{planned: int, passed: int, exists: int}
     */
    public function reconcile(int $limit): array
    {
        $database = $this->database($limit);
        $counts = ['planned' => 0, 'passed' => 0, 'exists' => 0];
        $orders = $database->table('ground_transport_orders as g')
            ->whereNotExists(fn (Builder $query) => $query->from('ground_trip_reminders as r')->whereColumn('r.ground_transport_order_id', 'g.id')->whereColumn('r.order_version', 'g.version'))
            ->orderBy('g.id')->limit($limit)->pluck('g.id');
        $failure = null;
        foreach ($orders as $id) {
            try {
                $counts[$database->transaction(fn (): string => $this->plan((int) $id), 3)]++;
            } catch (Throwable $error) {
                $failure ??= $error;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }

        return $counts;
    }

    /**
     * Rechecks at most $limit due pending reminders, never/least recently checked first and then earliest due. Reminders without
     * recipients stay pending for a fair revisit. A failure does not hold back the rest of that batch and is rethrown afterwards.
     *
     * @return array{notified: int, trip_passed: int, superseded: int, skipped: int}
     */
    public function deliverDue(int $limit): array
    {
        $database = $this->database($limit);
        $counts = ['notified' => 0, 'trip_passed' => 0, 'superseded' => 0, 'skipped' => 0];
        $due = $database->table('ground_trip_reminders')->where('status', 'pending')->where('due_at_utc', '<=', DB::raw('UTC_TIMESTAMP(6)'))
            ->orderByRaw('last_checked_at IS NOT NULL')->orderBy('last_checked_at')->orderBy('due_at_utc')->orderBy('id')->limit($limit)->pluck('id');
        $failure = null;
        foreach ($due as $id) {
            try {
                $result = $this->emit((int) $id);
                $counts[array_key_exists($result, $counts) ? $result : 'skipped']++;
            } catch (Throwable $error) {
                $failure ??= $error;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }

        return $counts;
    }

    /**
     * Emits one reminder once, after revalidating it against the locked order. The candidate users are locked first; if the
     * eligible set changed before the locks were held, the round starts again with the new set.
     *
     * @return string notified, or why not: not_found, exists, cancelled, not_due, trip_passed, superseded, waiting_recipients
     */
    public function emit(int $reminderId): string
    {
        $database = DB::connection('mariadb');
        if ($database->getDriverName() !== 'mariadb' || $database->transactionLevel() !== 0) {
            throw new RuntimeException('ground_reminder_invalid_context');
        }
        $order = $database->table('ground_trip_reminders as r')->join('ground_transport_orders as g', 'g.id', '=', 'r.ground_transport_order_id')
            ->where('r.id', $reminderId)->first(['g.id', 'g.creator_user_id', 'g.department_id']);
        if ($order === null) {
            return 'not_found';
        }
        for ($round = 0; $round < 3; $round++) {
            $candidates = $this->candidates($order);
            $result = $database->transaction(function () use ($database, $reminderId, $order, $candidates): ?string {
                $database->table('users')->whereIn('id', $candidates)->orderBy('id')->sharedLock()->get(['id']);
                $database->table('departments')->where('id', $order->department_id)->sharedLock()->first(['id']);
                $current = $database->table('ground_transport_orders')->where('id', $order->id)->lockForUpdate()
                    ->first(['id', 'public_id', 'creator_user_id', 'department_id', 'version', 'trip_at_utc', 'reminder_offset_hours']);
                $reminder = $database->table('ground_trip_reminders')->where('id', $reminderId)->lockForUpdate()->first();
                if ($reminder->status !== 'pending') {
                    return $reminder->status === 'notified' ? 'exists' : 'cancelled';
                }
                $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
                if ((int) $reminder->order_version !== (int) $current->version || $reminder->trip_at_utc !== $current->trip_at_utc
                    || (int) $reminder->offset_hours !== (int) $current->reminder_offset_hours) {
                    $this->cancel($reminderId, 'superseded', $now);
                    $this->plan((int) $current->id);

                    return 'superseded';
                }
                if ($now < $reminder->due_at_utc) {
                    return 'not_due';
                }
                if ($reminder->trip_at_utc <= $now) {
                    $this->cancel($reminderId, 'trip_passed', $now);

                    return 'trip_passed';
                }
                if ($this->candidates($current) !== $candidates) {
                    return null;
                }
                $database->table('ground_trip_reminders')->where('id', $reminderId)->update(['last_checked_at' => $now]);
                // No inbox rows means no delivery. Revisit fairly while the trip is still ahead, without inventing success.
                if ($candidates === []) {
                    return 'waiting_recipients';
                }
                $this->insert($current, $reminder, $candidates, $now);
                if ($database->table('ground_trip_reminders')->where('id', $reminderId)->where('status', 'pending')->update(['status' => 'notified', 'notified_at' => $now]) !== 1) {
                    throw new RuntimeException('ground_reminder_inconsistent');
                }

                return 'notified';
            }, 3);
            if ($result !== null) {
                return $result;
            }
        }
        throw new RuntimeException('ground_reminder_recipients_unstable');
    }

    /**
     * The reminder state of the order's current version for the detail page, under the same fresh scope as the order reads
     * (D-091): null when the order is outside the reader's scope, ['status' => 'unplanned'] while it has no reminder yet.
     *
     * @return array{status: string, due_at_utc?: string, notified_at?: ?string, cancel_reason?: ?string}|null
     */
    public function state(Session $session, string $publicId, bool $asOwner = false): ?array
    {
        $read = function (object $user) use ($publicId, $asOwner): ?array {
            $database = DB::connection('mariadb');
            $order = $database->table('ground_transport_orders')->where('public_id', $publicId)->first(['id', 'version', 'department_id', 'creator_user_id']);
            if ($order === null || (! $asOwner && ! self::readable(self::viewer($user), $order))) {
                return null;
            }
            $reminder = $database->table('ground_trip_reminders')->where('ground_transport_order_id', $order->id)->where('order_version', $order->version)
                ->first(['status', 'due_at_utc', 'notified_at', 'cancel_reason']);

            return $reminder === null ? ['status' => 'unplanned'] : (array) $reminder;
        };

        return $asOwner ? $this->access->asOwner($session, $read) : $this->access->asCreator($session, $read);
    }

    /**
     * The viewer's current role and department, read under the caller's locked session transaction.
     *
     * @return object{id: int, current_department_id: int, role: ?string, role_is_system: bool, department_code: ?string, department_active: bool}
     */
    public static function viewer(object $user): object
    {
        $database = DB::connection('mariadb');
        $role = $database->table('roles')->where('id', $user->current_role_id)->sharedLock()->first(['key', 'is_system']);
        $department = $database->table('departments')->where('id', $user->current_department_id)->sharedLock()->first(['code', 'status']);

        return (object) [
            'id' => (int) $user->id, 'current_department_id' => (int) $user->current_department_id,
            'role' => $role?->key, 'role_is_system' => (int) ($role->is_system ?? 0) === 1,
            'department_code' => $department?->code, 'department_active' => ($department->status ?? null) === 'active',
        ];
    }

    /**
     * Whether the viewer may read the order now (D-091 scope): an active RESERVATIONS employee who created it, or a head of
     * that department, still in the order's original department. A stored inbox path never grants this.
     */
    public static function readable(object $viewer, object $order): bool
    {
        return $viewer->role_is_system && $viewer->department_code === 'RESERVATIONS' && $viewer->department_active
            && in_array($viewer->role, TicketCreatorAccess::ROLES, true) && $viewer->current_department_id === (int) $order->department_id
            && ($viewer->role === 'department_head' || $viewer->id === (int) $order->creator_user_id);
    }

    /** The trip instant in Damascus local time, as entered and shown everywhere else. */
    public static function local(string $utc): string
    {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(TicketInput::TIMEZONE))->format('Y-m-d H:i');
    }

    /**
     * Active creator wherever they work now and active heads of the original department, never the Owner (D-258, as D-188).
     *
     * @return list<int>
     */
    private function candidates(object $order): array
    {
        return DB::connection('mariadb')->table('users as u')->join('roles as r', 'r.id', '=', 'u.current_role_id')
            ->where('u.status', 'active')->where('r.key', '<>', 'owner')
            ->where(fn (Builder $query) => $query->where('u.id', $order->creator_user_id)->orWhere(fn (Builder $head) => $head
                ->where('u.current_department_id', $order->department_id)->where('r.key', 'department_head')->where('r.is_system', 1)))
            ->orderBy('u.id')->pluck('u.id')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * The event and one inbox row per recipient. The stored summary carries only the public order number and the Damascus trip
     * time in the recipient's language; passenger and route are shown only to a freshly authorized reader. The path is a hint.
     */
    private function insert(object $order, object $reminder, array $recipients, string $now): void
    {
        $database = DB::connection('mariadb');
        $event = (int) $database->table('notification_events')->insertGetId([
            'event_key' => $reminder->event_key, 'kind' => self::KIND, 'source_module' => 'reservations', 'department_id' => $order->department_id,
            'finance_notification_id' => null, 'ground_trip_reminder_id' => $reminder->id, 'state' => 'open', 'occurred_at' => $now,
        ]);
        $users = $database->table('users')->whereIn('id', $recipients)->orderBy('id')->get(['id', 'preferred_locale']);
        foreach ($users as $user) {
            $database->table('user_notifications')->insert([
                'notification_event_id' => $event, 'recipient_user_id' => $user->id, 'title_key' => self::TITLE,
                'safe_summary' => mb_substr(__('notifications.ground_trip.summary', ['order' => $order->public_id, 'time' => self::local($reminder->trip_at_utc)], $user->preferred_locale), 0, 255),
                'target_path' => route('staff.reservation-ground.show', ['publicId' => $order->public_id], false),
                'priority' => 'normal', 'read_at' => null, 'acknowledged_at' => null, 'created_at' => $now,
            ]);
        }
    }

    private function cancel(int $reminderId, string $reason, string $now): void
    {
        if (DB::connection('mariadb')->table('ground_trip_reminders')->where('id', $reminderId)->where('status', 'pending')
            ->update(['status' => 'cancelled', 'cancel_reason' => $reason, 'cancelled_at' => $now]) !== 1) {
            throw new RuntimeException('ground_reminder_inconsistent');
        }
    }

    private function database(int $limit): Connection
    {
        $database = DB::connection('mariadb');
        if ($database->getDriverName() !== 'mariadb' || $database->transactionLevel() !== 0 || $limit < 1 || $limit > 100) {
            throw new RuntimeException('ground_reminder_invalid_context');
        }

        return $database;
    }
}
