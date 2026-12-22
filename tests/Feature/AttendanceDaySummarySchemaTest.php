<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\StaffSetupTestCase;

/**
 * Migration 85 only: rows are written directly to prove the frozen payload, the per-requester form key and the delivery
 * states below the service; an empty schema round-trips exactly and any summary refuses rollback before any DDL.
 */
class AttendanceDaySummarySchemaTest extends StaffSetupTestCase
{
    private const NOW = '2026-11-01 07:00:00.000000';

    private const LATER = '2026-11-01 07:00:05.000000';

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
            if (! Schema::connection('mariadb')->hasTable('attendance_day_summaries')) {
                $this->migration()->up();
            }
            if (! Schema::connection('mariadb')->hasTable('report_recipients')) {
                $this->recipients()->up();
            }
            $this->database->table('attendance_day_summaries')->delete();
        }
        parent::tearDown();
    }

    public static function invalidSummaries(): array
    {
        return [
            'short form key' => [['idempotency_key' => 'short'], 'chk_attendance_day_summaries_key'],
            'payload not JSON' => [['payload_json' => '{nope'], 'chk_attendance_day_summaries_payload'],
            'unknown state' => [['delivery_state' => 'queued'], 'chk_attendance_day_summaries_state'],
            'sending without its attempt' => [['delivery_state' => 'sending'], 'chk_attendance_day_summaries_state'],
            'delivered without a recipient' => [['delivery_state' => 'delivered', 'attempted_at' => self::LATER, 'completed_at' => self::LATER], 'chk_attendance_day_summaries_state'],
            'failed without its reason' => [['delivery_state' => 'failed', 'attempted_at' => self::LATER, 'completed_at' => self::LATER], 'chk_attendance_day_summaries_state'],
            'pending with an error' => [['delivery_error' => 'smtp_rejected'], 'chk_attendance_day_summaries_state'],
            'captured after creation' => [['captured_at' => '2026-11-02 00:00:00'], 'chk_attendance_day_summaries_time'],
        ];
    }

    #[DataProvider('invalidSummaries')]
    public function test_database_refuses_a_summary_outside_the_contract(array $changes, string $constraint): void
    {
        try {
            $this->summary($changes);
            $this->fail('A day summary invariant must also hold below the service boundary.');
        } catch (QueryException $error) {
            $this->assertSame(4025, (int) $error->errorInfo[1]);
            $this->assertStringContainsString($constraint, $error->getMessage());
        }
    }

    public function test_each_delivery_state_and_the_form_key_hold(): void
    {
        $id = $this->summary([]);
        $this->database->table('attendance_day_summaries')->where('id', $id)->update(['delivery_state' => 'sending', 'attempted_at' => self::LATER]);
        $this->database->table('attendance_day_summaries')->where('id', $id)->update(['delivery_state' => 'delivered', 'completed_at' => self::LATER,
            'recipient_user_id' => $this->staff['id']]);
        $this->summary(['idempotency_key' => str_repeat('b', 32), 'delivery_state' => 'unknown', 'attempted_at' => self::LATER, 'completed_at' => self::LATER,
            'delivery_error' => 'smtp_outcome_unknown']);
        try {
            $this->summary([]);
            $this->fail('One form key makes one summary per requester.');
        } catch (QueryException $error) {
            $this->assertSame(1062, (int) $error->errorInfo[1]);
        }
        try {
            $this->database->table('users')->where('id', $this->staff['id'])->delete();
            $this->fail('A requester with summaries is never deleted.');
        } catch (QueryException $error) {
            $this->assertSame(1451, (int) $error->errorInfo[1]);
        }
    }

    public function test_an_empty_schema_round_trips_and_history_refuses_rollback_before_any_ddl(): void
    {
        // Migration 94 references the summaries, so it steps aside as in a real rollback.
        $this->recipients()->down();
        $this->migration()->down();
        $this->assertFalse(Schema::connection('mariadb')->hasTable('attendance_day_summaries'));
        $this->migration()->up();
        $this->recipients()->up();
        $this->summary([]);
        try {
            $this->migration()->down();
            $this->fail('Rollback must preserve summary history.');
        } catch (RuntimeException $error) {
            $this->assertSame('Refusing rollback of attendance day summaries with summary history.', $error->getMessage());
        }
        $this->assertSame(1, $this->database->table('attendance_day_summaries')->count());
    }

    private function summary(array $changes): int
    {
        $payload = json_encode(['work_date' => '2026-11-01', 'on_duty' => [], 'today' => []]);

        return (int) $this->database->table('attendance_day_summaries')->insertGetId($changes + [
            'requested_by_user_id' => $this->staff['id'], 'idempotency_key' => str_repeat('a', 32), 'work_date' => '2026-11-01', 'captured_at' => self::NOW,
            'on_duty_count' => 0, 'people_count' => 0, 'payload_json' => $payload, 'payload_sha256' => hash('sha256', $payload),
            'delivery_state' => 'pending', 'created_at' => self::NOW,
        ]);
    }

    private function recipients(): object
    {
        return require database_path('migrations/2026_12_22_000094_create_report_recipients.php');
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_12_04_000085_create_attendance_day_summaries.php');
    }
}
