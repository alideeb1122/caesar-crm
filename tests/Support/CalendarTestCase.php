<?php

namespace Tests\Support;

use App\Calendar\CalendarEvents;
use App\Identity\StaffLogin;
use App\Organization\Departments;

abstract class CalendarTestCase extends StaffSetupTestCase
{
    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            // Only calendar notices reference revisions; other notification history is never touched.
            $calendarNotices = $this->database->table('notification_events')->where('source_module', 'calendar')->select('id');
            $this->database->table('user_notifications')->whereIn('notification_event_id', $calendarNotices)->delete();
            $this->database->table('notification_events')->where('source_module', 'calendar')->delete();
            foreach (['calendar_event_revisions', 'calendar_event_users', 'calendar_event_departments', 'calendar_events'] as $table) {
                $this->database->table($table)->delete();
            }
            $this->database->table('command_attempts')->where('command_type', 'like', 'calendar_event.%')->delete();
        }
        parent::tearDown();
    }

    protected function publisher(string $role = 'department_head'): void
    {
        $this->activeStaff($role);
        if ($role !== 'employee') {
            app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم التقويم']);
        }
        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
    }

    protected function draft(array $overrides = []): array
    {
        return array_replace([
            'title' => 'اجتماع القسم', 'label' => 'business', 'audience' => 'departments',
            'department_ids' => [$this->staff['department']], 'user_ids' => [], 'all_day' => '0',
            'starts_at' => '2026-11-01T09:00', 'ends_at' => '2026-11-01T10:00',
        ], $overrides);
    }

    protected function createEvent(array $overrides = [], string $key = '1'): array
    {
        return app(CalendarEvents::class)->createForStaff($this->staffSession, str_repeat($key, 32), $this->draft($overrides));
    }
}
