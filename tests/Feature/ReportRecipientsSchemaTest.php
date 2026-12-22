<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Support\StaffSetupTestCase;

/**
 * Migration 94 only: rows are written directly to prove the listed address, the single source of a copy and its delivery states
 * below the service; an empty schema round-trips exactly and any recipient refuses rollback before any DDL.
 */
class ReportRecipientsSchemaTest extends StaffSetupTestCase
{
    private const NOW = '2026-12-22 10:00:00.000000';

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
            if (! Schema::connection('mariadb')->hasTable('report_recipients')) {
                $this->migration()->up();
            }
            foreach (['report_copies', 'report_recipients', 'attendance_day_summaries'] as $table) {
                $this->database->table($table)->delete();
            }
        }
        parent::tearDown();
    }

    public function test_an_address_is_listed_once_and_a_removed_one_may_return_as_a_new_row(): void
    {
        $id = $this->recipient([]);
        $this->rejected(1062, fn () => $this->recipient(['status' => 'disabled']));
        $this->database->table('report_recipients')->where('id', $id)->update(['status' => 'removed']);
        $this->recipient([]);
        $this->rejected(4025, fn () => $this->recipient(['email_address' => 'Upper@copies.test']));
        $this->rejected(4025, fn () => $this->recipient(['email_address' => 'not an address']));
        $this->rejected(4025, fn () => $this->recipient(['email_address' => 'other@copies.test', 'status' => 'paused']));
    }

    public function test_a_copy_has_one_source_one_recipient_and_a_possible_state(): void
    {
        $recipient = $this->recipient([]);
        $payload = json_encode(['work_date' => '2026-12-22']);
        $summary = $this->database->table('attendance_day_summaries')->insertGetId(['requested_by_user_id' => $this->staff['id'], 'idempotency_key' => str_repeat('a', 32),
            'work_date' => '2026-12-22', 'captured_at' => self::NOW, 'on_duty_count' => 0, 'people_count' => 0, 'payload_json' => $payload,
            'payload_sha256' => hash('sha256', $payload), 'delivery_state' => 'pending', 'created_at' => self::NOW]);
        $copy = ['recipient_id' => $recipient, 'day_summary_id' => $summary, 'delivery_state' => 'pending', 'delivery_attempts' => 0, 'created_at' => self::NOW];
        $insert = fn (array $changes): bool => $this->database->table('report_copies')->insert($changes + $copy);
        $this->rejected(4025, fn () => $insert(['day_summary_id' => null]));
        $this->rejected(4025, fn () => $insert(['delivery_state' => 'delivered']));
        $this->rejected(4025, fn () => $insert(['delivery_state' => 'failed', 'delivery_attempts' => 1, 'attempted_at' => self::NOW, 'completed_at' => self::NOW]));
        $insert([]);
        $this->rejected(1062, fn () => $insert([]));
        $this->rejected(1451, fn () => $this->database->table('report_recipients')->where('id', $recipient)->delete());
        $this->rejected(1451, fn () => $this->database->table('attendance_day_summaries')->where('id', $summary)->delete());
    }

    public function test_an_empty_schema_round_trips_and_history_refuses_rollback_before_any_ddl(): void
    {
        $this->migration()->down();
        $this->assertFalse(Schema::connection('mariadb')->hasTable('report_recipients'));
        $this->assertFalse(Schema::connection('mariadb')->hasTable('report_copies'));
        $this->migration()->up();
        $this->recipient([]);
        try {
            $this->migration()->down();
            $this->fail('Rollback must preserve the recipients.');
        } catch (RuntimeException $error) {
            $this->assertSame('Refusing rollback of report recipients with recipient or delivery history.', $error->getMessage());
        }
        $this->assertTrue(Schema::connection('mariadb')->hasTable('report_copies'));
    }

    private function recipient(array $changes): int
    {
        return (int) $this->database->table('report_recipients')->insertGetId($changes + ['email_address' => 'copy@copies.test', 'status' => 'active',
            'created_by_user_id' => $this->staff['id'], 'updated_by_user_id' => $this->staff['id'], 'created_at' => self::NOW, 'updated_at' => self::NOW]);
    }

    private function rejected(int $code, callable $write): void
    {
        try {
            $write();
            $this->fail('The recipient invariant must also hold below the service.');
        } catch (QueryException $error) {
            $this->assertSame($code, (int) $error->errorInfo[1]);
        }
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_12_22_000094_create_report_recipients.php');
    }
}
