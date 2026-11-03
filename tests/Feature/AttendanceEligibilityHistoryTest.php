<?php

namespace Tests\Feature;

use App\Identity\EligibilityHistory;
use App\Identity\StaffActivation;
use App\Identity\StaffFirstLogin;
use App\Organization\Departments;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use RuntimeException;
use Tests\Support\StaffSetupTestCase;

/** ATT5 migration 70 and its real lifecycle capture; history rows are cleaned here so the shared fixtures can delete users. */
class AttendanceEligibilityHistoryTest extends StaffSetupTestCase
{
    private const HISTORY = 'Refusing rollback of attendance eligibility history after activation or capture.';

    private const NOW = 1790800030;

    /** @var array<int, array{process: resource, pipes: array}> */
    private array $workers = [];

    /** A real second process: the Owner session file is shared; credentials come from the inherited environment only. */
    private const WORKER = <<<'PHP'
        [$base, $directory, $id, $timestamp, $mode, $code] = array_slice($argv, 1);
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
        if ($mode === 'activate') {
            echo json_encode(app(App\Identity\EligibilityHistory::class)->activate());
        } else {
            $session = new Illuminate\Session\Store('owner', new Illuminate\Session\FileSessionHandler(new Illuminate\Filesystem\Filesystem, $directory, 120), $id);
            $session->start();
            echo json_encode(['id' => app(App\Organization\Departments::class)->createForOwner($session,
                ['code' => $code, 'name_ar' => 'قسم', 'name_en' => 'Race', 'display_order' => 3])]);
        }
        PHP;

    protected function tearDown(): void
    {
        // A failed wait leaves live children: end and join them first, so none commits into the cleanup or a later test.
        foreach (array_keys($this->workers) as $worker) {
            $this->closeWorker($worker);
        }
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            if (config('database.connections.mariadb_writer') !== null) {
                DB::connection('mariadb_writer')->rollBack(0);
                DB::purge('mariadb_writer');
            }
            foreach (['crm_eligibility_user_fail', 'crm_eligibility_department_fail'] as $trigger) {
                $this->database->statement('DROP TRIGGER IF EXISTS '.$trigger);
            }
            if (! Schema::connection('mariadb')->hasTable('attendance_eligibility_activation')) {
                $this->migration()->up();
            }
            $this->database->table('attendance_user_eligibility_changes')->delete();
            $this->database->table('attendance_department_status_changes')->delete();
            $this->database->table('attendance_eligibility_activation')->update(['activated_at' => null, 'audit_event_id' => null]);
        }
        parent::tearDown();
    }

    public function test_migration_enables_nothing_and_capture_is_inert_before_activation(): void
    {
        $this->assertNull($this->database->table('attendance_eligibility_activation')->where('id', 1)->value('activated_at'));
        $this->activeStaff();
        app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'Ready']);
        // Regression (ATT5 review P1): the real Owner commands complete through the eligibility-first transaction.
        $this->assertSame('active', $this->database->table('users')->where('id', $this->staff['id'])->value('status'));
        $this->assertSame('active', $this->database->table('departments')->where('id', $this->staff['department'])->value('status'));
        // The Owner bootstrap writes its own user.activated; each staff and department event is counted by its subject.
        foreach (['department.created' => $this->staff['department'], 'user.created' => $this->staff['id'], 'user.activated' => $this->staff['id'],
            'department.activated' => $this->staff['department']] as $event => $subject) {
            $this->assertSame(1, $this->database->table('audit_events')->where('event_type', $event)->where('subject_id', $subject)->count(), $event);
        }
        $this->assertSame(0, $this->database->table('attendance_user_eligibility_changes')->count());
        $this->assertSame(0, $this->database->table('attendance_department_status_changes')->count());
        $this->assertNull($this->database->table('attendance_eligibility_activation')->where('id', 1)->value('activated_at'));
    }

    public function test_activation_is_explicit_idempotent_and_snapshots_one_instant_without_backfill(): void
    {
        $this->prepareStaff();
        $this->app->instance('env', 'production');
        $this->artisan('attendance:activate-eligibility-history')->assertExitCode(1);
        $this->app->instance('env', 'testing');
        $this->assertNull($this->database->table('attendance_eligibility_activation')->where('id', 1)->value('activated_at'));

        $this->clock(1790803600);
        $this->artisan('attendance:activate-eligibility-history')->expectsOutputToContain('activated at '.gmdate('Y-m-d H:i:s', 1790803600))->assertExitCode(0);
        $marker = $this->database->table('attendance_eligibility_activation')->where('id', 1)->sole();
        $this->assertSame(gmdate('Y-m-d H:i:s', 1790803600).'.000000', $marker->activated_at);
        $audit = $this->database->table('audit_events')->where('id', $marker->audit_event_id)->sole();
        $this->assertSame('attendance.eligibility_activated', $audit->event_type);
        $this->assertNull($audit->actor_user_id);

        $users = $this->database->table('attendance_user_eligibility_changes')->orderBy('user_id')->get();
        $this->assertSame($this->database->table('users')->orderBy('id')->pluck('id')->all(), $users->pluck('user_id')->all());
        $pending = $users->firstWhere('user_id', $this->staff['id']);
        $this->assertSame(['pending_first_login', $this->staff['department']], [$pending->status, (int) $pending->department_id]);
        $departments = $this->database->table('attendance_department_status_changes')->get();
        $this->assertSame($this->database->table('departments')->orderBy('id')->pluck('status', 'id')->all(), $departments->sortBy('department_id')->pluck('status', 'department_id')->all());
        $this->assertSame('inactive', $departments->firstWhere('department_id', $this->staff['department'])->status);
        // One instant and one audit reference; nothing claims an earlier time.
        foreach ($users->concat($departments) as $row) {
            $this->assertSame(['activation_snapshot', $marker->activated_at, (int) $marker->audit_event_id], [$row->source, $row->effective_at, (int) $row->source_audit_event_id]);
        }

        $this->clock(1790807200);
        $this->artisan('attendance:activate-eligibility-history')->expectsOutputToContain('already activated at '.$marker->activated_at)->assertExitCode(0);
        $this->assertSame($users->count(), $this->database->table('attendance_user_eligibility_changes')->count());
        $this->assertSame(1, $this->database->table('audit_events')->where('event_type', 'attendance.eligibility_activated')->count());
    }

    public function test_lifecycle_commands_capture_their_own_change_with_their_audit_event_after_activation(): void
    {
        $activatedAt = app(EligibilityHistory::class)->activate()['activated_at'];
        // Order of marker reads, audit inserts and history inserts: the marker is read first, never after the audit insert.
        $order = [];
        DB::listen(function (QueryExecuted $query) use (&$order): void {
            $sql = strtolower(ltrim($query->sql));
            if (str_starts_with($sql, 'select') && str_contains($sql, '`attendance_eligibility_activation`')) {
                $order[] = 'marker';
            } elseif (str_starts_with($sql, 'insert into `audit_events`')) {
                $order[] = 'audit';
            } elseif (str_starts_with($sql, 'insert into `attendance_user_eligibility_changes`') || str_starts_with($sql, 'insert into `attendance_department_status_changes`')) {
                $order[] = 'history';
            }
        });
        $this->activeStaff();
        app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'Ready']);
        // department.created, user.created, user.activated, department.activated: each its own marker-first transaction.
        $this->assertSame(4, count(array_keys($order, 'history', true)));
        foreach (array_keys($order, 'history', true) as $index) {
            $this->assertSame('audit', $order[$index - 1]);
            $this->assertContains('marker', array_slice($order, 0, $index - 1));
        }
        $this->assertSame(4, count(array_keys($order, 'marker', true)));

        $users = $this->database->table('attendance_user_eligibility_changes')->where('user_id', $this->staff['id'])->orderBy('id')->get();
        $this->assertSame(['account_created', 'account_activated'], $users->pluck('source')->all());
        $this->assertSame(['pending_first_login', 'active'], $users->pluck('status')->all());
        $this->assertSame(['user.created', 'user.activated'], $users->map(fn ($row) => $this->audit($row)->event_type)->all());
        $departments = $this->database->table('attendance_department_status_changes')->where('department_id', $this->staff['department'])->orderBy('id')->get();
        $this->assertSame(['department_created', 'department_activated'], $departments->pluck('source')->all());
        $this->assertSame(['department.created', 'department.activated'], $departments->map(fn ($row) => $this->audit($row)->event_type)->all());
        foreach ($users->concat($departments) as $row) {
            $this->assertSame($this->audit($row)->occurred_at, $row->effective_at);
            $this->assertGreaterThanOrEqual($activatedAt, $row->effective_at);
        }
        // Only the activation snapshot of the Owner exists for any earlier instant.
        $this->assertSame(1, $this->database->table('attendance_user_eligibility_changes')->where('source', 'activation_snapshot')->count());
    }

    public function test_history_failure_rolls_back_the_lifecycle_change_with_it(): void
    {
        app(EligibilityHistory::class)->activate();
        $this->prepareStaff();
        $this->database->table('users')->where('id', $this->staff['id'])->update(['recovery_email_verified_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        app(StaffFirstLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD);
        $this->database->unprepared("CREATE TRIGGER crm_eligibility_user_fail BEFORE INSERT ON attendance_user_eligibility_changes FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'test eligibility failure'");
        $this->failing(fn () => app(StaffActivation::class)->activate($this->staffSession));
        $this->assertSame('pending_first_login', $this->database->table('users')->where('id', $this->staff['id'])->value('status'));
        $this->assertSame(0, $this->database->table('user_status_changes')->where('user_id', $this->staff['id'])->count());
        $this->assertSame(0, $this->database->table('audit_events')->where('event_type', 'user.activated')->where('subject_id', $this->staff['id'])->count());
        $this->database->statement('DROP TRIGGER crm_eligibility_user_fail');
        app(StaffActivation::class)->activate($this->staffSession);

        $this->database->unprepared("CREATE TRIGGER crm_eligibility_department_fail BEFORE INSERT ON attendance_department_status_changes FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'test eligibility failure'");
        $this->failing(fn () => app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'Ready']));
        $this->assertSame('inactive', $this->database->table('departments')->where('id', $this->staff['department'])->value('status'));
        $this->assertSame(0, $this->database->table('audit_events')->where('event_type', 'department.activated')->count());
        $this->assertSame(0, $this->database->transactionLevel());
    }

    public function test_activation_waits_for_a_writer_holding_the_marker_and_writes_nothing_meanwhile(): void
    {
        config()->set('database.connections.mariadb_writer', config('database.connections.mariadb'));
        $writer = DB::connection('mariadb_writer');
        $writer->beginTransaction();
        $writer->table('attendance_eligibility_activation')->where('id', 1)->sharedLock()->first();
        $this->database->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $this->failing(fn () => app(EligibilityHistory::class)->activate());
        $this->assertSame(0, $this->database->table('attendance_user_eligibility_changes')->count());
        $this->assertSame(0, $this->database->table('audit_events')->where('event_type', 'attendance.eligibility_activated')->count());

        $writer->commit();
        $this->assertTrue(app(EligibilityHistory::class)->activate()['activated']);
        // Neither side starts inside a caller's transaction, where an earlier read view or lock could exist.
        $this->login($this->session, self::NOW);
        $this->database->beginTransaction();
        try {
            app(EligibilityHistory::class)->activate();
            $this->fail('Eligibility activation must own the outermost transaction.');
        } catch (LogicException) {
        }
        try {
            app(Departments::class)->createForOwner($this->session, ['code' => 'NESTED', 'name_ar' => 'قسم', 'name_en' => 'Nested', 'display_order' => 2]);
            $this->fail('An Owner command must refuse a surrounding transaction.');
        } catch (RuntimeException $error) {
            $this->assertSame('Owner login requires MariaDB without a surrounding transaction.', $error->getMessage());
        }
        $this->database->rollBack();
    }

    /** Real processes: a department writer holding the marker share lock is waited for, then lies inside the snapshot. */
    public function test_race_writer_first_is_captured_once_by_the_activation_snapshot(): void
    {
        $this->login($this->session, self::NOW);
        $this->session->save();
        $lock = $this->lockConnection();
        $lock->beginTransaction();
        // Parks the writer after its marker share lock, at its Owner row lock.
        $lock->table('users')->where('id', $this->database->table('users')->value('id'))->lockForUpdate()->first();
        $writer = $this->worker('department', 'RACEA');
        $this->waitFor('%for update%', 'users');
        $activation = $this->worker('activate');
        $this->waitFor('%for update%', 'attendance_eligibility_activation');
        $lock->rollBack();
        $created = $this->finish($writer);
        $activated = $this->finish($activation);

        $this->assertTrue($activated['activated']);
        $rows = $this->database->table('attendance_department_status_changes')->where('department_id', $created['id'])->get();
        $this->assertSame([['activation_snapshot', 'inactive', $activated['activated_at']]], $rows->map(fn ($row) => [$row->source, $row->status, $row->effective_at])->all());
        $this->assertSame(1, $this->database->table('audit_events')->where('event_type', 'department.created')->where('subject_id', $created['id'])->count());
    }

    /** Real processes: a writer arriving while activation holds the marker waits, then records its own change once, after it. */
    public function test_race_activation_first_is_followed_by_one_captured_change(): void
    {
        $this->login($this->session, self::NOW);
        $existing = app(Departments::class)->createForOwner($this->session, ['code' => 'OLD', 'name_ar' => 'قسم', 'name_en' => 'Old', 'display_order' => 1]);
        $this->session->save();
        $lock = $this->lockConnection();
        $lock->beginTransaction();
        // Parks the activation after its marker lock and snapshot, at the foreign key check of this department.
        $lock->table('departments')->where('id', $existing)->lockForUpdate()->first();
        $activation = $this->worker('activate');
        $this->waitFor('insert into%', 'attendance_department_status_changes');
        $writer = $this->worker('department', 'RACEB');
        $this->waitFor('%lock in share mode%', 'attendance_eligibility_activation');
        $lock->rollBack();
        $activated = $this->finish($activation);
        $created = $this->finish($writer);

        $this->assertTrue($activated['activated']);
        $this->assertSame(['activation_snapshot'], $this->database->table('attendance_department_status_changes')->where('department_id', $existing)->pluck('source')->all());
        $rows = $this->database->table('attendance_department_status_changes')->where('department_id', $created['id'])->get();
        $this->assertCount(1, $rows);
        $audit = $this->database->table('audit_events')->where('event_type', 'department.created')->where('subject_id', $created['id'])->sole();
        $this->assertSame(['department_created', 'inactive', (int) $audit->id], [$rows[0]->source, $rows[0]->status, (int) $rows[0]->source_audit_event_id]);
        $this->assertGreaterThanOrEqual($activated['activated_at'], $rows[0]->effective_at);
    }

    public function test_rollback_refuses_before_any_ddl_once_activated_and_an_unused_schema_round_trips(): void
    {
        $this->migration()->down();
        $this->assertFalse(Schema::connection('mariadb')->hasTable('attendance_eligibility_activation'));
        $this->migration()->up();
        $this->assertNull($this->database->table('attendance_eligibility_activation')->where('id', 1)->value('activated_at'));

        app(EligibilityHistory::class)->activate();
        try {
            $this->migration()->down();
            $this->fail('Rollback must preserve eligibility history.');
        } catch (RuntimeException $error) {
            $this->assertSame(self::HISTORY, $error->getMessage());
        }
        foreach (['attendance_eligibility_activation', 'attendance_user_eligibility_changes', 'attendance_department_status_changes'] as $table) {
            $this->assertTrue(Schema::connection('mariadb')->hasTable($table));
        }
        $this->assertSame(1, $this->database->table('attendance_user_eligibility_changes')->count());
    }

    private function lockConnection(): ConnectionInterface
    {
        config()->set('database.connections.mariadb_writer', config('database.connections.mariadb'));

        return DB::connection('mariadb_writer');
    }

    /** Every started worker until it is joined, so teardown can end it before releasing locks or cleaning the database. */
    private function worker(string $mode, string $code = ''): int
    {
        $process = proc_open([PHP_BINARY, '-d', 'zend.exception_ignore_args=1', '-r', self::WORKER, base_path(), $this->sessionDirectory, $this->session->getId(), (string) self::NOW, $mode, $code],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $this->workers[] = ['process' => $process, 'pipes' => $pipes];

        return array_key_last($this->workers);
    }

    /** Bounded, non-blocking join of one worker; a worker past its deadline is terminated and the test fails. */
    private function finish(int $worker): array
    {
        ['process' => $process, 'pipes' => $pipes] = $this->workers[$worker];
        $output = '';
        $errors = '';
        $deadline = microtime(true) + 25;
        do {
            $output .= stream_get_contents($pipes[1]);
            $errors .= stream_get_contents($pipes[2]);
            $status = proc_get_status($process);
            if (! $status['running']) {
                $output .= stream_get_contents($pipes[1]);
                $errors .= stream_get_contents($pipes[2]);
                $this->closeWorker($worker);
                $result = json_decode($output, true);
                $this->assertSame(0, $status['exitcode'], 'Eligibility worker failed: '.$errors);
                $this->assertIsArray($result, 'Eligibility worker failed: '.$errors);

                return $result;
            }
            usleep(20000);
        } while (microtime(true) < $deadline);
        $this->closeWorker($worker);
        $this->fail('Eligibility worker exceeded its bounded completion time.');
    }

    private function closeWorker(int $worker): void
    {
        ['process' => $process, 'pipes' => $pipes] = $this->workers[$worker];
        unset($this->workers[$worker]);
        if (proc_get_status($process)['running']) {
            proc_terminate($process, 9);
        }
        foreach ([1, 2] as $pipe) {
            fclose($pipes[$pipe]);
        }
        proc_close($process);
    }

    /** Waits until another connection is blocked running a statement on $table that matches $pattern. */
    private function waitFor(string $pattern, string $table): void
    {
        for ($attempt = 0; $attempt < 200; $attempt++) {
            if ($this->database->selectOne('SELECT COUNT(*) AS waiting FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND INFO LIKE ? AND INFO LIKE ?',
                [$pattern, '%`'.$table.'`%'])->waiting > 0) {
                return;
            }
            usleep(50000);
        }
        $this->fail('The worker never reached its lock wait on '.$table.'.');
    }

    private function audit(object $row): object
    {
        return $this->database->table('audit_events')->where('id', $row->source_audit_event_id)->sole();
    }

    private function failing(callable $action): void
    {
        try {
            $action();
            $this->fail('The persistence failure must propagate.');
        } catch (QueryException) {
            $this->assertSame(0, $this->database->transactionLevel());
        }
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_11_03_000070_add_attendance_eligibility_history.php');
    }
}
