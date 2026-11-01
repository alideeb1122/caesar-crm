<?php

namespace Tests\Feature;

use App\Attendance\AttendanceClock;
use App\Attendance\AttendanceReads;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AttendanceTestCase;

class AttendanceClockTest extends AttendanceTestCase
{
    /** A child PHP process signing in with the persisted staff session and starting regular work through the real service. */
    private const WORKER = <<<'PHP'
        [$base, $directory, $id, $timestamp, $key] = array_slice($argv, 1);
        require $base.'/vendor/autoload.php';
        $app = require $base.'/bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        config()->set('database.connections.mariadb', array_merge(config('database.connections.mariadb'), [
            'url' => null, 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'crm_ci_test',
            'username' => getenv('CRM_MARIADB_USERNAME'), 'password' => getenv('CRM_MARIADB_PASSWORD'),
            'unix_socket' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
        ]));
        config()->set('session.driver', 'file');
        Illuminate\Support\Facades\DB::connection('mariadb')->statement('SET timestamp = '.(int) $timestamp);
        $session = new Illuminate\Session\Store('owner', new Illuminate\Session\FileSessionHandler(new Illuminate\Filesystem\Filesystem, $directory, 120), $id);
        $session->start();
        try {
            $result = app(App\Attendance\AttendanceClock::class)->clockIn($session, $key, ['type' => 'regular']);
            echo json_encode(['ok' => true, 'event' => $result['event']['id']]);
        } catch (Illuminate\Validation\ValidationException $error) {
            echo json_encode(['ok' => false, 'errors' => $error->errors()]);
        }
        PHP;

    public static function boundaries(): array
    {
        return [
            'before 06:00 at a month end' => ['2026-10-31 05:59:59', '2026-10-30'], 'at 06:00 on a month start' => ['2026-11-01 06:00:00', '2026-11-01'],
            'before 06:00 on new year' => ['2027-01-01 05:59:59', '2026-12-31'], 'at 06:00 on new year' => ['2027-01-01 06:00:00', '2027-01-01'],
        ];
    }

    #[DataProvider('boundaries')]
    public function test_server_time_read_after_the_lock_sets_the_damascus_work_date(string $local, string $workDate): void
    {
        $this->recorder();
        $this->moveTo($local);
        $started = $this->clockIn();
        $this->assertSame([$workDate, $this->utc($local)], [$started['event']['work_date'], $started['event']['occurred_at_utc']]);
        $this->assertSame($workDate, $this->database->table('attendance_sessions')->where('id', $started['session']['id'])->value('work_date'));
    }

    public function test_start_and_end_are_atomic_replayable_and_the_end_keeps_the_original_day_after_06(): void
    {
        $this->recorder();
        $sales = $this->department('SALES');
        $this->moveTo('2026-10-31 22:00:00');
        $in = $this->clockIn(key: str_repeat('a', 32));
        $this->assertSame(['open', 1, false], [$in['session']['status'], $in['session']['version'], $in['replayed']]);
        $start = $this->database->table('attendance_events')->where('id', $in['event']['id'])->first();
        $this->assertSame(['employee', $this->staff['department'], '2026-10-31'], [$start->source, (int) $start->department_id, $start->work_date]);
        $attempt = $this->database->table('command_attempts')->where('id', $start->command_attempt_id)->first();
        $this->assertSame([AttendanceClock::CLOCK_IN, 'self', 'completed', 'attendance_event', $in['event']['id']],
            [$attempt->command_type, $attempt->scope_key, $attempt->state, $attempt->result_kind, (int) $attempt->result_id]);
        $audit = $this->database->table('audit_events')->where('event_type', 'attendance.clocked_in')->sole();
        $this->assertSame([$this->staff['id'], $this->staff['department'], $this->staff['department'], 'attendance_session', $in['session']['id']],
            [(int) $audit->actor_user_id, (int) $audit->actor_department_id, (int) $audit->department_id, $audit->subject_type, (int) $audit->subject_id]);

        $this->tick(10);
        $replay = $this->clockIn(key: str_repeat('a', 32));
        $this->assertSame([$in['event'], true], [$replay['event'], $replay['replayed']]);
        $this->refused('idempotency_conflict', fn () => $this->clockIn('overtime', key: str_repeat('a', 32)));
        $this->assertSame([1, 1], [$this->database->table('attendance_events')->count(), $this->database->table('command_attempts')->where('command_type', 'like', 'attendance.%')->count()]);

        // Ends after 06:00 of the next civil day and after a transfer: the exit still belongs to the start's day and department.
        $this->moveTo('2026-11-01 06:30:00');
        $this->transfer('staff', $sales);
        $out = $this->clockOut($in, key: str_repeat('b', 32));
        $exitAudit = $this->database->table('audit_events')->where('event_type', 'attendance.clocked_out')->sole();
        $this->assertSame([$sales, $this->staff['department']], [(int) $exitAudit->actor_department_id, (int) $exitAudit->department_id]);
        $this->assertSame(['clock_out', 'regular', '2026-10-31', $this->utc('2026-11-01 06:30:00')],
            [$out['event']['event_type'], $out['event']['session_type'], $out['event']['work_date'], $out['event']['occurred_at_utc']]);
        $this->assertSame(['completed', 2], [$out['session']['status'], $out['session']['version']]);
        $this->assertSame($this->staff['department'], (int) $this->database->table('attendance_events')->where('id', $out['event']['id'])->value('department_id'));
        $this->assertEquals($start, $this->database->table('attendance_events')->where('id', $in['event']['id'])->first());
        // A start replay keeps its frozen movement and reports the session's current state separately.
        $this->assertSame([$in['event'], ['id' => $in['session']['id'], 'status' => 'completed', 'version' => 2]],
            array_values(array_intersect_key($this->clockIn(key: str_repeat('a', 32)), ['event' => 1, 'session' => 1])));

        $this->tick(5);
        $this->assertSame([$out['event'], true], [($again = $this->clockOut($in, key: str_repeat('b', 32)))['event'], $again['replayed']]);
        $this->refused('session_stale', fn () => $this->clockOut($in));
        $repeat = $this->clockIn();
        $this->assertSame(['2026-11-01', 'open', 1, $sales], [$repeat['event']['work_date'], $repeat['session']['status'], $repeat['session']['version'], (int) $this->database->table('attendance_events')->where('id', $repeat['event']['id'])->value('department_id')]);
        $this->assertSame([3, 2], [$this->database->table('attendance_events')->count(), $this->database->table('attendance_sessions')->count()]);
        $this->assertSame(0, $this->database->table('command_attempts')->where('state', 'processing')->count());
    }

    public function test_malformed_or_client_timed_input_is_refused_without_an_attempt(): void
    {
        $this->recorder();
        $started = $this->clockIn();
        $clock = app(AttendanceClock::class);
        $session = $this->staffSession;
        $close = ['session_id' => $started['session']['id'], 'version' => 1, 'type' => 'regular'];
        foreach ([
            fn () => $clock->clockIn($session, 'short', ['type' => 'regular']),
            fn () => $clock->clockIn($session, $this->key(), ['type' => 'Regular']),
            fn () => $clock->clockIn($session, $this->key(), ['type' => 'regular', 'occurred_at' => '2026-10-01 08:00:00']),
            fn () => $clock->clockOut($session, $this->key(), ['type' => 'regular', 'version' => 1]),
            fn () => $clock->clockOut($session, $this->key(), ['session_id' => '0'.$started['session']['id']] + $close),
            fn () => $clock->clockOut($session, $this->key(), ['version' => 0] + $close),
            fn () => $clock->clockOut($session, $this->key(), ['version' => 1.0] + $close),
            fn () => $clock->attempt($session, 'clock_in ', $this->key()),
        ] as $malformed) {
            try {
                $malformed();
                $this->fail('Malformed attendance input must be refused.');
            } catch (ValidationException $error) {
                $this->assertNotEmpty($error->errors());
            }
        }
        $this->assertSame(['open', 1], [$this->database->table('attendance_sessions')->value('status'), $this->attempts()]);
    }

    public static function recorders(): array
    {
        return [
            'hr role' => ['hr', true, null, false], 'head of an inactive department' => ['department_head', false, null, false],
            'department head' => ['department_head', true, null, true], 'employee of the HR department' => ['employee', true, 'HR', true],
        ];
    }

    #[DataProvider('recorders')]
    public function test_only_active_employees_and_heads_of_active_departments_record(string $role, bool $active, ?string $code, bool $allowed): void
    {
        $this->recorder($role, $active);
        if ($code !== null) {
            $this->database->table('departments')->where('id', $this->staff['department'])->update(['code' => $code]);
        }
        // An Owner login is never a staff recorder, whatever its rights elsewhere.
        $this->expectRejected(fn () => app(AttendanceClock::class)->clockIn($this->session, $this->key(), ['type' => 'regular']));
        if ($allowed) {
            $this->assertSame($this->staff['department'], (int) $this->database->table('attendance_events')
                ->where('id', $this->clockIn()['event']['id'])->value('department_id'));
        } else {
            $this->forbidden(fn () => $this->clockIn());
            $this->forbidden(fn () => app(AttendanceReads::class)->current($this->staffSession));
        }
        $this->assertSame($allowed ? 1 : 0, $this->database->table('attendance_sessions')->count());
        $this->assertSame($allowed ? 1 : 0, $this->attempts());
    }

    public function test_close_needs_the_actor_open_session_version_and_type_so_a_stale_tab_cannot_close_a_later_one(): void
    {
        $this->recorder();
        $this->member('colleague', 'employee', $this->staff['department']);
        $this->moveTo('2026-10-05 09:00:00');
        $first = $this->clockIn(key: str_repeat('c', 32));
        $this->refused('session_stale', fn () => $this->clockOut(['event' => ['session_type' => 'overtime']] + $first));
        $this->refused('session_stale', fn () => $this->clockOut(['session' => ['version' => 2] + $first['session']] + $first));
        $this->refused('session_stale', fn () => $this->clockOut($first, 'colleague'));
        $this->tick(60);
        $this->clockOut($first);
        $this->tick(60);
        $second = $this->clockIn();
        $this->refused('session_stale', fn () => $this->clockOut($first));
        $this->refused('already_open', fn () => $this->clockIn());
        $this->refused('already_open', fn () => $this->clockIn('overtime'));
        $this->assertSame(['open', 1], [($row = $this->database->table('attendance_sessions')->where('id', $second['session']['id'])->first())->status, (int) $row->version]);
        $this->assertSame(0, $this->database->table('command_attempts')->where('actor_user_id', $this->actors['colleague']['id'])->count());

        // The attempt lookup is the actor's own: the frozen first movement beside the session's current state.
        $lookup = app(AttendanceClock::class)->attempt($this->staffSession, 'clock_in', str_repeat('c', 32));
        $this->assertSame([$first['event'], ['id' => $first['session']['id'], 'status' => 'completed', 'version' => 2]], [$lookup['event'], $lookup['session']]);
        $this->assertNull(app(AttendanceClock::class)->attempt($this->actors['colleague']['session'], 'clock_in', str_repeat('c', 32)));
        $this->assertNull(app(AttendanceClock::class)->attempt($this->staffSession, 'clock_out', str_repeat('c', 32)));
    }

    public function test_overtime_needs_a_completed_regular_and_may_follow_one_that_crossed_06(): void
    {
        $this->recorder();
        $this->moveTo('2026-10-06 04:00:00');
        $this->refused('overtime_requires_regular', fn () => $this->clockIn('overtime'));
        $regular = $this->clockIn();
        $this->moveTo('2026-10-06 07:00:00');
        $this->assertSame('2026-10-05', $this->clockOut($regular)['event']['work_date']);
        $this->assertTrue(app(AttendanceReads::class)->current($this->staffSession)['overtime_allowed']);
        $overtime = $this->clockIn('overtime');
        $this->assertSame(['overtime', '2026-10-06'], [$overtime['event']['session_type'], $overtime['event']['work_date']]);
        $this->refused('already_open', fn () => $this->clockIn());
        $this->tick(600);
        $this->clockOut($overtime);
        // Adjacent at the same instant is not an overlap, and several overtime sessions are allowed.
        $again = $this->clockIn('overtime');
        $this->assertSame([$this->utc('2026-10-06 07:10:00'), '2026-10-06'], [$again['event']['occurred_at_utc'], $again['event']['work_date']]);
        $this->tick(60);
        $this->clockOut($again);
        $this->moveTo('2026-10-08 10:00:00');
        $this->refused('overtime_requires_regular', fn () => $this->clockIn('overtime'));
        $this->assertSame(0, $this->database->table('command_attempts')->where('state', 'processing')->count());
        $this->assertSame(3, $this->database->table('attendance_sessions')->where('status', 'completed')->count());
    }

    public function test_a_session_open_for_24_hours_closes_at_its_boundary_for_review_and_counts_zero(): void
    {
        $this->recorder();
        $this->moveTo('2026-10-10 09:00:00');
        $open = $this->clockIn();
        $this->moveTo('2026-10-11 10:00:00');
        $this->refused('session_auto_closed', fn () => $this->clockOut($open));
        $row = $this->database->table('attendance_sessions')->where('id', $open['session']['id'])->first();
        $this->assertSame(['pending_review', 2, $this->utc('2026-10-11 09:00:00'), $this->utc('2026-10-11 10:00:00')],
            [$row->status, (int) $row->version, $row->auto_closed_at_utc, $row->updated_at]);
        $auto = $this->database->table('attendance_events')->where('id', $row->end_event_id)->first();
        $this->assertSame(['server_auto', null, $this->utc('2026-10-11 09:00:00'), $this->utc('2026-10-11 10:00:00'), '2026-10-10', $this->staff['department']],
            [$auto->source, $auto->command_attempt_id, $auto->occurred_at_utc, $auto->created_at, $auto->work_date, (int) $auto->department_id]);
        $audit = $this->database->table('audit_events')->where('event_type', 'attendance.auto_closed')->sole();
        $this->assertSame([null, null, null, $this->staff['department'], (int) $row->id],
            [$audit->actor_user_id, $audit->actor_role_id, $audit->actor_department_id, (int) $audit->department_id, (int) $audit->subject_id]);
        $this->assertSame(1, $this->database->table('command_attempts')->where('command_type', 'like', 'attendance.%')->count());

        // A review-pending regular is no prerequisite for overtime, does not block new work, and closing again is a no-op.
        $this->refused('overtime_requires_regular', fn () => $this->clockIn('overtime'));
        $this->clockIn();
        $this->refused('session_auto_closed', fn () => $this->clockOut($open));
        $this->assertSame(1, $this->database->table('attendance_events')->where('source', 'server_auto')->count());
        $this->assertSame('pending_review', $this->database->table('attendance_sessions')->where('id', $open['session']['id'])->value('status'));
        $day = app(AttendanceReads::class)->day($this->staffSession, ['work_date' => '2026-10-10']);
        $this->assertSame([0, 1, 28800, null], [$day['regular_seconds'], $day['pending_review_sessions'], $day['remaining_regular_seconds'], $day['regular_deficit_seconds']]);
    }

    public static function closeBoundaries(): array
    {
        return ['one second before' => ['2026-10-11 08:59:59', 'completed'], 'exactly 24 hours' => ['2026-10-11 09:00:00', 'pending_review']];
    }

    #[DataProvider('closeBoundaries')]
    public function test_manual_exit_at_the_24_hour_boundary_requires_hr_review(string $exit, string $status): void
    {
        $this->recorder();
        $this->moveTo('2026-10-10 09:00:00');
        $started = $this->clockIn();
        $this->moveTo($exit);
        if ($status === 'pending_review') {
            $this->refused('session_auto_closed', fn () => $this->clockOut($started));
        } else {
            $this->clockOut($started);
        }
        $row = $this->database->table('attendance_sessions')->where('id', $started['session']['id'])->first();
        $this->assertSame($status, $row->status);
        $this->assertSame($status === 'pending_review' ? $this->utc($exit) : null, $row->auto_closed_at_utc);
        $this->assertSame(2, $this->database->table('attendance_events')->count());
    }

    public function test_auto_close_without_its_audit_does_not_partially_commit(): void
    {
        $this->recorder();
        $this->moveTo('2026-10-10 09:00:00');
        $started = $this->clockIn();
        $this->moveTo('2026-10-11 10:00:00');
        $this->database->unprepared("CREATE TRIGGER attendance_auto_audit_failure_test BEFORE INSERT ON audit_events FOR EACH ROW BEGIN IF NEW.event_type = 'attendance.auto_closed' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'attendance_auto_audit_failure_test'; END IF; END");
        try {
            $this->assertAuditFailure(fn () => $this->clockOut($started));
            $row = $this->database->table('attendance_sessions')->where('id', $started['session']['id'])->first();
            $this->assertSame(['open', 1, null, null, 1, 1], [$row->status, (int) $row->version, $row->end_event_id,
                $row->auto_closed_at_utc, $this->database->table('attendance_events')->count(), $this->attempts()]);
        } finally {
            $this->database->unprepared('DROP TRIGGER IF EXISTS attendance_auto_audit_failure_test');
        }
        $this->refused('session_auto_closed', fn () => $this->clockOut($started));
        $this->assertSame('pending_review', $this->database->table('attendance_sessions')->where('id', $started['session']['id'])->value('status'));
    }

    public function test_audit_failure_rolls_back_movement_session_and_attempt(): void
    {
        $this->recorder();
        $trigger = "CREATE TRIGGER attendance_audit_failure_test BEFORE INSERT ON audit_events FOR EACH ROW BEGIN IF NEW.event_type IN ('attendance.clocked_in', 'attendance.clocked_out') THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'attendance_audit_failure_test'; END IF; END";
        $this->database->unprepared($trigger);
        try {
            $this->assertAuditFailure(fn () => $this->clockIn(key: str_repeat('d', 32)));
            $this->assertSame([0, 0, 0], [$this->database->table('attendance_events')->count(), $this->database->table('attendance_sessions')->count(),
                $this->attempts()]);
            $this->database->unprepared('DROP TRIGGER attendance_audit_failure_test');
            $started = $this->clockIn(key: str_repeat('d', 32));
            $this->assertFalse($started['replayed']);
            $this->tick(60);
            $this->database->unprepared($trigger);
            $this->assertAuditFailure(fn () => $this->clockOut($started, key: str_repeat('e', 32)));
            $this->assertSame(['open', 1, 1, 1], [$this->database->table('attendance_sessions')->value('status'), (int) $this->database->table('attendance_sessions')->value('version'),
                $this->database->table('attendance_events')->count(), $this->attempts()]);
        } finally {
            $this->database->unprepared('DROP TRIGGER IF EXISTS attendance_audit_failure_test');
        }
        $this->assertSame(['completed', false], [($out = $this->clockOut($started, key: str_repeat('e', 32)))['session']['status'], $out['replayed']]);
    }

    public function test_two_concurrent_start_workers_record_one_session_and_one_clean_refusal(): void
    {
        $this->recorder();
        $this->staffSession->save();
        $this->tick(10);
        config()->set('database.connections.mariadb_peer', config('database.connections.mariadb'));
        $peer = DB::connection('mariadb_peer');
        $workers = [];
        try {
            // Both workers queue on the same user row lock, then race for it once the peer releases it.
            $peer->beginTransaction();
            $peer->table('users')->where('id', $this->staff['id'])->lockForUpdate()->first();
            foreach (['f', 'g'] as $key) {
                $workers[] = $this->worker(str_repeat($key, 32));
            }
            $deadline = microtime(true) + 30;
            do {
                usleep(50000);
                $waiting = (int) $this->database->selectOne("SELECT COUNT(*) AS waiting FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND INFO LIKE '%for update%' AND INFO LIKE '%users%'")->waiting;
            } while ($waiting < 2 && microtime(true) < $deadline);
            $this->assertSame(2, $waiting);
            $peer->rollBack();
            $results = array_map(fn (array $worker): array => $this->finish($worker), $workers);
            $workers = [];
        } finally {
            while ($peer->transactionLevel() > 0) {
                $peer->rollBack();
            }
            DB::purge('mariadb_peer');
            foreach ($workers as [$process]) {
                proc_terminate($process);
            }
        }
        usort($results, fn (array $left, array $right): int => $right['ok'] <=> $left['ok']);
        $this->assertTrue($results[0]['ok']);
        $this->assertSame(['ok' => false, 'errors' => ['attendance' => [__('attendance.already_open')]]], $results[1]);
        $this->assertSame([1, 1, 1], [$this->database->table('attendance_sessions')->count(), $this->database->table('attendance_events')->count(),
            $this->database->table('command_attempts')->where('state', 'completed')->count()]);
        $this->assertSame(0, $this->database->table('command_attempts')->where('state', 'processing')->count());
    }

    private function attempts(): int
    {
        return $this->database->table('command_attempts')->where('command_type', 'like', 'attendance.%')->count();
    }

    private function worker(string $key): array
    {
        $process = proc_open([PHP_BINARY, '-r', self::WORKER, base_path(), $this->sessionDirectory, $this->staffSession->getId(), (string) $this->now, $key],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        fclose($pipes[0]);

        return [$process, $pipes];
    }

    private function finish(array $worker): array
    {
        [$process, $pipes] = $worker;
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        $result = json_decode($output, true);
        $this->assertIsArray($result, 'Attendance worker failed: '.$errors);

        return $result;
    }

    private function assertAuditFailure(callable $action): void
    {
        try {
            $action();
            $this->fail('A movement without its audit record must not commit.');
        } catch (QueryException $error) {
            $this->assertSame(1644, (int) $error->errorInfo[1]);
        }
    }

    private function expectRejected(callable $action): void
    {
        try {
            $action();
            $this->fail('An Owner login must not record attendance.');
        } catch (ValidationException $error) {
            $this->assertSame([__('login.reauthenticate')], $error->errors()['login']);
        }
    }
}
