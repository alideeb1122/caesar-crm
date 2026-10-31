<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\CalendarTestCase;

class CalendarNotificationSchemaTest extends CalendarTestCase
{
    public static function invalidCalendarNotices(): array
    {
        return [
            'unknown kind' => [['kind' => 'calendar_other'], null],
            'finance kind on a calendar notice' => [['kind' => 'finance_delivery_failed', 'source_module' => 'visa'], null],
            'other source' => [['source_module' => 'visa'], 'chk_notification_events_kind_source'],
            'padded source' => [['source_module' => 'calendar '], 'chk_notification_events_kind_source'],
            'missing revision' => [['calendar_event_revision_id' => null], 'chk_notification_events_calendar_reference'],
            'resolved' => [['state' => 'resolved', 'resolved_at' => 'occurred'], 'chk_notification_events_calendar_state'],
            'origin department' => [['department_id' => 'own'], 'chk_notification_events_department'],
        ];
    }

    #[DataProvider('invalidCalendarNotices')]
    public function test_database_refuses_an_invalid_calendar_notice(array $changes, ?string $constraint): void
    {
        $id = $this->notice();
        $changes = array_map(fn ($value) => match ($value) {
            'own' => $this->staff['department'], 'occurred' => $this->database->raw('occurred_at'), default => $value,
        }, $changes);
        try {
            $this->database->table('notification_events')->where('id', $id)->update($changes);
            $this->fail('A calendar notice invariant must also hold below the service boundary.');
        } catch (QueryException $error) {
            $this->assertSame(4025, (int) $error->errorInfo[1]);
            if ($constraint !== null) {
                $this->assertStringContainsString($constraint, $error->getMessage());
            }
        }
    }

    public static function departmentlessEarlierKinds(): array
    {
        return [
            'finance failure' => [['kind' => 'finance_delivery_failed', 'source_module' => 'visa', 'finance_notification_id' => 999999001]],
            'reservations finance failure' => [['kind' => 'finance_delivery_failed', 'source_module' => 'reservations', 'finance_notification_id' => 999999002]],
            'ground reminder' => [['kind' => 'ground_trip_reminder', 'source_module' => 'reservations', 'ground_trip_reminder_id' => 999999003]],
        ];
    }

    /** Foreign key checks are off for this session only, so the CHECK alone decides; a department makes the same row valid. */
    #[DataProvider('departmentlessEarlierKinds')]
    public function test_earlier_kinds_still_require_their_department(array $row): void
    {
        $this->publisher();
        $row += ['event_key' => 'schema:'.$row['kind'], 'state' => 'open', 'occurred_at' => '2026-10-31 00:00:00'];
        $this->database->statement('SET SESSION foreign_key_checks = 0');
        try {
            try {
                $this->database->table('notification_events')->insert($row + ['department_id' => null]);
                $this->fail('Only a calendar notice may be without a department.');
            } catch (QueryException $error) {
                $this->assertSame(4025, (int) $error->errorInfo[1]);
                $this->assertStringContainsString('chk_notification_events_department', $error->getMessage());
            }
            $this->database->table('notification_events')->insert($row + ['department_id' => $this->staff['department']]);
            $this->database->table('notification_events')->where('event_key', $row['event_key'])->delete();
        } finally {
            $this->database->statement('SET SESSION foreign_key_checks = 1');
        }
    }

    public function test_revision_reference_is_restrict_and_unique_per_revision_and_kind(): void
    {
        $id = $this->notice();
        $event = (array) $this->database->table('notification_events')->where('id', $id)->first();
        $references = $this->database->select("SELECT CONSTRAINT_NAME, REFERENCED_TABLE_NAME, DELETE_RULE, UPDATE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = 'crm_ci_test' AND CONSTRAINT_NAME IN ('notification_events_calendar_revision_foreign', 'notification_events_department_foreign') ORDER BY CONSTRAINT_NAME");
        $this->assertSame([['notification_events_calendar_revision_foreign', 'calendar_event_revisions', 'RESTRICT', 'RESTRICT'], ['notification_events_department_foreign', 'departments', 'RESTRICT', 'RESTRICT']],
            array_map(fn (object $reference): array => [$reference->CONSTRAINT_NAME, $reference->REFERENCED_TABLE_NAME, $reference->DELETE_RULE, $reference->UPDATE_RULE], $references));
        try {
            $this->database->table('calendar_event_revisions')->where('id', $event['calendar_event_revision_id'])->delete();
            $this->fail('A notified revision must not be deleted.');
        } catch (QueryException $error) {
            $this->assertSame(1451, (int) $error->errorInfo[1]);
        }
        unset($event['id']);
        foreach ([['event_key' => 'calendar:copy'], []] as $changes) {
            try {
                $this->database->table('notification_events')->insert($changes + $event);
                $this->fail('A revision has at most one notice per kind and key.');
            } catch (QueryException $error) {
                $this->assertSame(1062, (int) $error->errorInfo[1]);
            }
        }
    }

    public function test_populated_rollback_refuses_before_any_ddl(): void
    {
        $this->notice();
        $migration = require database_path('migrations/2026_10_31_000064_add_calendar_notifications.php');
        try {
            $migration->down();
            $this->fail('Rollback must preserve delivered calendar notices.');
        } catch (RuntimeException $error) {
            $this->assertSame('Refusing rollback of populated calendar notifications.', $error->getMessage());
        }
        $column = $this->database->selectOne("SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'notification_events' AND COLUMN_NAME = 'department_id'");
        $this->assertSame('YES', $column->IS_NULLABLE);
        $this->assertSame(1, (int) $this->database->selectOne("SELECT COUNT(*) AS count FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'notification_events' AND COLUMN_NAME = 'calendar_event_revision_id'")->count);
        $this->assertSame(4, (int) $this->database->selectOne("SELECT COUNT(*) AS count FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = 'crm_ci_test' AND CONSTRAINT_NAME IN ('chk_notification_events_kind_source', 'chk_notification_events_calendar_reference', 'chk_notification_events_calendar_state', 'chk_notification_events_department')")->count);
        $this->assertSame(1, $this->database->table('notification_events')->where('source_module', 'calendar')->count());
    }

    /** One real calendar notice, produced by a head creating a departmental event with one other member. */
    private function notice(): int
    {
        $this->publisher();
        $this->database->table('roles')->insertOrIgnore([
            'key' => 'employee', 'name_ar' => 'موظف', 'name_en' => 'Employee', 'is_system' => 1, 'created_at' => '2026-10-31 00:00:00', 'updated_at' => '2026-10-31 00:00:00',
        ]);
        $this->database->table('users')->insert([
            'account_code' => 'CALSCHEMA1', 'display_name_ar' => 'مستلم', 'display_name_en' => 'Recipient', 'must_change_password' => 0,
            'current_department_id' => $this->staff['department'], 'current_role_id' => $this->database->table('roles')->where('key', 'employee')->value('id'),
            'status' => 'active', 'created_at' => '2026-10-31 00:00:00', 'updated_at' => '2026-10-31 00:00:00',
        ]);
        $this->createEvent();

        return (int) $this->database->table('notification_events')->where('source_module', 'calendar')->sole()->id;
    }
}
