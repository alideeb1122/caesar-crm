<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\StaffSetupTestCase;

/**
 * Migration 93 only: rows are written directly to prove the report states, the single ticket link and the notice reference
 * below the service; an empty schema round-trips exactly and any report history refuses rollback before any DDL.
 */
class ArgoReportsSchemaTest extends StaffSetupTestCase
{
    private const NOW = '2026-12-21 10:00:00.000000';

    private int $keys = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->activeStaff('employee');
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            if (! Schema::connection('mariadb')->hasTable('argo_reports')) {
                $this->migration()->up();
            }
            $this->database->table('notification_events')->whereNotNull('argo_report_id')->delete();
            foreach (['argo_report_messages', 'argo_report_attachments', 'argo_reports'] as $table) {
                $this->database->table($table)->delete();
            }
        }
        parent::tearDown();
    }

    public static function invalidReports(): array
    {
        return [
            'unknown state' => [['status' => 'deleted'], 'chk_argo_reports_status'],
            'resolved without a time' => [['status' => 'resolved'], 'chk_argo_reports_status'],
            'escalated without a ticket' => [['status' => 'escalated'], 'chk_argo_reports_status'],
            'blank title' => [['title' => '  '], 'chk_argo_reports_text'],
            'short form key' => [['idempotency_key' => 'short'], 'chk_argo_reports_key'],
            'resolved before submission' => [['status' => 'resolved', 'resolved_at' => '2026-12-20 10:00:00'], 'chk_argo_reports_time'],
        ];
    }

    #[DataProvider('invalidReports')]
    public function test_database_refuses_an_impossible_report(array $changes, string $constraint): void
    {
        try {
            $this->report($changes);
            $this->fail('A report invariant must also hold below the service boundary.');
        } catch (QueryException $error) {
            $this->assertSame(4025, (int) $error->errorInfo[1]);
            $this->assertStringContainsString($constraint, $error->getMessage());
        }
    }

    public function test_a_form_key_is_used_once_and_a_notice_needs_its_report(): void
    {
        $id = $this->report(['idempotency_key' => str_repeat('a', 32)]);
        $this->rejected(1062, fn () => $this->report(['idempotency_key' => str_repeat('a', 32)]));
        $event = ['event_key' => 'argo_report:'.$id.':submitted', 'kind' => 'argo_report_submitted', 'source_module' => 'argo',
            'department_id' => $this->staff['department'], 'argo_report_id' => $id, 'state' => 'open', 'occurred_at' => self::NOW];
        $this->rejected(4025, fn () => $this->database->table('notification_events')->insert(['argo_report_id' => null] + $event));
        $this->rejected(4025, fn () => $this->database->table('notification_events')->insert(['source_module' => 'calendar'] + $event));
        $this->database->table('notification_events')->insert($event);
        $this->rejected(1451, fn () => $this->database->table('argo_reports')->where('id', $id)->delete());
    }

    public function test_an_empty_schema_round_trips_and_history_refuses_rollback_before_any_ddl(): void
    {
        $this->migration()->down();
        $this->assertFalse(Schema::connection('mariadb')->hasTable('argo_reports'));
        $this->assertFalse(Schema::connection('mariadb')->hasColumn('notification_events', 'argo_report_id'));
        $this->assertTrue(Schema::connection('mariadb')->hasTable('argo_tickets'));
        $this->migration()->up();

        $this->report([]);
        try {
            $this->migration()->down();
            $this->fail('Rollback must preserve report history.');
        } catch (RuntimeException $error) {
            $this->assertSame('Refusing rollback of Argo reports with report history.', $error->getMessage());
        }
        $this->assertTrue(Schema::connection('mariadb')->hasColumn('notification_events', 'argo_report_id'));
    }

    private function report(array $changes): int
    {
        return (int) $this->database->table('argo_reports')->insertGetId($changes + [
            'reference' => 'ARI-ABCDEFG'.(2 + $this->keys), 'department_id' => $this->staff['department'], 'submitted_by_user_id' => $this->staff['id'],
            'idempotency_key' => sprintf('schema-%026d', ++$this->keys), 'title' => 'بلاغ', 'description' => 'نص', 'status' => 'submitted',
            'submitted_at' => self::NOW, 'updated_at' => self::NOW,
        ]);
    }

    private function rejected(int $code, callable $write): void
    {
        try {
            $write();
            $this->fail('The report invariant must also hold below the service.');
        } catch (QueryException $error) {
            $this->assertSame($code, (int) $error->errorInfo[1]);
        }
    }

    /** 93 itself, whose up() is followed by 97's idempotent up(): 93's down rewrites the kind check 97 widens. */
    private function migration(): object
    {
        $argo = require database_path('migrations/2026_12_21_000093_create_argo_report_tables.php');

        return new class($argo)
        {
            public function __construct(private readonly object $argo) {}

            public function up(): void
            {
                $this->argo->up();
                (require database_path('migrations/2026_12_30_000097_add_reservation_attachment_storage.php'))->up();
            }

            public function down(): void
            {
                $this->argo->down();
            }
        };
    }
}
