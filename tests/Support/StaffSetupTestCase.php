<?php

namespace Tests\Support;

use App\Identity\StaffActivation;
use App\Identity\StaffFirstLogin;
use App\Organization\Departments;
use App\Organization\StaffAccountCreation;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;

abstract class StaffSetupTestCase extends ActiveOwnerTestCase
{
    protected array $staff;

    protected Store $staffSession;

    protected const PASSWORD = 'A permanent staff passphrase 2026!';

    protected function tearDown(): void
    {
        if (isset($this->staff)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $this->database->table('outbox_events')->delete();
            $this->database->table('recovery_email_changes')->delete();
            $this->database->table('password_reset_tokens')->delete();
        }
        parent::tearDown();
    }

    /** Active staff with a verified recovery email, through the real setup and activation services. */
    protected function activeStaff(string $role = 'department_head'): void
    {
        $this->prepareStaff($role);
        $this->database->table('users')->where('id', $this->staff['id'])->update(['recovery_email_verified_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        app(StaffFirstLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD);
        app(StaffActivation::class)->activate($this->staffSession);
    }

    protected function prepareStaff(string $role = 'department_head'): void
    {
        $this->login($this->session, 1790800030);
        $department = app(Departments::class)->createForOwner($this->session, [
            'code' => $role === 'hr' ? 'HR' : 'VISA', 'name_ar' => 'قسم', 'name_en' => 'Department', 'display_order' => 1,
        ]);
        if ($role === 'employee') {
            $this->database->table('departments')->where('id', $department)->update(['status' => 'active']);
        }
        $handoff = app(StaffAccountCreation::class)->createForOwner($this->session, [
            'display_name_ar' => 'موظف', 'display_name_en' => 'Staff', 'recovery_email' => 'staff@example.test',
            'department_id' => $department, 'role' => $role, 'preferred_locale' => 'ar',
        ]);
        $this->staff = $handoff + ['id' => (int) $this->database->table('users')->where('account_code', $handoff['account_code'])->value('id'), 'department' => $department];
        $this->staffSession = $this->store();
        app(StaffFirstLogin::class)->start($this->staffSession, $handoff['account_code'], $handoff['temporary_password']);
        app(StaffFirstLogin::class)->changePassword($this->staffSession, $handoff['temporary_password'], self::PASSWORD);
    }
}
