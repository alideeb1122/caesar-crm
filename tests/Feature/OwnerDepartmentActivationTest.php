<?php

namespace Tests\Feature;

use App\Identity\StaffActivation;
use App\Identity\StaffFirstLogin;
use App\Organization\Departments;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\StaffSetupTestCase;

class OwnerDepartmentActivationTest extends StaffSetupTestCase
{
    #[DataProvider('leaderRoles')]
    public function test_owner_activates_only_after_leader_completes_setup_and_records_reason(string $role): void
    {
        $this->prepareStaff($role);
        $departments = app(Departments::class);
        $this->reject(fn () => $departments->activateForOwner($this->session, $this->staff['department'], ['reason' => 'Ready for work']));
        $this->database->table('users')->where('id', $this->staff['id'])->update(['recovery_email_verified_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        app(StaffFirstLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD);
        app(StaffActivation::class)->activate($this->staffSession);
        $this->reject(fn () => $departments->activateForOwner($this->session, $this->staff['department'], ['reason' => '   ']));
        $departments->activateForOwner($this->session, $this->staff['department'], ['reason' => '  Ready for work  ']);
        $this->assertSame('active', $this->database->table('departments')->where('id', $this->staff['department'])->value('status'));
        $audit = $this->database->table('audit_events')->where('event_type', 'department.activated')->get();
        $this->assertCount(1, $audit);
        $this->assertSame('Ready for work', $audit[0]->reason);
        $this->assertSame($this->staff['department'], (int) $audit[0]->department_id);
        $this->reject(fn () => $departments->activateForOwner($this->session, $this->staff['department'], ['reason' => 'Duplicate']));
        $this->assertSame(1, $this->database->table('audit_events')->where('event_type', 'department.activated')->count());
    }

    public static function leaderRoles(): array
    {
        return [['department_head'], ['hr']];
    }

    public function test_active_but_unprepared_leader_cannot_enable_department(): void
    {
        $this->prepareStaff();
        $this->database->table('users')->where('id', $this->staff['id'])->update(['status' => 'active']);
        $this->reject(fn () => app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'Test']));
        $this->assertSame('inactive', $this->database->table('departments')->where('id', $this->staff['department'])->value('status'));
        $this->assertSame(0, $this->database->table('audit_events')->where('event_type', 'department.activated')->count());
    }
}
