<?php

namespace Tests\Feature;

use App\Attendance\AttendanceMaintenance;
use App\Attendance\AttendanceReads;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Support\AttendanceTestCase;

class AttendanceMaintenanceTest extends AttendanceTestCase
{
    /** A child PHP process running one bounded maintenance pass at the given server time through the real service. */
    private const WORKER = <<<'PHP'
        [$base, $timestamp] = array_slice($argv, 1);
        require $base.'/vendor/autoload.php';
        $app = require $base.'/bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        config()->set('database.connections.mariadb', array_merge(config('database.connections.mariadb'), [
            'url' => null, 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'crm_ci_test',
            'username' => getenv('CRM_MARIADB_USERNAME'), 'password' => getenv('CRM_MARIADB_PASSWORD'),
            'unix_socket' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
        ]));
        Illuminate\Support\Facades\DB::connection('mariadb')->statement('SET timestamp = '.(int) $timestamp);
        echo json_encode(app(App\Attendance\AttendanceMaintenance::class)->closeDue(25));
        PHP;

    public function test_a_session_is_left_before_24_hours_and_closed_for_review_at_the_exact_boundary_once(): void
    {
        $this->recorder();
        $this->moveTo('2026-10-10 09:00:00');
        $open = $this->clockIn();
        $this->moveTo('2026-10-11 08:59:59');
        $this->assertSame(['closed' => 0, 'skipped' => 0, 'failed' => 0, 'reference' => null], app(AttendanceMaintenance::class)->closeDue());
        $this->assertSame(['open', 1], [($row = $this->row($open))->status, (int) $row->version]);

        $this->moveTo('2026-10-11 09:00:00');
        $this->assertSame(0, Artisan::call('attendance:close-overdue', ['--limit' => '25']));
        $this->assertSame('closed: 1, already reconciled: 0, failed: 0', trim(Artisan::output()));
        $row = $this->row($open);
        $this->assertSame(['pending_review', 2, $this->utc('2026-10-11 09:00:00'), $this->utc('2026-10-11 09:00:00')],
            [$row->status, (int) $row->version, $row->auto_closed_at_utc, $row->updated_at]);
        $auto = $this->database->table('attendance_events')->where('id', $row->end_event_id)->first();
        $this->assertSame(['server_auto', null, $this->utc('2026-10-11 09:00:00'), '2026-10-10', $this->staff['department']],
            [$auto->source, $auto->command_attempt_id, $auto->occurred_at_utc, $auto->work_date, (int) $auto->department_id]);
        $audit = $this->database->table('audit_events')->where('event_type', 'attendance.auto_closed')->sole();
        $this->assertSame([null, null, null, $this->staff['department'], (int) $row->id, 'success'],
            [$audit->actor_user_id, $audit->actor_role_id, $audit->actor_department_id, (int) $audit->department_id, (int) $audit->subject_id, $audit->result]);
        $day = app(AttendanceReads::class)->day($this->staffSession, ['work_date' => '2026-10-10']);
        $this->assertSame([0, 1], [$day['regular_seconds'], $day['pending_review_sessions']]);

        // Later passes find nothing due: no second movement, audit or version.
        $this->tick(60);
        $this->assertSame(['closed' => 0, 'skipped' => 0, 'failed' => 0, 'reference' => null], app(AttendanceMaintenance::class)->closeDue());
        $this->assertSame(0, Artisan::call('attendance:close-overdue'));
        $this->assertSame([1, 1, 2], [$this->database->table('attendance_events')->where('source', 'server_auto')->count(),
            $this->database->table('audit_events')->where('event_type', 'attendance.auto_closed')->count(), (int) $this->row($open)->version]);
    }

    public function test_the_limit_is_validated_and_bounds_each_pass_oldest_first(): void
    {
        $this->recorder();
        $this->member('second', 'employee', $this->department('SALES'));
        $this->moveTo('2026-10-10 09:00:00');
        $first = $this->clockIn();
        $this->moveTo('2026-10-10 09:05:00');
        $second = $this->clockIn(actor: 'second');
        $this->moveTo('2026-10-11 10:00:00');

        foreach (['0', '101', 'x', '-1'] as $limit) {
            $this->assertSame(1, Artisan::call('attendance:close-overdue', ['--limit' => $limit]));
            $this->assertSame('limit must be 1-100', trim(Artisan::output()));
        }
        foreach ([0, 101] as $limit) {
            try {
                app(AttendanceMaintenance::class)->closeDue($limit);
                $this->fail('An unbounded maintenance pass must be refused.');
            } catch (InvalidArgumentException) {
            }
        }
        $this->assertSame(['open', 'open'], [$this->row($first)->status, $this->row($second)->status]);

        $this->assertSame(['closed' => 1, 'skipped' => 0, 'failed' => 0, 'reference' => null], app(AttendanceMaintenance::class)->closeDue(1));
        $this->assertSame(['pending_review', 'open'], [$this->row($first)->status, $this->row($second)->status]);
        $this->assertSame(['closed' => 1, 'skipped' => 0, 'failed' => 0, 'reference' => null], app(AttendanceMaintenance::class)->closeDue(1));
        $this->assertSame([$this->utc('2026-10-11 09:05:00'), $this->actors['second']['department']],
            [$this->row($second)->auto_closed_at_utc, (int) $this->row($second)->department_id]);
        $this->assertSame(['closed' => 0, 'skipped' => 0, 'failed' => 0, 'reference' => null], app(AttendanceMaintenance::class)->closeDue(1));
        $this->assertSame(2, $this->database->table('audit_events')->where('event_type', 'attendance.auto_closed')->count());
    }

    public function test_a_suspended_account_in_an_inactive_department_does_not_strand_its_open_period(): void
    {
        $this->recorder();
        $this->moveTo('2026-10-10 09:00:00');
        $open = $this->clockIn();
        // No login is needed or possible afterwards; the worker records no staff action.
        $this->database->table('users')->where('id', $this->staff['id'])->update(['status' => 'suspended']);
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['status' => 'inactive']);
        $this->clock($this->instant('2026-10-11 09:30:00'));

        $this->assertSame(0, Artisan::call('attendance:close-overdue', ['--limit' => '25']));
        $row = $this->row($open);
        $this->assertSame(['pending_review', $this->utc('2026-10-11 09:00:00'), '2026-10-10', $this->staff['department']],
            [$row->status, $row->auto_closed_at_utc, $row->work_date, (int) $row->department_id]);
        $this->assertSame($this->staff['department'], (int) $this->database->table('audit_events')->where('event_type', 'attendance.auto_closed')->sole()->department_id);
    }

    public function test_production_never_runs_the_command(): void
    {
        $this->recorder();
        $this->moveTo('2026-10-10 09:00:00');
        $open = $this->clockIn();
        $this->moveTo('2026-10-11 10:00:00');
        $environment = app()['env'];
        app()['env'] = 'production';
        try {
            $this->assertSame(1, Artisan::call('attendance:close-overdue'));
        } finally {
            app()['env'] = $environment;
        }
        $this->assertSame('open', $this->row($open)->status);
    }

    public function test_an_audit_failure_rolls_back_that_closure_and_fails_the_pass_without_details(): void
    {
        $this->recorder();
        $this->moveTo('2026-10-10 09:00:00');
        $open = $this->clockIn();
        $this->moveTo('2026-10-11 10:00:00');
        $this->database->unprepared("CREATE TRIGGER attendance_maintenance_audit_failure_test BEFORE INSERT ON audit_events FOR EACH ROW BEGIN IF NEW.event_type = 'attendance.auto_closed' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'attendance_maintenance_audit_failure_test'; END IF; END");
        try {
            $this->assertSame(1, Artisan::call('attendance:close-overdue', ['--limit' => '25']));
            $output = trim(Artisan::output());
            $this->assertMatchesRegularExpression('/^closed: 0, already reconciled: 0, failed: 1, reference: [0-9a-f]{16}$/', $output);
            $this->assertStringNotContainsString('attendance_maintenance_audit_failure_test', $output);
            $row = $this->row($open);
            $this->assertSame(['open', 1, null, null, 1, 0], [$row->status, (int) $row->version, $row->end_event_id, $row->auto_closed_at_utc,
                $this->database->table('attendance_events')->count(), $this->database->table('audit_events')->where('event_type', 'attendance.auto_closed')->count()]);
        } finally {
            $this->database->unprepared('DROP TRIGGER IF EXISTS attendance_maintenance_audit_failure_test');
        }
        $this->assertSame(['closed' => 1, 'skipped' => 0, 'failed' => 0, 'reference' => null], app(AttendanceMaintenance::class)->closeDue());
        $this->assertSame('pending_review', $this->row($open)->status);
    }

    public function test_two_concurrent_workers_close_one_session_once(): void
    {
        $this->recorder();
        $this->moveTo('2026-10-10 09:00:00');
        $open = $this->clockIn();
        $this->moveTo('2026-10-11 10:00:00');
        config()->set('database.connections.mariadb_peer', config('database.connections.mariadb'));
        $peer = DB::connection('mariadb_peer');
        $workers = [];
        try {
            // Both workers select the same due user, then queue on its row lock until the peer releases it.
            $peer->beginTransaction();
            $peer->table('users')->where('id', $this->staff['id'])->lockForUpdate()->first();
            foreach ([1, 2] as $ignored) {
                $workers[] = $this->worker();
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
        usort($results, fn (array $left, array $right): int => $right['closed'] <=> $left['closed']);
        $this->assertSame([['closed' => 1, 'skipped' => 0, 'failed' => 0, 'reference' => null], ['closed' => 0, 'skipped' => 1, 'failed' => 0, 'reference' => null]], $results);
        $this->assertSame(['pending_review', 2, 1, 1], [($row = $this->row($open))->status, (int) $row->version,
            $this->database->table('attendance_events')->where('source', 'server_auto')->count(),
            $this->database->table('audit_events')->where('event_type', 'attendance.auto_closed')->count()]);
    }

    private function row(array $started): object
    {
        return $this->database->table('attendance_sessions')->where('id', $started['session']['id'])->first();
    }

    private function worker(): array
    {
        $process = proc_open([PHP_BINARY, '-r', self::WORKER, base_path(), (string) $this->now],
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
        $this->assertIsArray($result, 'Attendance maintenance worker failed: '.$errors);

        return $result;
    }
}
