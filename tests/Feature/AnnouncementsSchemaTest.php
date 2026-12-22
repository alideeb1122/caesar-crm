<?php

namespace Tests\Feature;

use App\Organization\Departments;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\RestoresArgoReports;
use Tests\Support\StaffSetupTestCase;

/**
 * Migration 81 only: rows are written directly to prove the publishing scopes, the withdrawal record and the notice references
 * below the service; an empty schema round-trips exactly and any announcement history refuses rollback before any DDL.
 */
class AnnouncementsSchemaTest extends StaffSetupTestCase
{
    use RestoresArgoReports;

    private const NOW = '2026-11-26 10:00:00.000000';

    protected function setUp(): void
    {
        parent::setUp();
        $this->rollBackArgoReports();
        $this->activeStaff('department_head');
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            if (! Schema::connection('mariadb')->hasTable('announcements')) {
                $this->migration()->up();
            }
            $events = $this->database->table('notification_events')->where('source_module', 'announcements')->pluck('id');
            $this->database->table('notification_events')->whereIn('id', $events)->delete();
            $this->database->table('announcement_recipients')->delete();
            $this->database->table('announcements')->delete();
            $this->database->table('command_attempts')->where('command_type', 'announcement.schema')->delete();
            $this->restoreArgoReports();
        }
        parent::tearDown();
    }

    public static function invalidAnnouncements(): array
    {
        return [
            'head to the company' => [['audience' => 'company', 'audience_department_id' => null], 'chk_announcements_creator'],
            'head to another department' => [['audience_department_id' => 'other'], 'chk_announcements_creator'],
            'hr to a department' => [['creator_role' => 'hr'], 'chk_announcements_creator'],
            'owner with a department' => [['creator_role' => 'owner', 'audience' => 'company', 'audience_department_id' => null], 'chk_announcements_creator'],
            'company with a department' => [['creator_role' => 'owner', 'creator_department_id' => null, 'audience' => 'company'], 'chk_announcements_audience'],
            'blank title' => [['title' => '  '], 'chk_announcements_text'],
            'withdrawn without a reason' => [['status' => 'withdrawn', 'withdrawn_at' => self::NOW, 'withdrawn_by_user_id' => 'self', 'withdrawn_by_role' => 'department_head'], 'chk_announcements_status'],
            'active with a withdrawal' => [['withdrawal_reason' => 'سبب'], 'chk_announcements_status'],
            'deleted state' => [['status' => 'deleted'], 'chk_announcements_status'],
        ];
    }

    #[DataProvider('invalidAnnouncements')]
    public function test_database_refuses_an_announcement_outside_the_approved_scopes(array $changes, string $constraint): void
    {
        $other = app(Departments::class)->createForOwner($this->session, ['code' => 'FINANCE', 'name_ar' => 'المالية', 'name_en' => 'Finance', 'display_order' => 9]);
        $changes = array_map(fn ($value) => match ($value) {
            'other' => $other, 'self' => $this->staff['id'], default => $value
        }, $changes);
        try {
            $this->announcement($changes);
            $this->fail('An announcement invariant must also hold below the service boundary.');
        } catch (QueryException $error) {
            $this->assertSame(4025, (int) $error->errorInfo[1]);
            $this->assertStringContainsString($constraint, $error->getMessage());
        }
    }

    public function test_one_recipient_row_per_person_and_notices_reference_their_announcement_without_a_department(): void
    {
        $id = $this->announcement([]);
        $recipient = ['announcement_id' => $id, 'recipient_user_id' => $this->staff['id'], 'recipient_department_id' => $this->staff['department'], 'created_at' => self::NOW];
        $this->database->table('announcement_recipients')->insert($recipient);
        $this->rejected(1062, fn () => $this->database->table('announcement_recipients')->insert($recipient));
        $this->rejected(4025, fn () => $this->database->table('announcement_recipients')->where('announcement_id', $id)->update(['opened_at' => '2026-11-25 00:00:00']));

        $event = ['event_key' => 'announcement:'.$id.':published', 'kind' => 'announcement_published', 'source_module' => 'announcements',
            'department_id' => null, 'announcement_id' => $id, 'state' => 'open', 'occurred_at' => self::NOW];
        $this->rejected(4025, fn () => $this->database->table('notification_events')->insert(['announcement_id' => null] + $event));
        $this->rejected(4025, fn () => $this->database->table('notification_events')->insert(['department_id' => $this->staff['department']] + $event));
        $this->rejected(4025, fn () => $this->database->table('notification_events')->insert(['source_module' => 'calendar'] + $event));
        $this->database->table('notification_events')->insert($event);
        $this->rejected(1062, fn () => $this->database->table('notification_events')->insert(['event_key' => 'announcement:copy'] + $event));
        $this->rejected(1451, fn () => $this->database->table('announcements')->where('id', $id)->delete());
    }

    public function test_an_empty_schema_round_trips_and_history_refuses_rollback_before_any_ddl(): void
    {
        $kinds = fn (): string => (string) $this->database->selectOne("SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'notification_events' AND CONSTRAINT_NAME = 'chk_notification_events_kind_source'")->CHECK_CLAUSE;
        $this->migration()->down();
        $this->assertFalse(Schema::connection('mariadb')->hasTable('announcements'));
        $this->assertFalse(Schema::connection('mariadb')->hasColumn('notification_events', 'announcement_id'));
        $this->assertStringNotContainsString('announcement', $kinds());
        $this->assertStringContainsString('attendance_export_ready', $kinds());
        $this->migration()->up();
        $this->assertStringContainsString("'announcement_published'", $kinds());

        $this->announcement([]);
        try {
            $this->migration()->down();
            $this->fail('Rollback must preserve announcement history.');
        } catch (RuntimeException $error) {
            $this->assertSame('Refusing rollback of announcements with announcement history.', $error->getMessage());
        }
        $this->assertTrue(Schema::connection('mariadb')->hasColumn('notification_events', 'announcement_id'));
    }

    /** One valid head announcement for their own department, with $changes applied. */
    private function announcement(array $changes): int
    {
        $command = (int) $this->database->table('command_attempts')->insertGetId(['actor_user_id' => $this->staff['id'], 'command_type' => 'announcement.schema',
            'scope_key' => 'new', 'idempotency_key' => bin2hex(random_bytes(16)), 'payload_hash' => str_repeat('a', 64), 'state' => 'processing', 'created_at' => self::NOW]);

        return (int) $this->database->table('announcements')->insertGetId($changes + [
            'creator_user_id' => $this->staff['id'], 'creator_role' => 'department_head', 'creator_department_id' => $this->staff['department'],
            'audience' => 'department', 'audience_department_id' => $this->staff['department'], 'title' => 'تعميم', 'body' => 'نص', 'status' => 'active',
            'creation_command_id' => $command, 'published_at' => self::NOW, 'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);
    }

    private function rejected(int $code, callable $write): void
    {
        try {
            $write();
            $this->fail('The announcement invariant must also hold below the service.');
        } catch (QueryException $error) {
            $this->assertSame($code, (int) $error->errorInfo[1]);
        }
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_11_26_000081_create_announcements_tables.php');
    }
}
