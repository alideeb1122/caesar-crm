<?php

namespace Tests\Feature;

use App\Attendance\Exports\AttendanceExportWorker;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Support\AttendanceExportTestCase;
use Tests\Support\RestoresArgoReports;

/**
 * Migration 71 only: an empty schema rolls back to the exact 70 contract and recreates exactly; any export history refuses
 * rollback before any DDL; real rows are mutated directly to prove the invariants below the services.
 */
class AttendanceExportSchemaTest extends AttendanceExportTestCase
{
    use RestoresArgoReports;

    private const HISTORY = 'Refusing rollback of attendance exports with export history.';

    private bool $restoreAnnouncements = false;

    protected function setUp(): void
    {
        parent::setUp();
        // 81 widens 71's kind/source and department checks; roll it back first so 71 round-trips its own contract, restore it last.
        if (Schema::connection('mariadb')->hasTable('announcements')) {
            $this->rollBackArgoReports();
            (require database_path('migrations/2026_11_26_000081_create_announcements_tables.php'))->down();
            $this->restoreAnnouncements = true;
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->database) && ! Schema::connection('mariadb')->hasTable('attendance_export_requests')) {
            $this->migration()->up();
        }
        if (isset($this->database) && $this->restoreAnnouncements) {
            (require database_path('migrations/2026_11_26_000081_create_announcements_tables.php'))->up();
            $this->restoreArgoReports();
        }
        parent::tearDown();
    }

    public function test_an_empty_schema_round_trips_exactly_and_history_refuses_rollback_before_any_ddl(): void
    {
        $current = $this->schema();
        $this->migration()->down();
        $this->assertFalse(Schema::connection('mariadb')->hasTable('attendance_export_requests'));
        $this->assertFalse(Schema::connection('mariadb')->hasTable('attendance_export_files'));
        $this->assertFalse(Schema::connection('mariadb')->hasColumn('notification_events', 'attendance_export_request_id'));
        $kindSource = $this->database->selectOne("SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'notification_events' AND CONSTRAINT_NAME = 'chk_notification_events_kind_source'")->CHECK_CLAUSE;
        $this->assertStringContainsString("'attendance_missing_checkin'", $kindSource);
        $this->assertStringNotContainsString('attendance_export', $kindSource);
        $restored = $this->schema();
        $this->migration()->up();
        $this->assertSame($current, $this->schema());
        $this->migration()->down();
        $this->assertSame($restored, $this->schema());
        $this->migration()->up();
        $this->assertSame($current, $this->schema());

        $this->ready();
        try {
            $this->migration()->down();
            $this->fail('Rollback must preserve export history.');
        } catch (RuntimeException $error) {
            $this->assertSame(self::HISTORY, $error->getMessage());
        }
        $this->assertSame($current, $this->schema());
    }

    public function test_requests_files_and_notices_keep_their_invariants_below_the_services(): void
    {
        $id = $this->ready();
        $request = fn (array $changes): callable => fn () => $this->database->table('attendance_export_requests')->where('id', $id)->update($changes);
        foreach ([['state' => 'queued'], ['state' => 'processing'], ['state' => 'failed'], ['expires_at' => $this->row($id)->ready_at], ['requester_department_id' => null],
            ['requester_role' => 'owner'], ['report_kind' => 'daily'], ['format' => 'docx'], ['locale' => 'fr'], ['attempts' => 4], ['retries' => 4],
            ['failure_code' => 'export_failed'], ['claim_file_key' => 'NOT-A-KEY'], ['month' => '2026-13']] as $changes) {
            $this->rejected([4025, 1451, 1452], $request($changes));
        }
        $file = (array) $this->database->table('attendance_export_files')->where('request_id', $id)->sole();
        unset($file['id']);
        // At most one published file per request, of the request's own format, with its size and digest.
        $this->rejected([1062], fn () => $this->database->table('attendance_export_files')->insert(['file_key' => str_repeat('b', 32)] + $file));
        $this->rejected([1452], fn () => $this->database->table('attendance_export_files')->insert(['file_key' => str_repeat('c', 32), 'format' => 'pdf', 'state' => 'pending',
            'published' => null, 'bytes' => null, 'sha256' => null, 'published_at' => null] + $file));
        $this->rejected([4025], fn () => $this->database->table('attendance_export_files')->where('request_id', $id)->update(['bytes' => null]));
        $this->rejected([4025], fn () => $this->database->table('attendance_export_files')->where('request_id', $id)->update(['published' => null]));
        foreach (['bytes', 'published'] as $required) {
            $this->rejected([4025], fn () => $this->database->table('attendance_export_files')->where('request_id', $id)
                ->update(['state' => 'expired', $required => null]));
        }
        $this->rejected([1451], fn () => $this->database->table('attendance_export_requests')->where('id', $id)->delete());

        $event = (array) $this->database->table('notification_events')->where('attendance_export_request_id', $id)->sole();
        $eventId = $event['id'];
        unset($event['id']);
        $copy = fn (array $changes): callable => fn () => $this->database->table('notification_events')->insert(['event_key' => 'schema:copy'] + $changes + $event);
        $this->rejected([1062], $copy([]));
        $this->rejected([4025], $copy(['kind' => 'attendance_export_failed', 'attendance_export_request_id' => null]));
        $this->rejected([4025], $copy(['kind' => 'attendance_adjusted']));
        $this->rejected([4025], $copy(['kind' => 'attendance_export_failed', 'source_module' => 'calendar']));
        $this->rejected([4025], $copy(['kind' => 'attendance_export_failed', 'attendance_user_id' => $this->staff['id']]));
        $this->rejected([4025], $copy(['kind' => 'attendance_export_failed', 'department_id' => null]));
        $this->rejected([1452], $copy(['kind' => 'attendance_export_failed', 'department_id' => $this->department('OPS')]));
        $this->rejected([4025], fn () => $this->database->table('notification_events')->where('id', $eventId)->update(['state' => 'resolved', 'resolved_at' => $event['occurred_at']]));
    }

    /** One real export, worked by the real worker: request, published file and ready notice. */
    private function ready(): int
    {
        $this->worked('staff');
        $id = $this->ask($this->actors['staff']['session'], ['kind' => 'monthly', 'month' => '2026-10', 'format' => 'xlsx'])['id'];
        $this->assertSame('ready', app(AttendanceExportWorker::class)->runDirect($id, 10.0));

        return $id;
    }

    /** @param list<int> $codes */
    private function rejected(array $codes, callable $write): void
    {
        try {
            $write();
            $this->fail('The export invariant must also hold below the services.');
        } catch (QueryException $error) {
            $this->assertContains((int) $error->errorInfo[1], $codes);
        }
    }

    /** Columns, indexes, keys and checks of every table 71 creates or touches. */
    private function schema(): array
    {
        $tables = "TABLE_NAME IN ('notification_events', 'user_notifications', 'attendance_export_requests', 'attendance_export_files')";
        $rows = fn (string $sql): array => array_map(fn (object $row): array => (array) $row, $this->database->select($sql));

        return [
            $rows("SELECT TABLE_NAME, COLUMN_NAME, ORDINAL_POSITION, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'crm_ci_test' AND $tables ORDER BY TABLE_NAME, ORDINAL_POSITION"),
            $rows("SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = 'crm_ci_test' AND $tables ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX"),
            $rows("SELECT TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = 'crm_ci_test' AND $tables AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION"),
            $rows("SELECT TABLE_NAME, CONSTRAINT_NAME, CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = 'crm_ci_test' AND $tables ORDER BY TABLE_NAME, CONSTRAINT_NAME"),
        ];
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_11_04_000071_create_attendance_export_requests.php');
    }
}
