<?php

namespace Tests\Feature;

use App\Calendar\CalendarEvents;
use App\Calendar\CalendarFeed;
use App\Identity\StaffActivation;
use App\Identity\StaffFirstLogin;
use App\Identity\StaffLogin;
use App\Organization\StaffAccountCreation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Tests\Support\CalendarTestCase;

/**
 * FIN-WORKSPACE slice 2 on MariaDB: the Finance head publishes within Finance like any department head, participants receive
 * the event, and no company-wide or other-department calendar right comes with the Finance department.
 */
class FinanceCalendarTest extends CalendarTestCase
{
    private const RANGE = ['from' => '2026-11-01', 'until' => '2026-11-02'];

    public function test_finance_head_publishes_inside_finance_only_and_participants_see_their_events(): void
    {
        $this->publisher('department_head');
        $finance = $this->staff['department'];
        $this->database->table('departments')->where('id', $finance)->update(['code' => 'FINANCE', 'name_ar' => 'المالية', 'name_en' => 'Finance']);
        $visa = (int) $this->database->table('departments')->insertGetId(['code' => 'VISA', 'name_ar' => 'الفيزا', 'name_en' => 'Visa', 'status' => 'active',
            'display_order' => 2, 'created_at' => '2026-09-30 00:00:00', 'updated_at' => '2026-09-30 00:00:00']);
        [$clerkId, $clerk] = $this->member('clerk', 'employee', $finance);
        [, $colleague] = $this->member('colleague', 'employee', $finance);
        [, $outsider] = $this->member('outsider', 'employee', $visa);

        $department = $this->createEvent([], '1');
        $meeting = $this->createEvent(['audience' => 'users', 'department_ids' => [], 'user_ids' => [$clerkId], 'title' => 'مراجعة شخصية'], '2');
        $ids = fn (Store $session): array => app(CalendarFeed::class)->forStaff($session, self::RANGE)->pluck('id')->map(fn ($id): int => (int) $id)->sort()->values()->all();
        $this->assertSame([$department['id'], $meeting['id']], $ids($clerk));
        $this->assertSame([$department['id']], $ids($colleague), 'A users event reaches its participants only.');
        $this->assertSame([], $ids($outsider));
        $this->assertNull(app(CalendarFeed::class)->detailForStaff($outsider, $department['id']));

        foreach ([['audience' => 'company', 'department_ids' => []], ['department_ids' => [$visa]], ['department_ids' => [$finance, $visa]]] as $index => $draft) {
            try {
                $this->createEvent($draft, (string) (3 + $index));
                $this->fail('The Finance head must not publish beyond Finance.');
            } catch (AuthorizationException $error) {
                $this->assertSame(__('calendar.forbidden'), $error->getMessage());
            }
        }
        try {
            app(CalendarEvents::class)->createForStaff($clerk, str_repeat('9', 32), $this->draft());
            $this->fail('A Finance employee does not publish department events.');
        } catch (AuthorizationException $error) {
            $this->assertSame(__('calendar.forbidden'), $error->getMessage());
        }
        $this->assertSame(2, $this->database->table('calendar_events')->count());
    }

    /** @return array{0: int, 1: Store} */
    private function member(string $name, string $role, int $department): array
    {
        $handoff = app(StaffAccountCreation::class)->createForOwner($this->session, [
            'display_name_ar' => 'زميل', 'display_name_en' => 'Colleague', 'recovery_email' => $name.'@example.test',
            'department_id' => $department, 'role' => $role, 'preferred_locale' => 'ar',
        ]);
        $id = (int) $this->database->table('users')->where('account_code', $handoff['account_code'])->value('id');
        $store = $this->store();
        app(StaffFirstLogin::class)->start($store, $handoff['account_code'], $handoff['temporary_password']);
        app(StaffFirstLogin::class)->changePassword($store, $handoff['temporary_password'], self::PASSWORD);
        $this->database->table('users')->where('id', $id)->update(['recovery_email_verified_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        app(StaffFirstLogin::class)->start($store, $handoff['account_code'], self::PASSWORD);
        app(StaffActivation::class)->activate($store);
        $this->assertSame('authenticated', app(StaffLogin::class)->start($store, $handoff['account_code'], self::PASSWORD, $this->device()));

        return [$id, $store];
    }
}
