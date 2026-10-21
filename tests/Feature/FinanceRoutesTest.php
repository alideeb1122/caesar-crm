<?php

namespace Tests\Feature;

use App\Finance\FinanceRoutes;
use App\Identity\StaffActivation;
use App\Identity\StaffFirstLogin;
use App\Identity\StaffLogin;
use App\Organization\Departments;
use App\Organization\StaffAccountCreation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Support\StaffSetupTestCase;

/** Real MariaDB finance recipient service: current head scope, ledger replay/conflict, periods, audit atomicity and concurrency. */
class FinanceRoutesTest extends StaffSetupTestCase
{
    private const OBSERVED = ['finance_routes', 'command_attempts', 'audit_events'];

    private FinanceRoutes $routes;

    private array $employee;

    private int $keys = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(0, $this->database->table('finance_routes')->count());
        $this->activeStaff('department_head');
        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
        app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الفيزا']);
        $this->employee = $this->member('employee', 'employee@example.test');
        $this->routes = app(FinanceRoutes::class);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $this->database->table('finance_routes')->delete();
            $this->database->table('command_attempts')->delete();
        }
        parent::tearDown();
    }

    private function member(string $role, string $email, ?int $department = null): array
    {
        $handoff = app(StaffAccountCreation::class)->createForOwner($this->session, [
            'display_name_ar' => 'عضو', 'display_name_en' => 'Member', 'recovery_email' => $email,
            'department_id' => $department ?? $this->staff['department'], 'role' => $role, 'preferred_locale' => 'ar',
        ]);
        $id = (int) $this->database->table('users')->where('account_code', $handoff['account_code'])->value('id');
        $session = $this->store();
        app(StaffFirstLogin::class)->start($session, $handoff['account_code'], $handoff['temporary_password']);
        app(StaffFirstLogin::class)->changePassword($session, $handoff['temporary_password'], self::PASSWORD);
        $this->database->table('users')->where('id', $id)->update(['recovery_email_verified_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        app(StaffFirstLogin::class)->start($session, $handoff['account_code'], self::PASSWORD);
        app(StaffActivation::class)->activate($session);
        $this->assertSame('authenticated', app(StaffLogin::class)->start($session, $handoff['account_code'], self::PASSWORD, $this->device()));

        return ['id' => $id, 'session' => $session];
    }

    private function key(): string
    {
        return 'finance-key-'.str_pad((string) ++$this->keys, 8, '0', STR_PAD_LEFT);
    }

    private function observed(): array
    {
        $rows = [];
        foreach (self::OBSERVED as $table) {
            $rows[$table] = $this->database->table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
        }

        return $rows;
    }

    /** Refused with the exception (and field) and no row changed. */
    private function refused(callable $action, string $exception, ?string $field = null): void
    {
        $before = $this->observed();
        try {
            $action();
            $this->fail('The command must be refused.');
        } catch (AuthorizationException|ValidationException $error) {
            $this->assertInstanceOf($exception, $error);
            if ($field !== null) {
                $this->assertArrayHasKey($field, $error->errors());
            }
        }
        $this->assertSame(0, $this->database->transactionLevel());
        $this->assertSame($before, $this->observed());
    }

    public function test_add_normalizes_opens_now_audits_and_sends_nothing(): void
    {
        $now = $this->database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
        $result = $this->routes->add($this->staffSession, $this->key(), ['event_type' => 'request', 'email' => '  Finance@Example.TEST ']);
        $this->assertFalse($result['replayed']);
        $row = $this->database->table('finance_routes')->where('id', $result['id'])->sole();
        $this->assertSame(['request', 'finance@example.test', $now, null, $this->staff['id'], (int) $this->staff['department']],
            [$row->event_type, $row->email_address, $row->effective_from, $row->effective_until, (int) $row->created_by_user_id, (int) $row->department_id]);
        $audit = $this->database->table('audit_events')->where('event_type', 'finance_route.added')->sole();
        $this->assertSame(['finance_route', $result['id'], (int) $this->staff['department'], null], [$audit->subject_type, (int) $audit->subject_id, (int) $audit->department_id, $audit->before_json]);
        $this->assertSame(['event_type' => 'request', 'email' => 'finance@example.test', 'effective_from' => $now, 'effective_until' => null], json_decode($audit->after_json, true));
        $attempt = $this->database->table('command_attempts')->sole();
        $this->assertSame(['finance_route.add', 'department:'.$this->staff['department']], [$attempt->command_type, $attempt->scope_key]);
        $this->assertStringNotContainsString('finance@', json_encode((array) $attempt));
        $this->assertSame(0, $this->database->table('outbox_events')->count(), 'Settings never queue mail.');

        $current = $this->routes->current($this->staffSession);
        $this->assertSame(['request', 'approved_change', 'administrative_correction', 'void'], array_keys($current));
        $this->assertSame(['finance@example.test'], array_column($current['request'], 'email_address'));
        $this->assertSame([], $current['void'], 'Empty settings are allowed.');
        $this->assertSame(1, $this->routes->history($this->staffSession, 10)->total());
    }

    public function test_duplicates_validation_replay_and_conflict(): void
    {
        $key = $this->key();
        $input = ['event_type' => 'void', 'email' => 'fin@example.test'];
        $first = $this->routes->add($this->staffSession, $key, $input);
        $this->assertSame(['id' => $first['id'], 'replayed' => true], $this->routes->add($this->staffSession, $key, ['email' => 'FIN@example.test '] + $input));
        $this->refused(fn () => $this->routes->add($this->staffSession, $key, ['event_type' => 'request'] + $input), ValidationException::class, 'idempotency_key');
        $this->refused(fn () => $this->routes->add($this->staffSession, $this->key(), $input), ValidationException::class, 'email');
        $this->routes->add($this->staffSession, $this->key(), ['event_type' => 'request'] + $input);
        foreach ([
            [['event_type' => 'approval', 'email' => 'x@example.test'], 'event_type'], [['event_type' => 'void', 'email' => ''], 'email'],
            [['event_type' => 'void', 'email' => "x@example.test\r\nBcc: y@example.test"], 'email'], [['event_type' => 'void', 'email' => 'مالية@example.test'], 'email'],
            [['event_type' => 'void', 'email' => str_repeat('a', 250).'@b.co'], 'email'], [['event_type' => 'void', 'email' => 'x@example.test', 'department_id' => '9'], 'department_id'],
            [['event_type' => 'void', 'email' => 'x@example.test', 'effective_from' => '2020-01-01'], 'effective_from'],
        ] as [$bad, $field]) {
            $this->refused(fn () => $this->routes->add($this->staffSession, $this->key(), $bad), ValidationException::class, $field);
        }
        $this->refused(fn () => $this->routes->add($this->staffSession, 'short', $input), ValidationException::class, 'idempotency_key');

        // Ending keeps history; the same add key still replays its original result afterwards.
        $this->routes->end($this->staffSession, $this->key(), $first['id']);
        $this->assertSame(['id' => $first['id'], 'replayed' => true], $this->routes->add($this->staffSession, $key, $input));
        $this->assertSame(2, $this->database->table('finance_routes')->count());
    }

    public function test_end_is_scoped_zero_duration_audited_once_and_never_reopens(): void
    {
        $id = $this->routes->add($this->staffSession, $this->key(), ['event_type' => 'request', 'email' => 'fin@example.test'])['id'];
        $endKey = $this->key();
        $this->assertSame(['id' => $id, 'replayed' => false], $this->routes->end($this->staffSession, $endKey, $id));
        $row = $this->database->table('finance_routes')->where('id', $id)->sole();
        // The test clock is fixed, so the period is empty and nothing is invented to make it longer.
        $this->assertSame([$row->effective_from, $this->staff['id']], [$row->effective_until, (int) $row->ended_by_user_id]);
        $audit = $this->database->table('audit_events')->where('event_type', 'finance_route.ended')->sole();
        $this->assertNull(json_decode($audit->before_json, true)['effective_until']);
        $this->assertSame($row->effective_from, json_decode($audit->after_json, true)['effective_until']);
        $this->assertSame(['id' => $id, 'replayed' => true], $this->routes->end($this->staffSession, $endKey, $id));
        $this->refused(fn () => $this->routes->end($this->staffSession, $this->key(), $id), ValidationException::class, 'route');
        $this->assertSame([], $this->routes->current($this->staffSession)['request'], 'Ending the last address is allowed.');

        $other = app(Departments::class)->createForOwner($this->session, ['code' => 'HR', 'name_ar' => 'الموارد', 'name_en' => 'HR', 'display_order' => 2]);
        $foreign = (int) $this->database->table('finance_routes')->insertGetId(['department_id' => $other, 'event_type' => 'request', 'email_address' => 'hr@example.test',
            'effective_from' => DB::raw('UTC_TIMESTAMP(6)'), 'created_by_user_id' => $this->staff['id']]);
        foreach ([$foreign, 999999999] as $missing) {
            try {
                $this->routes->end($this->staffSession, $this->key(), $missing);
                $this->fail('Another department is not found.');
            } catch (AuthorizationException $error) {
                $this->assertSame(404, $error->getCode());
            }
        }
        $this->assertNull($this->database->table('finance_routes')->where('id', $foreign)->value('effective_until'));
    }

    public function test_only_the_current_active_visa_head_reads_or_writes_and_the_owner_only_reads(): void
    {
        $this->routes->add($this->staffSession, $this->key(), ['event_type' => 'request', 'email' => 'fin@example.test']);
        // Authorization precedes validation: an employee gets the refusal even for invalid input, and reads nothing.
        $this->refused(fn () => $this->routes->add($this->employee['session'], $this->key(), ['event_type' => 'bad']), AuthorizationException::class);
        foreach (['current', 'history'] as $read) {
            try {
                $this->routes->{$read}($this->employee['session'], ...($read === 'history' ? [25] : []));
                $this->fail('Employees never read recipient addresses.');
            } catch (AuthorizationException) {
            }
        }
        $owner = $this->routes->forOwner($this->session, 25);
        $this->assertSame(['fin@example.test'], array_column($owner->items(), 'email_address'));
        try {
            $this->routes->forOwner($this->staffSession, 25);
            $this->fail('A staff session is not an Owner session.');
        } catch (ValidationException) {
        }
        // A stopped department stops its head too.
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['status' => 'inactive']);
        $fresh = $this->store();
        $this->assertSame('authenticated', app(StaffLogin::class)->start($fresh, $this->staff['account_code'], self::PASSWORD, $this->device()));
        $this->refused(fn () => $this->routes->add($fresh, $this->key(), ['event_type' => 'void', 'email' => 'x@example.test']), AuthorizationException::class);
    }

    public function test_hr_neither_reads_nor_writes_and_the_owner_cannot_write(): void
    {
        $this->routes->add($this->staffSession, $this->key(), ['event_type' => 'request', 'email' => 'fin@example.test']);
        // A real HR account in a real HR department, created and signed in through the current services.
        $hrDepartment = app(Departments::class)->createForOwner($this->session, ['code' => 'HR', 'name_ar' => 'الموارد', 'name_en' => 'HR', 'display_order' => 2]);
        $hr = $this->member('hr', 'hr@example.test', $hrDepartment);
        app(Departments::class)->activateForOwner($this->session, $hrDepartment, ['reason' => 'تفعيل الموارد البشرية للاختبار']);
        $this->assertSame('hr', $this->database->table('roles')->where('id', $this->database->table('users')->where('id', $hr['id'])->value('current_role_id'))->value('key'));
        foreach (['current', 'history'] as $read) {
            try {
                $this->routes->{$read}($hr['session'], ...($read === 'history' ? [25] : []));
                $this->fail('HR never reads finance recipient addresses.');
            } catch (AuthorizationException) {
            }
        }
        $this->refused(fn () => $this->routes->add($hr['session'], $this->key(), ['event_type' => 'void', 'email' => 'hr@example.test']), AuthorizationException::class);
        $id = (int) $this->database->table('finance_routes')->value('id');
        $this->refused(fn () => $this->routes->end($hr['session'], $this->key(), $id), AuthorizationException::class);

        // Each operation gets a valid Owner session: the first refusal must not turn the second into an expired-session test.
        $ownerEnd = $this->store();
        $this->assertSame('authenticated', $this->login($ownerEnd, 1790800030));
        $this->refused(fn () => $this->routes->add($this->session, $this->key(), ['event_type' => 'void', 'email' => 'owner@example.test']), ValidationException::class);
        $this->refused(fn () => $this->routes->end($ownerEnd, $this->key(), $id), ValidationException::class);
        $this->assertNull($this->database->table('finance_routes')->where('id', $id)->value('effective_until'));
    }

    public function test_a_failed_audit_rolls_back_the_period_and_the_ledger(): void
    {
        $armed = true;
        $this->database->beforeExecuting(function (string $query) use (&$armed): void {
            if ($armed && str_starts_with($query, 'insert into `audit_events`')) {
                $armed = false;
                throw new QueryException('mariadb', $query, [], new RuntimeException('Injected audit failure.'));
            }
        });
        $before = $this->observed();
        try {
            $this->routes->add($this->staffSession, $this->key(), ['event_type' => 'request', 'email' => 'fin@example.test']);
            $this->fail('The injected failure must surface.');
        } catch (QueryException) {
        }
        $this->assertSame($before, $this->observed());
        $this->assertSame(0, $this->database->transactionLevel());
    }

    public function test_concurrent_heads_adding_the_same_address_leave_exactly_one_open_period(): void
    {
        $headB = $this->member('department_head', 'second-head@example.test');
        $this->database->beginTransaction();
        try {
            // Hold the department row so both workers queue behind the same serialization point.
            $this->database->table('departments')->where('id', $this->staff['department'])->lockForUpdate()->first();
            $workers = [];
            foreach ([$this->staffSession, $headB['session']] as $session) {
                $workers[] = $process = $this->worker($session, ['event_type' => 'request', 'email' => 'same@example.test']);
                $this->waitUntilReady($process);
            }
            usleep(500000);
            foreach ($workers as $process) {
                $this->assertTrue($process->isRunning(), 'Both adds wait for the department lock: '.$process->getErrorOutput().$process->getOutput());
            }
        } finally {
            $this->database->rollBack();
        }
        $results = [];
        foreach ($workers as $process) {
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
            $results[] = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        }
        $this->assertCount(1, array_filter($results, fn (array $result): bool => isset($result['id'])));
        $this->assertCount(1, array_filter($results, fn (array $result): bool => isset($result['errors']['email'])));
        $this->assertSame(1, $this->database->table('finance_routes')->count());
        $this->assertSame(1, $this->database->table('audit_events')->where('event_type', 'finance_route.added')->count());
    }

    /** A real PHP worker using the given saved staff session on its own connection. */
    private function worker(Store $session, array $input): Process
    {
        $session->save();
        $script = <<<'PHP'
            require getcwd().'/vendor/autoload.php';
            $app = require getcwd().'/bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            [, $sessionId, $directory, $timestamp, $key, $input] = $argv;
            config()->set('database.connections.mariadb', array_merge(config('database.connections.mariadb'), [
                'url' => null, 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'crm_ci_test',
                'username' => getenv('CRM_MARIADB_USERNAME'), 'password' => getenv('CRM_MARIADB_PASSWORD'),
                'unix_socket' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
            ]));
            config()->set('session.driver', 'file');
            Illuminate\Support\Facades\DB::connection('mariadb')->statement('SET timestamp = '.(int) $timestamp);
            $session = new Illuminate\Session\Store('owner', new Illuminate\Session\FileSessionHandler(new Illuminate\Filesystem\Filesystem, $directory, 120));
            $session->setId($sessionId);
            $session->start();
            fwrite(STDERR, "READY\n");
            try {
                echo json_encode(app(App\Finance\FinanceRoutes::class)->add($session, $key, json_decode($input, true)));
            } catch (Illuminate\Validation\ValidationException $error) {
                echo json_encode(['errors' => $error->errors()]);
            }
            PHP;
        $timestamp = (string) $this->database->selectOne('SELECT UNIX_TIMESTAMP() AS now')->now;
        $process = new Process([PHP_BINARY, '-r', $script, $session->getId(), $this->sessionDirectory, $timestamp, $this->key(),
            json_encode($input, JSON_THROW_ON_ERROR)], base_path(), ['APP_KEY' => config('app.key')], null, 60);
        $process->start();

        return $process;
    }

    private function waitUntilReady(Process $process): void
    {
        $deadline = microtime(true) + 20;
        while (! str_contains($process->getErrorOutput(), 'READY')) {
            if (! $process->isRunning() || microtime(true) >= $deadline) {
                $this->fail('Finance worker did not become ready: '.$process->getErrorOutput().$process->getOutput());
            }
            usleep(10000);
        }
    }
}
