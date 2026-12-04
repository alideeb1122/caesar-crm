<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\StaffSetupTestCase;

/**
 * Migrations 83 and 84: rows are written directly to prove the identity choice, the lifecycle, the private submitter link,
 * HR-WORKSPACE's category, reviewer, outcome, thread and attachment below the service; an empty schema round-trips exactly
 * through both, and any history refuses rollback before any DDL.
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
            if (! Schema::connection('mariadb')->hasTable('employee_complaint_messages')) {
                $this->extension()->up();
            }
            $this->database->table('employee_complaint_messages')->delete();
            $this->database->table('employee_complaint_attachments')->delete();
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
            'unknown category' => [['category' => 'salary_secret'], 'chk_employee_complaints_category'],
            'reviewer without its time' => [['assignee_user_id' => 'self'], 'chk_employee_complaints_assignee'],
            'outcome while open' => [['outcome' => 'نتيجة'], 'chk_employee_complaints_outcome'],
            'clarification before review' => [['status' => 'clarification'], 'chk_employee_complaints_status'],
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

    public function test_the_hr_workspace_fields_thread_and_attachment_hold(): void
    {
        // An older answered complaint can be taken back into review and asked a question (84 relaxed 'acknowledged').
        $id = $this->complaint(['status' => 'responded', 'acknowledged_at' => self::LATER, 'acknowledged_by_user_id' => $this->staff['id'], 'hr_reply' => 'رد',
            'responded_at' => self::LATER, 'responded_by_user_id' => $this->staff['id']]);
        $this->database->table('employee_complaints')->where('id', $id)->update(['status' => 'clarification', 'category' => 'workload',
            'assignee_user_id' => $this->staff['id'], 'assigned_at' => self::LATER]);
        $this->database->table('employee_complaints')->where('id', $id)->update(['status' => 'acknowledged']);
        $this->database->table('employee_complaints')->where('id', $id)->update(['status' => 'closed', 'closed_at' => self::LATER,
            'closed_by_user_id' => $this->staff['id'], 'outcome' => 'نتيجة يراها الموظف']);

        $message = ['complaint_id' => $id, 'kind' => 'clarification', 'body' => 'سؤال', 'author_user_id' => $this->staff['id'], 'created_at' => self::LATER];
        $this->database->table('employee_complaint_messages')->insert($message);
        $this->database->table('employee_complaint_messages')->insert(['kind' => 'employee_reply', 'author_user_id' => null] + $message);
        $this->database->table('employee_complaint_messages')->insert(['kind' => 'internal_note'] + $message);
        // An employee reply never names an account; an HR entry always names its author.
        $this->rejected(4025, fn () => $this->database->table('employee_complaint_messages')->insert(['kind' => 'employee_reply'] + $message));
        $this->rejected(4025, fn () => $this->database->table('employee_complaint_messages')->insert(['author_user_id' => null] + $message));
        $this->rejected(4025, fn () => $this->database->table('employee_complaint_messages')->insert(['kind' => 'forward'] + $message));
        $this->rejected(4025, fn () => $this->database->table('employee_complaint_messages')->insert(['body' => ' '] + $message));

        $file = ['complaint_id' => $id, 'storage_key' => str_repeat('a', 64), 'mime_type' => 'application/pdf', 'size_bytes' => 10, 'sha256' => str_repeat('b', 64)];
        $this->database->table('employee_complaint_attachments')->insert($file);
        $this->rejected(1062, fn () => $this->database->table('employee_complaint_attachments')->insert(['storage_key' => str_repeat('c', 64)] + $file));
        $other = $this->complaint([]);
        foreach ([['mime_type' => 'application/zip'], ['size_bytes' => 0], ['size_bytes' => 10485761], ['storage_key' => '../x'], ['sha256' => 'nope']] as $bad) {
            $this->rejected(4025, fn () => $this->database->table('employee_complaint_attachments')->insert($bad + ['complaint_id' => $other, 'storage_key' => str_repeat('d', 64)] + $file));
        }
        // The attachment row has no uploader, name or time column.
        $this->assertSame(['complaint_id', 'id', 'mime_type', 'sha256', 'size_bytes', 'storage_key'],
            collect(Schema::connection('mariadb')->getColumnListing('employee_complaint_attachments'))->sort()->values()->all());
    }

    public function test_an_empty_schema_round_trips_and_history_refuses_rollback_before_any_ddl(): void
    {
        $this->extension()->down();
        $this->assertFalse(Schema::connection('mariadb')->hasTable('employee_complaint_messages'));
        $this->assertFalse(Schema::connection('mariadb')->hasColumn('employee_complaints', 'category'));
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

        // 84 goes back while only older-shape complaints exist, and returns over them; a categorised one keeps it.
        $this->extension()->up();
        $this->extension()->down();
        $this->extension()->up();
        $this->complaint(['category' => 'other']);
        try {
            $this->extension()->down();
            $this->fail('Rollback must preserve the HR workspace fields.');
        } catch (RuntimeException $error) {
            $this->assertSame('Refusing rollback of employee complaints that use the HR workspace fields.', $error->getMessage());
        }
        $this->assertTrue(Schema::connection('mariadb')->hasColumn('employee_complaints', 'category'));
        $this->assertSame(2, $this->database->table('employee_complaints')->count());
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

    private function extension(): object
    {
        return require database_path('migrations/2026_12_04_000084_extend_employee_complaints.php');
    }
}
