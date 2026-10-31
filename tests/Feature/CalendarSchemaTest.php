<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\CalendarTestCase;

class CalendarSchemaTest extends CalendarTestCase
{
    public static function invalidEventChanges(): array
    {
        return [
            'unknown label' => [['label' => 'holiday']], 'padded label' => [['label' => 'business ']],
            'unknown audience' => [['audience' => 'everyone']], 'padded status' => [['status' => 'active ']],
            'employee publisher' => [['creator_role' => 'employee']], 'head company' => [['audience' => 'company']],
            'head without department' => [['owner_department_id' => null]], 'zero version' => [['version' => 0]],
            'blank title' => [['title' => '  ']], 'reversed time' => [['ends_at_utc' => '2026-11-01 05:00:00']],
            'zero duration' => [['ends_at_utc' => '2026-11-01 06:00:00']], 'missing end' => [['ends_at_utc' => null]],
            'unknown all_day' => [['all_day' => 2]], 'date mixed with time' => [['start_date' => '2026-11-01']],
            'missing all day dates' => [['all_day' => 1, 'starts_at_utc' => null, 'ends_at_utc' => null]],
            'cancel without metadata' => [['status' => 'cancelled']], 'active with cancellation reason' => [['cancel_reason' => 'سبب']],
            'updated before creation' => [['updated_at' => '1000-01-01 00:00:00']],
        ];
    }

    #[DataProvider('invalidEventChanges')]
    public function test_database_refuses_invalid_calendar_lifecycle_or_timing(array $changes): void
    {
        $this->publisher();
        $event = $this->createEvent();
        try {
            $this->database->table('calendar_events')->where('id', $event['id'])->update($changes);
            $this->fail('A calendar invariant must also hold below the service boundary.');
        } catch (QueryException $error) {
            $this->assertSame(4025, (int) $error->errorInfo[1]);
        }
    }

    public function test_same_day_all_day_event_has_dates_only_and_real_restrict_references(): void
    {
        $this->publisher();
        $event = $this->createEvent(['all_day' => '1', 'starts_at' => '', 'ends_at' => '', 'start_date' => '2026-11-01', 'end_date' => '2026-11-01']);
        $row = $this->database->table('calendar_events')->where('id', $event['id'])->first();
        $this->assertSame(['2026-11-01', '2026-11-01', null, null], [$row->start_date, $row->end_date, $row->starts_at_utc, $row->ends_at_utc]);
        $references = $this->database->select("SELECT REFERENCED_TABLE_NAME, DELETE_RULE, UPDATE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = 'crm_ci_test' AND TABLE_NAME LIKE 'calendar\\_%'");
        $this->assertCount(11, $references);
        foreach ($references as $reference) {
            $this->assertContains($reference->REFERENCED_TABLE_NAME, ['users', 'departments', 'command_attempts', 'calendar_events']);
            $this->assertSame(['RESTRICT', 'RESTRICT'], [$reference->DELETE_RULE, $reference->UPDATE_RULE]);
        }
        foreach (['calendar_events', 'calendar_event_departments', 'calendar_event_users', 'calendar_event_revisions'] as $table) {
            $metadata = $this->database->selectOne("SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = ?", [$table]);
            $this->assertSame(['InnoDB', 'utf8mb4_unicode_ci'], [$metadata->ENGINE, $metadata->TABLE_COLLATION]);
        }
    }

    public function test_calendar_revision_identity_and_original_command_cannot_be_reused_or_deleted(): void
    {
        $this->publisher();
        $event = $this->createEvent();
        $revision = (array) $this->database->table('calendar_event_revisions')->where('event_id', $event['id'])->first();
        unset($revision['id']);
        foreach ([fn () => $this->database->table('calendar_event_revisions')->insert($revision),
            fn () => $this->database->table('calendar_event_departments')->insert(['event_id' => $event['id'], 'department_id' => $this->staff['department']])] as $operation) {
            try {
                $operation();
                $this->fail('A revision or audience member must be unique.');
            } catch (QueryException $error) {
                $this->assertSame(1062, (int) $error->errorInfo[1]);
            }
        }
        try {
            $this->database->table('command_attempts')->where('id', $revision['command_attempt_id'])->delete();
            $this->fail('A published event must retain its creation command.');
        } catch (QueryException $error) {
            $this->assertSame(1451, (int) $error->errorInfo[1]);
        }
    }

    public function test_populated_rollback_refuses_before_dropping_any_calendar_table(): void
    {
        $this->publisher();
        $this->createEvent();
        $migration = require database_path('migrations/2026_10_31_000062_create_calendar_tables.php');
        try {
            $migration->down();
            $this->fail('Rollback must preserve appointments and their history.');
        } catch (RuntimeException $error) {
            $this->assertSame('Refusing rollback of populated calendar tables.', $error->getMessage());
        }
        $this->assertSame(4, (int) $this->database->selectOne("SELECT COUNT(*) AS count FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME LIKE 'calendar\\_%'")->count);
        $this->assertSame(1, $this->database->table('calendar_events')->count());
    }
}
