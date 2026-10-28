<?php

namespace Tests\Feature;

use App\Reservations\GroundCreation;
use App\Reservations\GroundReminders;
use App\Reservations\TicketInput;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Support\GroundTestCase;

/**
 * Real MariaDB ground trip reminders (S-07-R1; D-054, D-258) through GroundCreation, the reminder worker and the shared
 * notification tables. The MariaDB session clock is moved with SET timestamp; nothing in the business services is mocked.
 * The order row is changed directly only to stand in for the future Ground correction, which is not implemented here.
 */
class GroundRemindersTest extends GroundTestCase
{
    private function reminders(): GroundReminders
    {
        return app(GroundReminders::class);
    }

    private function now(): int
    {
        return (int) $this->database->selectOne('SELECT UNIX_TIMESTAMP() AS t')->t;
    }

    /** The Damascus form value of an instant $seconds from the given time, as staff enter it (minutes only). */
    private function tripIn(int $seconds, ?int $from = null): string
    {
        return (new DateTimeImmutable('@'.(($from ?? $this->now()) + $seconds)))->setTimezone(new DateTimeZone(TicketInput::TIMEZONE))->format('Y-m-d\TH:i');
    }

    private function create(array $overrides = [], string $key = '1', array $files = []): object
    {
        return $this->order(app(GroundCreation::class)->create($this->staffSession, $this->key($key), $this->input($overrides), $files)['public_id']);
    }

    private function reminderOf(object $order, int $version = 1): object
    {
        return $this->database->table('ground_trip_reminders')->where('ground_transport_order_id', $order->id)->where('order_version', $version)->sole();
    }

    /** Another account of the department (or of $department), written directly: recipient selection reads only these columns. */
    private function member(string $code, string $role, ?int $department = null, string $status = 'active'): int
    {
        $roleId = $this->database->table('roles')->where('key', $role)->value('id') ?? $this->database->table('roles')->insertGetId([
            'key' => $role, 'name_ar' => 'دور', 'name_en' => 'Role', 'is_system' => 1, 'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);

        return (int) $this->database->table('users')->insertGetId([
            'account_code' => 'CR-REM'.$code, 'display_name_ar' => 'عضو', 'display_name_en' => 'Member', 'must_change_password' => 0,
            'current_department_id' => $department ?? $this->staff['department'], 'current_role_id' => $roleId, 'status' => $status, 'preferred_locale' => 'en',
            'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
    }

    private function department(string $code): int
    {
        return (int) $this->database->table('departments')->insertGetId([
            'code' => $code, 'name_ar' => 'قسم آخر', 'name_en' => 'Other department', 'status' => 'active', 'display_order' => 2,
            'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
    }

    /** @return list<int> recipient ids of the reminder's event, in id order */
    private function recipients(object $order, int $version = 1): array
    {
        return $this->database->table('user_notifications as n')->join('notification_events as e', 'e.id', '=', 'n.notification_event_id')
            ->where('e.ground_trip_reminder_id', $this->reminderOf($order, $version)->id)->orderBy('n.recipient_user_id')
            ->pluck('n.recipient_user_id')->map(fn ($id): int => (int) $id)->all();
    }

    public function test_creation_plans_one_frozen_reminder_in_the_same_save_and_replay_or_refusal_adds_none(): void
    {
        $this->creator();
        $order = $this->create();
        $reminder = $this->reminderOf($order);
        // 2026-11-01 14:30 Damascus is 11:30 UTC; the reminder is due 24 real hours earlier, never at midnight.
        $this->assertSame(['2026-11-01 11:30:00.000000', 24, '2026-10-31 11:30:00.000000', 'pending', null, null, null, 'ground_trip_reminder:'.$order->id.':v1', $order->created_at],
            [$reminder->trip_at_utc, (int) $reminder->offset_hours, $reminder->due_at_utc, $reminder->status, $reminder->cancel_reason, $reminder->notified_at,
                $reminder->cancelled_at, $reminder->event_key, $reminder->created_at]);
        $this->assertSame(0, $this->database->table('notification_events')->count(), 'Planning never emits.');

        app(GroundCreation::class)->create($this->staffSession, $this->key('1'), $this->input());
        $this->assertSame(1, $this->database->table('ground_trip_reminders')->count(), 'A replay plans nothing new.');
        $this->refused(fn () => app(GroundCreation::class)->create($this->staffSession, $this->key('2'), $this->input(['supplier_id' => (string) ($this->supplier + 99)])),
            ValidationException::class, 'supplier_id');
        $this->assertSame(1, $this->database->table('ground_trip_reminders')->count(), 'A refused save plans nothing.');

        $twelve = $this->reminderOf($this->create(['reminder_offset_hours' => '12', 'trip_datetime' => '2026-11-02T01:15'], '3'));
        $this->assertSame(['2026-11-01 22:15:00.000000', '2026-11-01 10:15:00.000000', 12], [$twelve->trip_at_utc, $twelve->due_at_utc, (int) $twelve->offset_hours]);

        // A trip that already started is recorded as never to be sent.
        $past = $this->reminderOf($this->create(['trip_datetime' => $this->tripIn(-3600)], '4'));
        $this->assertSame(['cancelled', 'trip_passed'], [$past->status, $past->cancel_reason]);
    }

    public function test_worker_waits_for_the_due_time_then_notifies_creator_and_active_heads_once_and_never_the_owner(): void
    {
        $this->creator();
        $head = $this->member('H1', 'department_head');
        $this->member('H2', 'department_head', null, 'suspended');
        $this->member('H3', 'department_head', $this->department('ELSEWHERE'));
        $this->member('E2', 'employee');
        $this->member('HR', 'hr');
        $owner = (int) $this->database->table('users')->where('account_code', $this->credentials['account_code'])->value('id');
        $base = $this->now();
        $order = $this->create(['trip_datetime' => $this->tripIn(30 * 3600, $base)]);

        $this->assertSame(['notified' => 0, 'trip_passed' => 0, 'superseded' => 0, 'skipped' => 0], $this->reminders()->deliverDue(10));
        $this->assertSame('pending', $this->reminderOf($order)->status);

        $this->clock($base + 6 * 3600 + 120);
        $this->assertSame(1, $this->reminders()->deliverDue(10)['notified']);
        $reminder = $this->reminderOf($order);
        $event = $this->database->table('notification_events')->sole();
        $this->assertSame(['notified', 'ground_trip_reminder:'.$order->id.':v1', 'ground_trip_reminder', 'reservations', (int) $order->department_id, null, (int) $reminder->id, 'open', $reminder->notified_at],
            [$reminder->status, $event->event_key, $event->kind, $event->source_module, (int) $event->department_id, $event->finance_notification_id, (int) $event->ground_trip_reminder_id, $event->state, $event->occurred_at]);
        $this->assertSame([$this->staff['id'], $head], $this->recipients($order));
        $this->assertNotContains($owner, $this->recipients($order));

        $rows = $this->database->table('user_notifications')->orderBy('recipient_user_id')->get();
        $time = GroundReminders::local($reminder->trip_at_utc);
        foreach ($rows as $row) {
            $locale = (int) $row->recipient_user_id === $head ? 'en' : 'ar';
            $this->assertSame(['notifications.ground_trip.title', trans('notifications.ground_trip.summary', ['order' => $order->public_id, 'time' => $time], $locale),
                '/staff/reservations/ground/'.$order->public_id, 'normal', null, null, $reminder->notified_at],
                [$row->title_key, $row->safe_summary, $row->target_path, $row->priority, $row->read_at, $row->acknowledged_at, $row->created_at]);
            $this->assertStringNotContainsString($order->passenger_name, $row->safe_summary, 'The stored summary carries no passenger name.');
        }

        // Later runs and a direct second emission add nothing.
        $this->clock($base + 7 * 3600);
        $this->assertSame(0, $this->reminders()->deliverDue(10)['notified']);
        $this->assertSame('exists', $this->reminders()->emit((int) $reminder->id));
        $this->assertSame([1, 2], [$this->database->table('notification_events')->count(), $this->database->table('user_notifications')->count()]);
    }

    public function test_an_accepted_historical_trip_keeps_creation_and_replay_without_an_unrepresentable_deadline(): void
    {
        $this->creator();
        $input = ['trip_datetime' => '1000-01-01T03:00'];
        $order = $this->create($input);
        $reminder = $this->reminderOf($order);
        $this->assertStringStartsWith('1000-', $order->trip_at_utc);
        $this->assertSame(['cancelled', 'trip_passed', null], [$reminder->status, $reminder->cancel_reason, $reminder->due_at_utc]);
        $this->assertSame($order->id, $this->create($input)->id);
        $this->assertSame([1, 1, 1, 0], [$this->database->table('ground_transport_orders')->count(), $this->database->table('ground_trip_reminders')->count(),
            $this->database->table('finance_notifications')->count(), $this->database->table('notification_events')->count()]);
    }

    public function test_no_recipient_keeps_a_reminder_pending_without_starving_a_later_deliverable_trip(): void
    {
        $this->creator();
        $first = $this->create(['trip_datetime' => $this->tripIn(2 * 3600)]);
        $second = $this->create(['trip_datetime' => $this->tripIn(3 * 3600)], '2');
        $other = $this->member('E2', 'employee');
        $this->database->table('ground_transport_orders')->where('id', $second->id)->update(['creator_user_id' => $other]);
        $this->database->table('users')->where('id', $this->staff['id'])->update(['status' => 'suspended']);
        $this->assertSame(0, $this->reminders()->deliverDue(1)['notified']);
        $waiting = $this->reminderOf($first);
        $this->assertSame(['pending', null], [$waiting->status, $waiting->notified_at]);
        $this->assertNotNull($waiting->last_checked_at);
        $this->assertSame(0, $this->database->table('notification_events')->count());
        $this->assertSame(1, $this->reminders()->deliverDue(1)['notified']);
        $this->assertSame([$other], $this->recipients($second));
        $this->database->table('users')->where('id', $this->staff['id'])->update(['status' => 'active']);
        $this->assertSame(1, $this->reminders()->deliverDue(1)['notified']);
        $this->assertSame([$this->staff['id']], $this->recipients($first));
        $this->assertSame(2, $this->database->table('notification_events')->count());
    }

    public function test_a_creator_who_heads_the_department_gets_one_row(): void
    {
        $this->creator('department_head');
        $other = $this->member('H1', 'department_head');
        $order = $this->create(['trip_datetime' => $this->tripIn(2 * 3600)]);
        $this->assertSame(1, $this->reminders()->deliverDue(10)['notified']);
        $this->assertSame([$this->staff['id'], $other], $this->recipients($order));
    }

    public function test_missed_due_time_is_caught_up_while_the_trip_is_ahead_but_a_started_trip_is_never_reminded(): void
    {
        $this->creator();
        $base = $this->now();
        $soon = $this->create(['trip_datetime' => $this->tripIn(2 * 3600, $base)], '1');
        $later = $this->create(['trip_datetime' => $this->tripIn(3 * 86400, $base)], '2');
        $passing = $this->create(['trip_datetime' => $this->tripIn(86400 + 3600, $base)], '3');

        // Created 22 hours inside its 24-hour window: due at once, emitted on the next run.
        $this->assertSame(1, $this->reminders()->deliverDue(10)['notified']);
        $this->assertSame('notified', $this->reminderOf($soon)->status);

        // The worker was down: one reminder is 12 hours late with its trip still ahead, the other's trip already started.
        $this->clock($base + 2 * 86400 + 12 * 3600);
        $this->assertSame(['notified' => 1, 'trip_passed' => 1, 'superseded' => 0, 'skipped' => 0], $this->reminders()->deliverDue(10));
        $this->assertSame('notified', $this->reminderOf($later)->status);
        $this->assertSame(['cancelled', 'trip_passed'], [$this->reminderOf($passing)->status, $this->reminderOf($passing)->cancel_reason]);
        $this->assertSame(0, $this->database->table('notification_events')->where('ground_trip_reminder_id', $this->reminderOf($passing)->id)->count());
    }

    public function test_a_changed_version_or_trip_cancels_the_obsolete_reminder_and_plans_the_current_version_once(): void
    {
        $this->creator();
        $base = $this->now();
        $due = $this->create(['trip_datetime' => $this->tripIn(2 * 3600, $base)], '1');
        $waiting = $this->create(['trip_datetime' => $this->tripIn(3 * 86400, $base)], '2');
        $sent = $this->create(['trip_datetime' => $this->tripIn(3 * 3600, $base)], '3');
        $this->assertSame('notified', $this->reminders()->emit((int) $this->reminderOf($sent)->id));
        $eventBefore = $this->database->table('notification_events')->sole();

        // Stand-in for the future Ground correction: a new version with a new trip time.
        foreach ([$due, $waiting, $sent] as $order) {
            $this->database->table('ground_transport_orders')->where('id', $order->id)
                ->update(['version' => 2, 'trip_at_utc' => DB::raw('trip_at_utc + INTERVAL 5 DAY'), 'reminder_offset_hours' => 12]);
        }
        // Revalidated at emission: the due one is never sent for its old version.
        $this->assertSame(['notified' => 0, 'trip_passed' => 0, 'superseded' => 1, 'skipped' => 0], $this->reminders()->deliverDue(10));
        $this->assertSame(['cancelled', 'superseded'], [$this->reminderOf($due)->status, $this->reminderOf($due)->cancel_reason]);
        // The other two are replanned by the bounded reconcile step; the sent one keeps its history.
        $this->assertSame(['planned' => 2, 'passed' => 0, 'exists' => 0], $this->reminders()->reconcile(10));
        $this->assertSame(['planned' => 0, 'passed' => 0, 'exists' => 0], $this->reminders()->reconcile(10));
        $this->assertSame(['cancelled', 'superseded'], [$this->reminderOf($waiting)->status, $this->reminderOf($waiting)->cancel_reason]);
        $this->assertSame('notified', $this->reminderOf($sent)->status);
        $this->assertEquals($eventBefore, $this->database->table('notification_events')->sole());
        foreach ([$due, $waiting, $sent] as $order) {
            $fresh = $this->order($order->public_id);
            $next = $this->reminderOf($order, 2);
            $this->assertSame(['pending', $fresh->trip_at_utc, 12, 'ground_trip_reminder:'.$order->id.':v2'], [$next->status, $next->trip_at_utc, (int) $next->offset_hours, $next->event_key]);
            $this->assertSame(2, $this->database->table('ground_trip_reminders')->where('ground_transport_order_id', $order->id)->count());
        }
    }

    public function test_reconcile_plans_orders_saved_before_reminders_in_bounded_batches(): void
    {
        $this->creator();
        $base = $this->now();
        $orders = [];
        foreach (['1' => 3 * 86400, '2' => 4 * 86400, '3' => -7200, '4' => 5 * 86400] as $key => $offset) {
            $orders[] = $this->create(['trip_datetime' => $this->tripIn($offset, $base)], $key);
        }
        // Orders saved before S-07-R1 have no reminder at all.
        $this->database->table('ground_trip_reminders')->delete();

        $this->assertSame(['planned' => 2, 'passed' => 0, 'exists' => 0], $this->reminders()->reconcile(2));
        $this->assertSame(['planned' => 1, 'passed' => 1, 'exists' => 0], $this->reminders()->reconcile(2));
        $this->assertSame(['planned' => 0, 'passed' => 0, 'exists' => 0], $this->reminders()->reconcile(2));
        $this->assertSame(['pending', 'pending', 'cancelled', 'pending'], array_map(fn (object $order): string => $this->reminderOf($order)->status, $orders));
    }

    public function test_reminders_ignore_finance_state_and_never_change_the_finance_notice(): void
    {
        $this->creator();
        // One notice is due for sending, the other waits for its unscanned file; neither is delivered.
        $plain = $this->create(['trip_datetime' => $this->tripIn(2 * 3600)], '1');
        $withFile = $this->create(['trip_datetime' => $this->tripIn(3 * 3600)], '2', [$this->upload()]);
        $notices = $this->database->table('finance_notifications')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
        $this->assertNull($notices[1]['next_attempt_at']);

        $this->assertSame(2, $this->reminders()->deliverDue(10)['notified']);
        $this->assertSame(['notified', 'notified'], [$this->reminderOf($plain)->status, $this->reminderOf($withFile)->status]);
        $this->assertSame($notices, $this->database->table('finance_notifications')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all());
        $this->assertSame(0, $this->database->table('finance_delivery_attempts')->count());
    }

    public function test_recipients_are_chosen_when_due_from_active_accounts_and_the_original_department(): void
    {
        $this->creator();
        $head = $this->member('H1', 'department_head');
        $orders = [];
        foreach (['1', '2', '3'] as $key) {
            $orders[] = $this->create(['trip_datetime' => $this->tripIn(2 * 3600)], $key);
        }
        $this->assertSame('notified', $this->reminders()->emit((int) $this->reminderOf($orders[0])->id));
        $this->assertSame([$this->staff['id'], $head], $this->recipients($orders[0]));

        // The creator and the head both move away: the creator is still reminded, the former head no longer.
        $elsewhere = $this->department('ELSEWHERE');
        $this->database->table('users')->whereIn('id', [$this->staff['id'], $head])->update(['current_department_id' => $elsewhere]);
        $this->assertSame('notified', $this->reminders()->emit((int) $this->reminderOf($orders[1])->id));
        $this->assertSame([$this->staff['id']], $this->recipients($orders[1]));

        // With no active recipient, no event can honestly be called delivered; it waits while the trip is ahead.
        $this->database->table('users')->where('id', $this->staff['id'])->update(['status' => 'suspended']);
        $this->assertSame('waiting_recipients', $this->reminders()->emit((int) $this->reminderOf($orders[2])->id));
        $this->assertSame([], $this->recipients($orders[2]));
        $this->assertSame(2, $this->database->table('notification_events')->count());
        $this->assertSame('pending', $this->reminderOf($orders[2])->status);
    }

    public function test_worker_steps_refuse_an_outer_transaction_or_an_unbounded_batch(): void
    {
        $this->creator();
        $order = $this->create(['trip_datetime' => $this->tripIn(2 * 3600)]);
        foreach ([fn () => $this->reminders()->deliverDue(0), fn () => $this->reminders()->reconcile(101), fn () => $this->reminders()->plan((int) $order->id)] as $call) {
            try {
                $call();
                $this->fail('The worker context must be refused.');
            } catch (RuntimeException $error) {
                $this->assertSame('ground_reminder_invalid_context', $error->getMessage());
            }
        }
        $this->database->beginTransaction();
        try {
            $this->reminders()->emit((int) $this->reminderOf($order)->id);
            $this->fail('Emission opens its own transaction.');
        } catch (RuntimeException $error) {
            $this->assertSame('ground_reminder_invalid_context', $error->getMessage());
        } finally {
            $this->database->rollBack();
        }
        $this->assertSame('pending', $this->reminderOf($order)->status);
    }

    public function test_the_scheduled_command_plans_and_emits_with_a_bounded_limit(): void
    {
        $this->creator();
        $order = $this->create(['trip_datetime' => $this->tripIn(2 * 3600)]);
        $this->database->table('ground_trip_reminders')->delete();
        $this->assertSame(1, Artisan::call('reservations:ground-reminders', ['--limit' => '0']));
        $this->assertSame(0, $this->database->table('ground_trip_reminders')->count());
        $this->assertSame(0, Artisan::call('reservations:ground-reminders', ['--limit' => '10']));
        $this->assertStringContainsString('planned: 1, past trips: 0, notified: 1', Artisan::output());
        $this->assertSame('notified', $this->reminderOf($order)->status);
    }

    public function test_two_worker_processes_blocked_on_the_same_order_emit_exactly_once(): void
    {
        $this->creator();
        $head = $this->member('H1', 'department_head');
        // The worker processes run on the real clock, so the trip is two real hours ahead and the reminder already due.
        $order = $this->create(['trip_datetime' => $this->tripIn(2 * 3600, time())]);
        $reminder = $this->reminderOf($order);
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            config()->set('database.connections.mariadb', array_merge(config('database.connections.mariadb'), [
                'url' => null, 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'crm_ci_test',
                'username' => getenv('CRM_MARIADB_USERNAME'), 'password' => getenv('CRM_MARIADB_PASSWORD'), 'unix_socket' => '',
            ]));
            echo $app->make(App\Reservations\GroundReminders::class)->emit((int) getenv('GROUND_TEST_REMINDER'));
            PHP;
        $processes = [];
        $this->database->beginTransaction();
        $this->database->table('ground_transport_orders')->where('id', $order->id)->lockForUpdate()->first();
        try {
            for ($index = 0; $index < 2; $index++) {
                $process = new Process([PHP_BINARY, '-r', $script], base_path(), ['APP_KEY' => config('app.key'), 'GROUND_TEST_REMINDER' => (string) $reminder->id], null, 20);
                $process->start();
                $processes[] = $process;
            }
            $deadline = microtime(true) + 10;
            while ((int) $this->database->selectOne("SELECT COUNT(*) AS waiting FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND DB = 'crm_ci_test' AND INFO LIKE '%for update%'")->waiting < 2) {
                if (microtime(true) >= $deadline) {
                    $this->fail('Both workers must reach the same order lock.');
                }
                usleep(10000);
            }
        } catch (\Throwable $error) {
            foreach ($processes as $process) {
                $process->stop();
            }
            throw $error;
        } finally {
            $this->database->rollBack();
        }
        try {
            $results = [];
            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
                $results[] = $process->getOutput();
            }
            sort($results);
            $this->assertSame(['exists', 'notified'], $results);
            $this->assertSame([1, 2], [$this->database->table('notification_events')->count(), $this->database->table('user_notifications')->count()]);
            $this->assertSame([$this->staff['id'], $head], $this->recipients($order));
        } finally {
            foreach ($processes as $process) {
                $process->stop();
            }
        }
    }
}
