<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\StaffSetupTestCase;

/** D-244 over real HTTP: one form, server-side role/status dispatch, no client-selected role or URL-scoped role. */
class UnifiedLoginHttpTest extends StaffSetupTestCase
{
    private const SESSION_KEYS = ['owner_session', 'staff_session', 'owner_login', 'staff_login', 'first_owner_onboarding', 'staff_first_login'];

    private function staffCredentials(array $extra = []): array
    {
        return ['account_code' => $this->staff['account_code'], 'password' => self::PASSWORD] + $extra;
    }

    private function ownerCredentials(array $extra = []): array
    {
        return ['account_code' => $this->credentials['account_code'], 'password' => $this->password] + $extra;
    }

    private function activateStaff(): void
    {
        $this->database->table('users')->where('id', $this->staff['id'])
            ->update(['status' => 'active', 'recovery_email_verified_at' => DB::raw('UTC_TIMESTAMP(6)')]);
    }

    private function begin(): void
    {
        $this->enableHttp();
        $this->httpRequest('/login')->assertOk();
    }

    public static function staffAccounts(): array
    {
        return [
            'pending employee' => ['employee', false, 'staff-first-login.step', null],
            'active employee in active department' => ['employee', true, 'staff.home', 'visa_request_ui.new_request'],
            'pending department head' => ['department_head', false, 'staff-first-login.step', null],
            'active head of inactive department' => ['department_head', true, 'staff.home', 'staff.waiting_title'],
            'pending HR' => ['hr', false, 'staff-first-login.step', null],
            'active HR of inactive HR department' => ['hr', true, 'staff.home', 'staff.waiting_title'],
        ];
    }

    #[DataProvider('staffAccounts')]
    public function test_server_dispatches_each_staff_role_by_stored_status(string $role, bool $active, string $destination, ?string $state): void
    {
        $this->prepareStaff($role);
        if ($active) {
            $this->activateStaff();
        }
        $this->begin();
        $this->httpRequest('/login', $this->staffCredentials())->assertRedirect(route($destination, ['lang' => 'ar']));
        $this->httpRequest('/owner')->assertRedirect(route('login', ['lang' => 'ar']));
        $sessions = $this->database->table('user_sessions')->where('user_id', $this->staff['id']);
        if ($active) {
            $home = $this->httpRequest('/staff')->assertOk()->assertSee(trans($state, [], 'ar'));
            if ($role === 'employee') {
                // S11 replaces the permanent ready banner with the employee's actual primary action.
                $home->assertSee('href="'.route('staff.visa-requests.create', ['lang' => 'ar']).'"', false)
                    ->assertDontSee(trans('staff.ready_title', [], 'ar'));
            }
            $this->assertSame(1, $sessions->count());

            return;
        }
        $this->assertTrue(session()->has('staff_first_login'));
        $this->httpRequest('/staff')->assertRedirect(route('login', ['lang' => 'ar']));
        $this->assertSame(0, $sessions->count());
    }

    public static function injectedRoleFields(): array
    {
        return [
            'role name' => [['role' => 'owner']], 'role array' => [['role' => ['owner', 'hr']]],
            'role ids' => [['current_role_id' => '1', 'role_id' => '1', 'user_id' => '1']],
            'redirect targets' => [['redirect' => '/owner', 'intended' => '/owner', 'destination' => 'owner']],
            'stage' => [['stage' => 'owner', 'result' => 'owner']],
        ];
    }

    #[DataProvider('injectedRoleFields')]
    public function test_role_fields_in_input_never_change_dispatch_or_switch_an_existing_role(array $extra): void
    {
        $this->prepareStaff();
        $this->activateStaff();
        $this->begin();
        $this->httpRequest('/login', $this->staffCredentials($extra))->assertRedirect(route('staff.home', ['lang' => 'ar']));
        $this->assertFalse(session()->has('owner_session'));
        $this->httpRequest('/owner')->assertRedirect(route('login', ['lang' => 'ar']));
        $staff = session('staff_session');
        $this->httpRequest('/login')->assertRedirect(route('staff.home', ['lang' => 'ar']));
        $this->httpRequest('/login', $this->ownerCredentials($extra))->assertRedirect(route('staff.home', ['lang' => 'ar']));
        $this->assertSame($staff, session('staff_session'));
        $this->httpRequest('/staff/logout', [])->assertRedirect(route('login', ['lang' => 'ar']));
        $this->httpRequest('/login', $this->ownerCredentials(['role' => 'department_head'] + $extra))->assertRedirect(route('owner.home', ['lang' => 'ar']));
        $this->assertFalse(session()->has('staff_session'));
        $this->httpRequest('/staff')->assertRedirect(route('login', ['lang' => 'ar']));
    }

    public static function legacyAliases(): array
    {
        return [['/staff/login'], ['/staff/first-login'], ['/onboarding/login']];
    }

    #[DataProvider('legacyAliases')]
    public function test_legacy_post_aliases_use_the_same_role_neutral_dispatch(string $path): void
    {
        $this->prepareStaff();
        $this->begin();
        $this->httpRequest($path.'?lang=en', $this->ownerCredentials())->assertRedirect(route('owner.home', ['lang' => 'en']));
        $this->httpRequest('/owner/logout', [])->assertRedirect(route('login', ['lang' => 'ar']));
        $this->httpRequest($path.'?lang=en', $this->staffCredentials())->assertRedirect(route('staff-first-login.step', ['lang' => 'en']));
        $this->assertFalse(session()->has('owner_session'));
    }

    public static function rejectedAttempts(): array
    {
        return [['unknown'], ['wrong'], ['suspended'], ['terminated'], ['expired_temporary']];
    }

    #[DataProvider('rejectedAttempts')]
    public function test_every_rejection_returns_the_same_generic_error_and_no_role_state(string $state): void
    {
        $this->prepareStaff();
        $staff = $this->database->table('users')->where('id', $this->staff['id']);
        $credentials = $this->staffCredentials();
        match ($state) {
            'unknown' => $credentials['account_code'] = 'CR-9999',
            'wrong' => $credentials['password'] = 'wrong staff password',
            'suspended' => $staff->update(['status' => 'suspended']),
            'terminated' => $staff->update(['status' => 'terminated', 'password_hash' => null, 'recovery_email' => null, 'recovery_email_verified_at' => null]),
            'expired_temporary' => $staff->update(['must_change_password' => 1, 'temporary_password_expires_at' => DB::raw('UTC_TIMESTAMP(6) - INTERVAL 1 SECOND')]),
        };
        $this->begin();
        $this->httpRequest('/login', $credentials + ['remember' => '1'])->assertRedirect(route('login', ['lang' => 'ar']))
            ->assertSessionHasErrors(['credentials' => trans('credentials.rejected', [], 'ar')])->assertCookieMissing('caesar_account_code');
        $this->assertSame(['credentials'], array_keys(session('errors')->getBag('default')->messages()));
        foreach (self::SESSION_KEYS as $key) {
            $this->assertFalse(session()->has($key), $key);
        }
        $this->assertFalse(session()->has('_old_input'));
        $this->assertSame(0, $this->database->table('user_sessions')->where('user_id', $this->staff['id'])->count());
    }
}
