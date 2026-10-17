<?php

namespace Tests\Feature;

use App\Identity\FirstOwnerOnboarding;
use App\Identity\OwnerSessions;
use App\Identity\StaffFirstLogin;
use App\Organization\Departments;
use App\Organization\StaffAccountCreation;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ActiveOwnerTestCase;

class StaffFirstLoginTest extends ActiveOwnerTestCase
{
    private function staff(string $role = 'department_head'): array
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

        return $handoff + ['id' => (int) $this->database->table('users')->where('account_code', $handoff['account_code'])->value('id'), 'department' => $department];
    }

    #[DataProvider('roles')]
    public function test_allowed_staff_role_changes_password_without_activation_totp_or_owner_access(string $role): void
    {
        $staff = $this->staff($role);
        $setup = app(StaffFirstLogin::class);
        $session = $this->store();
        $setup->start($session, $staff['account_code'], $staff['temporary_password']);
        $deadline = $session->get('staff_first_login')['expires_at'];
        $this->assertSame($staff['id'], (int) $setup->current($session)->id);
        $this->reject(fn () => app(FirstOwnerOnboarding::class)->ownerId($session));
        $setup->start($session, $staff['account_code'], $staff['temporary_password']);
        $this->reject(fn () => app(OwnerSessions::class)->current($session));
        // An Owner session rejection invalidates that store; start a new restricted proof.
        $setup->start($session, $staff['account_code'], $staff['temporary_password']);
        $this->clock(1790800060);
        $newPassword = 'A long new staff passphrase 2026!';
        $setup->changePassword($session, $staff['temporary_password'], $newPassword);
        $this->assertSame($deadline, $session->get('staff_first_login')['expires_at']);
        $user = $setup->current($session);
        $this->assertSame('pending_first_login', $user->status);
        $this->assertSame(0, (int) $user->must_change_password);
        $this->assertNull($user->temporary_password_expires_at);
        $this->assertNotNull($user->password_changed_at);
        $this->assertTrue(Hash::check($newPassword, $user->password_hash));
        $this->reject(fn () => $setup->changePassword($session, $staff['temporary_password'], 'Another secure replacement passphrase'));
        $this->assertSame(0, $this->database->table('user_sessions')->where('user_id', $staff['id'])->count());
        $this->assertSame(0, $this->database->table('user_totp_credentials')->where('user_id', $staff['id'])->count());
        $session->save();
        $saved = file_get_contents($this->sessionDirectory.'/'.$session->getId());
        $this->assertStringNotContainsString($newPassword, $saved);
        $this->assertStringNotContainsString($staff['temporary_password'], $saved);
        $this->assertStringNotContainsString($user->password_hash, $saved);
        $setup->start($session, $staff['account_code'], $newPassword);
        $this->assertSame($staff['id'], (int) $setup->current($session)->id);
    }

    public static function roles(): array
    {
        return [['employee'], ['department_head'], ['hr']];
    }

    public function test_five_failed_passwords_commit_lock_and_one_safe_audit(): void
    {
        $staff = $this->staff();
        $setup = app(StaffFirstLogin::class);
        for ($i = 1; $i <= 5; $i++) {
            $this->reject(fn () => $setup->start($this->store(), $staff['account_code'], 'Wrong password'));
            $this->assertSame($i, (int) $this->database->table('users')->where('id', $staff['id'])->value('failed_login_attempts'));
        }
        $this->assertSame(1, $this->database->table('audit_events')->where('event_type', 'user.password_locked')->where('subject_id', $staff['id'])->count());
        $this->reject(fn () => $setup->start($this->store(), $staff['account_code'], $staff['temporary_password']));
        $this->clock(1790800931);
        $setup->start($session = $this->store(), $staff['account_code'], $staff['temporary_password']);
        $this->assertSame(0, (int) $setup->current($session)->failed_login_attempts);
        $this->assertNull($setup->current($session)->locked_until);
    }

    #[DataProvider('ineligibleChanges')]
    public function test_ineligible_state_cannot_start_or_keep_restricted_proof(array $changes): void
    {
        $staff = $this->staff();
        $setup = app(StaffFirstLogin::class);
        $setup->start($session = $this->store(), $staff['account_code'], $staff['temporary_password']);
        $this->database->table('users')->where('id', $staff['id'])->update($changes);
        $this->reject(fn () => $setup->current($session));
        $this->assertFalse($session->has('staff_first_login'));
        $this->reject(fn () => $setup->start($this->store(), $staff['account_code'], $staff['temporary_password']));
    }

    public static function ineligibleChanges(): array
    {
        return [
            [['status' => 'suspended']], [['status' => 'terminated', 'password_hash' => null, 'recovery_email' => null]], [['status' => 'active']],
            [['temporary_password_expires_at' => '2020-01-01 00:00:00']], [['password_hash' => null]],
            [['locked_until' => '2099-01-01 00:00:00']], [['current_department_id' => null]],
            [['must_change_password' => 0, 'password_changed_at' => null]],
        ];
    }

    #[DataProvider('fingerprintChanges')]
    public function test_security_mutation_revokes_existing_proof(array $changes): void
    {
        $staff = $this->staff();
        $setup = app(StaffFirstLogin::class);
        $setup->start($session = $this->store(), $staff['account_code'], $staff['temporary_password']);
        $this->database->table('users')->where('id', $staff['id'])->update($changes);
        $this->reject(fn () => $setup->current($session));
    }

    public static function fingerprintChanges(): array
    {
        return [[['recovery_email' => 'changed@example.test']], [['recovery_email_verified_at' => '2026-10-01 00:00:00']], [['account_code' => 'CR-9999']]];
    }

    public function test_department_and_role_policy_is_rechecked_on_every_step(): void
    {
        $staff = $this->staff('employee');
        $setup = app(StaffFirstLogin::class);
        $setup->start($session = $this->store(), $staff['account_code'], $staff['temporary_password']);
        $this->database->table('departments')->where('id', $staff['department'])->update(['status' => 'inactive']);
        $this->reject(fn () => $setup->current($session));
        $this->reject(fn () => $setup->start($this->store(), $staff['account_code'], $staff['temporary_password']));
    }

    public function test_non_system_role_and_hr_head_mismatch_are_rejected(): void
    {
        $staff = $this->staff();
        $setup = app(StaffFirstLogin::class);
        $role = $this->database->table('users')->where('id', $staff['id'])->value('current_role_id');
        $this->database->table('roles')->where('id', $role)->update(['is_system' => 0]);
        $this->reject(fn () => $setup->start($this->store(), $staff['account_code'], $staff['temporary_password']));
        $this->database->table('roles')->where('id', $role)->update(['is_system' => 1]);
        $this->database->table('departments')->where('id', $staff['department'])->update(['code' => 'HR']);
        $this->reject(fn () => $setup->start($this->store(), $staff['account_code'], $staff['temporary_password']));
    }

    public function test_proof_is_session_bound_and_expires_at_original_deadline(): void
    {
        $staff = $this->staff();
        $setup = app(StaffFirstLogin::class);
        $setup->start($session = $this->store(), $staff['account_code'], $staff['temporary_password']);
        $copy = $this->store();
        $copy->put('staff_first_login', $session->get('staff_first_login'));
        $this->reject(fn () => $setup->current($copy));
        $this->clock(1790800929);
        $this->assertSame($staff['id'], (int) $setup->current($session)->id);
        $this->clock(1790800930);
        $this->reject(fn () => $setup->current($session));
    }

    public function test_owner_and_unknown_credentials_cannot_start_staff_setup(): void
    {
        $this->reject(fn () => app(StaffFirstLogin::class)->start($this->store(), $this->credentials['account_code'], $this->password));
        $this->reject(fn () => app(StaffFirstLogin::class)->start($this->store(), 'CR-9999', 'not a credential'));
        $this->assertSame(0, (int) $this->database->table('users')->where('account_code', $this->credentials['account_code'])->value('failed_login_attempts'));
    }

    #[DataProvider('invalidPasswords')]
    public function test_password_policy_rejects_without_consuming_temporary_credential(string $candidate): void
    {
        $staff = $this->staff();
        $setup = app(StaffFirstLogin::class);
        $setup->start($session = $this->store(), $staff['account_code'], $staff['temporary_password']);
        $before = $setup->current($session)->password_hash;
        $this->reject(fn () => $setup->changePassword($session, $staff['temporary_password'], $candidate === 'REUSE' ? $staff['temporary_password'] : $candidate));
        $this->assertSame($before, $setup->current($session)->password_hash);
        $this->assertSame(1, (int) $setup->current($session)->must_change_password);
    }

    public static function invalidPasswords(): array
    {
        return [['REUSE'], ['short'], [str_repeat(' ', 20)]];
    }

    #[DataProvider('races')]
    public function test_external_password_check_cannot_bypass_expiry_or_security_change(string $race): void
    {
        $staff = $this->staff('employee');
        $setup = app(StaffFirstLogin::class);
        $setup->start($session = $this->store(), $staff['account_code'], $staff['temporary_password']);
        $before = $setup->current($session)->password_hash;
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['api.pwnedpasswords.com/*' => function () use ($staff, $race) {
            if ($race === 'expiry') {
                $this->clock(1790800930);
            } elseif ($race === 'email') {
                $this->database->table('users')->where('id', $staff['id'])->update(['recovery_email' => 'changed@example.test']);
            } else {
                $this->database->table('departments')->where('id', $staff['department'])->update(['status' => 'inactive']);
            }

            return Http::response(str_repeat('A', 35).':0');
        }]);
        $this->reject(fn () => $setup->changePassword($session, $staff['temporary_password'], 'Different long staff passphrase!'));
        $this->assertSame($before, $this->database->table('users')->where('id', $staff['id'])->value('password_hash'));
    }

    public static function races(): array
    {
        return [['expiry'], ['department'], ['email']];
    }

    public function test_password_check_unavailable_fails_closed_and_does_not_swap(): void
    {
        $staff = $this->staff();
        $setup = app(StaffFirstLogin::class);
        $setup->start($session = $this->store(), $staff['account_code'], $staff['temporary_password']);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['api.pwnedpasswords.com/*' => Http::response('', 503)]);
        $this->reject(fn () => $setup->changePassword($session, $staff['temporary_password'], 'Different long staff passphrase!'));
        $this->assertTrue(Hash::check($staff['temporary_password'], $setup->current($session)->password_hash));
    }
}
