<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\StaffSetupTestCase;

/**
 * Migration 83 only: rows are written directly to prove the identity choice, the lifecycle and the private submitter link
 * below the service; an empty schema round-trips exactly and any complaint history refuses rollback before any DDL.
 */
class ComplaintsSchemaTest extends StaffSetupTestCase
{
    private const NOW = '2026-11-28 10:00:00.000000';

    private const LATER = '2026-11-28 11:00:00.000000';

    protected function setUp(): void
    {
        parent::setUp();
        $this->activeStaff('hr');
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            if (! Schema::connection('mariadb')->hasTable('employee_complaints')) {
                $this->migration()->up();
            }
            $this->database->table('employee_complaint_submitters')->delete();
            $this->database->table('employee_complaints')->delete();
        }
        parent::tearDown();
    }

    public static function invalidComplaints(): array
    {
        return [
            'anonymous with an account' => [['identified_user_id' => 'self'], 'chk_employee_complaints_identity'],
            'identified without an account' => [['identity_mode' => 'identified'], 'chk_employee_complaints_identity'],
            'unknown identity' => [['identity_mode' => 'public'], 'chk_employee_complaints_identity'],
            'sequential reference' => [['reference' => 'CMP-0000000001'], 'chk_employee_complaints_reference'],
            'blank subject' => [['subject' => '  '], 'chk_employee_complaints_text'],
            'reply without its step' => [['hr_reply' => 'رد'], 'chk_employee_complaints_steps'],
            'acknowledged without its step' => [['status' => 'acknowledged'], 'chk_employee_complaints_status'],
            'submitted but closed' => [['closed_at' => self::LATER, 'closed_by_user_id' => 'self'], 'chk_employee_complaints_status'],
            'closed before submission' => [['status' => 'closed', 'closed_at' => '2026-11-27 00:00:00', 'closed_by_user_id' => 'self'], 'chk_employee_complaints_time'],
            'deleted state' => [['status' => 'deleted'], 'chk_employee_complaints_status'],
        ];
    }

    #[DataProvider('invalidComplaints')]
    public function test_database_refuses_a_complaint_outside_the_contract(array $changes, string $constraint): void
    {
        $changes = array_map(fn ($value) => $value === 'self' ? $this->staff['id'] : $value, $changes);
        try {
            $this->complaint($changes);
            $this->fail('A complaint invariant must also hold below the service boundary.');
        } catch (QueryException $error) {
            $this->assertSame(4025, (int) $error->errorInfo[1]);
            $this->assertStringContainsString($constraint, $error->getMessage());
        }
    }

    public function test_each_lifecycle_state_and_the_private_submitter_link_hold(): void
    {
        $id = $this->complaint([]);
        $this->database->table('employee_complaints')->where('id', $id)->update(['status' => 'acknowledged', 'acknowledged_at' => self::LATER,
            'acknowledged_by_user_id' => $this->staff['id'], 'updated_at' => self::LATER]);
        $this->database->table('employee_complaints')->where('id', $id)->update(['status' => 'responded', 'hr_reply' => 'رد', 'responded_at' => self::LATER,
            'responded_by_user_id' => $this->staff['id']]);
        $this->database->table('employee_complaints')->where('id', $id)->update(['status' => 'closed', 'closed_at' => self::LATER, 'closed_by_user_id' => $this->staff['id']]);
        $identified = $this->complaint(['identity_mode' => 'identified', 'identified_user_id' => $this->staff['id']]);
        $this->rejected(1062, fn () => $this->complaint(['reference' => $this->database->table('employee_complaints')->where('id', $id)->value('reference')]));

        $link = ['complaint_id' => $id, 'submitter_user_id' => $this->staff['id'], 'idempotency_key' => str_repeat('a', 32)];
        $this->database->table('employee_complaint_submitters')->insert($link);
        $this->rejected(1062, fn () => $this->database->table('employee_complaint_submitters')->insert($link));
        $this->rejected(1062, fn () => $this->database->table('employee_complaint_submitters')->insert(['complaint_id' => $identified] + $link));
        $this->rejected(4025, fn () => $this->database->table('employee_complaint_submitters')->insert(['complaint_id' => $identified, 'idempotency_key' => 'short'] + $link));
        $this->rejected(1451, fn () => $this->database->table('employee_complaints')->where('id', $id)->delete());
        $this->rejected(1451, fn () => $this->database->table('users')->where('id', $this->staff['id'])->delete());
        // No time column on the private link: it adds no submission timestamp of its own.
        $this->assertSame(['complaint_id', 'idempotency_key', 'submitter_user_id'], collect(Schema::connection('mariadb')->getColumnListing('employee_complaint_submitters'))->sort()->values()->all());
    }

    public function test_an_empty_schema_round_trips_and_history_refuses_rollback_before_any_ddl(): void
    {
        $this->migration()->down();
        $this->assertFalse(Schema::connection('mariadb')->hasTable('employee_complaints'));
        $this->assertFalse(Schema::connection('mariadb')->hasTable('employee_complaint_submitters'));
        $this->migration()->up();
        $this->assertTrue(Schema::connection('mariadb')->hasTable('employee_complaint_submitters'));

        $this->complaint([]);
        try {
            $this->migration()->down();
            $this->fail('Rollback must preserve complaint history.');
        } catch (RuntimeException $error) {
            $this->assertSame('Refusing rollback of employee complaints with complaint history.', $error->getMessage());
        }
        $this->assertTrue(Schema::connection('mariadb')->hasTable('employee_complaint_submitters'));
        $this->assertSame(1, $this->database->table('employee_complaints')->count());
    }

    /** One valid anonymous, submitted complaint, with $changes applied. */
    private function complaint(array $changes): int
    {
        return (int) $this->database->table('employee_complaints')->insertGetId($changes + [
            'reference' => 'CMP-'.substr(str_shuffle(str_repeat('ABCDEFGHJKLMNPQRSTUVWXYZ23456789', 2)), 0, 10), 'identity_mode' => 'anonymous',
            'identified_user_id' => null, 'subject' => 'شكوى', 'body' => 'نص', 'status' => 'submitted', 'submitted_at' => self::NOW, 'updated_at' => self::NOW,
        ]);
    }

    private function rejected(int $code, callable $write): void
    {
        try {
            $write();
            $this->fail('The complaint invariant must also hold below the service.');
        } catch (QueryException $error) {
            $this->assertSame($code, (int) $error->errorInfo[1]);
        }
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_11_28_000083_create_employee_complaints_tables.php');
    }
}
