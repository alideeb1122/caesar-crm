<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\StaffSetupTestCase;

/**
 * Migration 82 only: rows are written directly to prove below the service that a request moves only along D-069's paths with
 * every decision's actor, time and required reason, and that any leave history refuses rollback before any DDL while an
 * empty schema round-trips exactly. No shared table is touched by this migration.
 */
class EmployeeLeaveSchemaTest extends StaffSetupTestCase
{
    private const NOW = '2026-12-01 05:00:00.000000';

    private const LATER = '2026-12-01 06:00:00.000000';

    protected function setUp(): void
    {
        parent::setUp();
        $this->activeStaff('department_head');
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            if (! Schema::connection('mariadb')->hasTable('employee_leave_requests')) {
                $this->migration()->up();
            }
            $this->database->table('employee_leave_requests')->delete();
            $this->database->table('command_attempts')->where('command_type', 'leave.schema')->delete();
        }
        parent::tearDown();
    }

    public static function invalidRequests(): array
    {
        $head = ['head_user_id' => 'self', 'head_decided_at' => self::LATER];
        $hr = ['hr_user_id' => 'self', 'hr_decided_at' => self::LATER];
        $owner = ['owner_user_id' => 'self', 'owner_decided_at' => self::LATER];

        return [
            'end before start' => [['end_work_date' => '2026-12-02'], 'chk_employee_leave_requests_dates'],
            'blank reason' => [['reason' => '  '], 'chk_employee_leave_requests_reason'],
            'unknown status' => [['status' => 'cancelled'], 'chk_employee_leave_requests_status'],
            'approved without a decision' => [['status' => 'approved'], 'chk_employee_leave_requests_status'],
            'forwarded without the head' => [['status' => 'pending_hr'], 'chk_employee_leave_requests_status'],
            'head decision without outcome' => [$head + ['status' => 'pending_hr'], 'chk_employee_leave_requests_head'],
            'head rejection without reason' => [$head + ['head_decision' => 'rejected', 'status' => 'rejected'], 'chk_employee_leave_requests_head'],
            'pending head with a head decision' => [$head + ['head_decision' => 'approved'], 'chk_employee_leave_requests_status'],
            'hr before the head' => [$hr + ['hr_decision' => 'approved', 'status' => 'approved'], 'chk_employee_leave_requests_hr'],
            'hr after a head rejection' => [$head + $hr + ['head_decision' => 'rejected', 'head_reason' => 'سبب', 'hr_decision' => 'approved', 'status' => 'approved'], 'chk_employee_leave_requests_hr'],
            'hr rejection without reason' => [$head + $hr + ['head_decision' => 'approved', 'hr_decision' => 'rejected', 'status' => 'rejected'], 'chk_employee_leave_requests_hr'],
            'head approval kept as final' => [$head + ['head_decision' => 'approved', 'status' => 'approved'], 'chk_employee_leave_requests_status'],
            'owner without reason' => [$owner + ['owner_decision' => 'approved', 'status' => 'approved'], 'chk_employee_leave_requests_owner'],
            'owner without outcome' => [$owner + ['owner_reason' => 'سبب', 'status' => 'approved'], 'chk_employee_leave_requests_owner'],
            'owner after hr' => [$head + $hr + $owner + ['head_decision' => 'approved', 'hr_decision' => 'approved', 'owner_decision' => 'rejected', 'owner_reason' => 'سبب', 'status' => 'rejected'], 'chk_employee_leave_requests_owner'],
            'owner after a head rejection' => [$head + $owner + ['head_decision' => 'rejected', 'head_reason' => 'سبب', 'owner_decision' => 'approved', 'owner_reason' => 'سبب', 'status' => 'approved'], 'chk_employee_leave_requests_owner'],
            'decision before submission' => [['head_user_id' => 'self', 'head_decided_at' => '2026-11-30 00:00:00', 'head_decision' => 'approved', 'status' => 'pending_hr'], 'chk_employee_leave_requests_head'],
        ];
    }

    #[DataProvider('invalidRequests')]
    public function test_database_refuses_a_request_outside_the_approved_paths(array $changes, string $constraint): void
    {
        $changes = array_map(fn ($value) => $value === 'self' ? $this->staff['id'] : $value, $changes);
        try {
            $this->request($changes);
            $this->fail('A leave invariant must also hold below the service boundary.');
        } catch (QueryException $error) {
            $this->assertSame(4025, (int) $error->errorInfo[1]);
            $this->assertStringContainsString($constraint, $error->getMessage());
        }
    }

    public function test_each_approved_path_is_accepted_and_keeps_its_references(): void
    {
        $self = $this->staff['id'];
        $paths = [
            [],
            ['head_user_id' => $self, 'head_decision' => 'approved', 'head_decided_at' => self::LATER, 'status' => 'pending_hr'],
            ['head_user_id' => $self, 'head_decision' => 'rejected', 'head_reason' => 'ضغط عمل', 'head_decided_at' => self::LATER, 'status' => 'rejected'],
            ['head_user_id' => $self, 'head_decision' => 'approved', 'head_decided_at' => self::LATER, 'hr_user_id' => $self, 'hr_decision' => 'approved',
                'hr_decided_at' => self::LATER, 'status' => 'approved'],
            ['head_user_id' => $self, 'head_decision' => 'approved', 'head_decided_at' => self::LATER, 'hr_user_id' => $self, 'hr_decision' => 'rejected',
                'hr_reason' => 'تغطية', 'hr_decided_at' => self::LATER, 'status' => 'rejected'],
            ['owner_user_id' => $self, 'owner_decision' => 'approved', 'owner_reason' => 'استثناء', 'owner_decided_at' => self::LATER, 'status' => 'approved'],
            ['head_user_id' => $self, 'head_decision' => 'approved', 'head_decided_at' => self::LATER, 'owner_user_id' => $self, 'owner_decision' => 'rejected',
                'owner_reason' => 'استثناء', 'owner_decided_at' => self::LATER, 'status' => 'rejected'],
        ];
        foreach ($paths as $changes) {
            $this->request($changes);
        }
        $this->assertSame(count($paths), $this->database->table('employee_leave_requests')->count());
        $this->rejected(1062, fn () => $this->database->table('employee_leave_requests')->insert(['creation_command_id' => $this->database->table('employee_leave_requests')->value('creation_command_id')] + $this->row()));
        $this->rejected(1451, fn () => $this->database->table('command_attempts')->where('command_type', 'leave.schema')->delete());
        $references = (int) $this->database->selectOne("SELECT COUNT(*) AS n FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'employee_leave_requests' AND DELETE_RULE = 'RESTRICT' AND UPDATE_RULE = 'RESTRICT'")->n;
        $this->assertSame(6, $references);
    }

    public function test_an_empty_schema_round_trips_and_history_refuses_rollback_before_any_ddl(): void
    {
        $this->migration()->down();
        $this->assertFalse(Schema::connection('mariadb')->hasTable('employee_leave_requests'));
        $this->migration()->up();
        $this->assertTrue(Schema::connection('mariadb')->hasTable('employee_leave_requests'));

        $this->request([]);
        try {
            $this->migration()->down();
            $this->fail('Rollback must preserve leave history.');
        } catch (RuntimeException $error) {
            $this->assertSame('Refusing rollback of employee leave requests with leave history.', $error->getMessage());
        }
        $this->assertSame(1, $this->database->table('employee_leave_requests')->count());
    }

    /** One valid pending request of the head's own account, with $changes applied. */
    private function request(array $changes): int
    {
        return (int) $this->database->table('employee_leave_requests')->insertGetId($changes + $this->row());
    }

    private function row(): array
    {
        $command = (int) $this->database->table('command_attempts')->insertGetId(['actor_user_id' => $this->staff['id'], 'command_type' => 'leave.schema',
            'scope_key' => 'new', 'idempotency_key' => bin2hex(random_bytes(16)), 'payload_hash' => str_repeat('a', 64), 'state' => 'processing', 'created_at' => self::NOW]);

        return ['user_id' => $this->staff['id'], 'department_id' => $this->staff['department'], 'start_work_date' => '2026-12-03', 'end_work_date' => '2026-12-05',
            'reason' => 'سفر', 'status' => 'pending_head', 'creation_command_id' => $command, 'submitted_at' => self::NOW, 'created_at' => self::NOW, 'updated_at' => self::NOW];
    }

    private function rejected(int $code, callable $write): void
    {
        try {
            $write();
            $this->fail('The leave invariant must also hold below the service.');
        } catch (QueryException $error) {
            $this->assertSame($code, (int) $error->errorInfo[1]);
        }
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_11_28_000082_create_employee_leave_requests.php');
    }
}
