<?php

namespace Tests\Feature;

use App\Identity\AccountLogin;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\StaffSetupTestCase;

/** D-244 unified sign-in: the stored role/status picks the existing service; input never chooses a role. */
class AccountLoginTest extends StaffSetupTestCase
{
    private const SESSION_KEYS = ['owner_session', 'staff_session', 'owner_login', 'staff_login', 'first_owner_onboarding', 'staff_first_login'];

    private function start(Store $browser, string $code, string $password): string
    {
        return app(AccountLogin::class)->start($browser, $code, $password, $this->device());
    }

    private function activateStaff(): void
    {
        $this->database->table('users')->where('id', $this->staff['id'])
            ->update(['status' => 'active', 'recovery_email_verified_at' => DB::raw('UTC_TIMESTAMP(6)')]);
    }

    private function assertOnlySessionKey(Store $browser, ?string $expected): void
    {
        foreach (self::SESSION_KEYS as $key) {
            $this->assertSame($key === $expected, $browser->has($key), $key);
        }
    }

    public function test_active_owner_gets_only_an_owner_session(): void
    {
        $browser = $this->store();
        $this->assertSame('owner', $this->start($browser, $this->credentials['account_code'], $this->password));
        $this->assertOnlySessionKey($browser, 'owner_session');
        $this->assertSame(1, $this->database->table('user_sessions')->count());
    }

    public function test_pending_owner_gets_only_restricted_setup(): void
    {
        $this->database->table('users')->update(['status' => 'pending_first_login']);
        $browser = $this->store();
        $this->assertSame('owner_setup', $this->start($browser, $this->credentials['account_code'], $this->password));
        $this->assertOnlySessionKey($browser, 'first_owner_onboarding');
        $this->assertSame(0, $this->database->table('user_sessions')->count());
    }

    public function test_pending_staff_gets_only_restricted_setup(): void
    {
        $this->prepareStaff();
        $sessions = $this->database->table('user_sessions')->count();
        $browser = $this->store();
        $this->assertSame('staff_setup', $this->start($browser, $this->staff['account_code'], self::PASSWORD));
        $this->assertOnlySessionKey($browser, 'staff_first_login');
        $this->assertSame($sessions, $this->database->table('user_sessions')->count());
    }

    public function test_active_staff_gets_only_a_staff_session_and_replaces_an_owner_binding(): void
    {
        $this->prepareStaff();
        $this->activateStaff();
        $this->assertSame('staff', $this->start($this->session, $this->staff['account_code'], self::PASSWORD));
        $this->assertOnlySessionKey($this->session, 'staff_session');
        $this->assertSame(1, $this->database->table('user_sessions')->where('user_id', $this->staff['id'])->count());
    }

    public function test_owner_and_staff_device_caps_return_choice_without_session_or_eviction(): void
    {
        $this->prepareStaff();
        $this->activateStaff();
        $this->assertSame('owner', $this->start($this->store(), $this->credentials['account_code'], $this->password));
        $this->assertSame('staff', $this->start($this->store(), $this->staff['account_code'], self::PASSWORD));
        $this->assertSame('staff', $this->start($this->store(), $this->staff['account_code'], self::PASSWORD));
        $before = $this->database->table('user_sessions')->orderBy('id')->get()->all();
        $owner = $this->store();
        $this->assertSame('owner_choice', $this->start($owner, $this->credentials['account_code'], $this->password));
        $this->assertOnlySessionKey($owner, 'owner_login');
        $staff = $this->store();
        $this->assertSame('staff_choice', $this->start($staff, $this->staff['account_code'], self::PASSWORD));
        $this->assertOnlySessionKey($staff, 'staff_login');
        $this->assertEquals($before, $this->database->table('user_sessions')->orderBy('id')->get()->all());
    }

    public static function rejectedAttempts(): array
    {
        // [state, counts a failure on the stored account]
        return [
            'unknown code' => ['unknown', false], 'owner wrong password' => ['owner_wrong', true],
            'active staff wrong password' => ['staff_wrong', true], 'pending staff wrong password' => ['pending_wrong', true],
            'suspended staff' => ['suspended', false], 'terminated staff' => ['terminated', false],
            'locked staff' => ['locked', false], 'expired temporary password' => ['expired_temporary', false],
            'suspended owner' => ['suspended_owner', false], 'non-system staff role' => ['non_system', false],
        ];
    }

    #[DataProvider('rejectedAttempts')]
    public function test_every_rejection_is_the_same_generic_response_without_session(string $state, bool $counted): void
    {
        $this->prepareStaff();
        $staff = $this->database->table('users')->where('id', $this->staff['id']);
        $owner = $this->database->table('users')->where('id', '<>', $this->staff['id']);
        $code = $this->staff['account_code'];
        $password = self::PASSWORD;
        $subject = $this->staff['id'];
        if (in_array($state, ['staff_wrong', 'suspended', 'locked', 'non_system'], true)) {
            $this->activateStaff();
        }
        if (in_array($state, ['owner_wrong', 'suspended_owner'], true)) {
            $code = $this->credentials['account_code'];
            $password = $this->password;
            $subject = (int) $owner->value('id');
        }
        switch ($state) {
            case 'unknown': $code = 'CR-9999';
                break;
            case 'owner_wrong': case 'staff_wrong': case 'pending_wrong': $password = 'wrong password';
                break;
            case 'suspended': $staff->update(['status' => 'suspended']);
                break;
            case 'terminated': $staff->update(['status' => 'terminated', 'password_hash' => null, 'recovery_email' => null, 'recovery_email_verified_at' => null]);
                break;
            case 'locked': $staff->update(['failed_login_attempts' => 5, 'locked_until' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 15 MINUTE')]);
                break;
            case 'expired_temporary': $staff->update(['must_change_password' => 1, 'temporary_password_expires_at' => DB::raw('UTC_TIMESTAMP(6) - INTERVAL 1 SECOND')]);
                break;
            case 'suspended_owner': $owner->update(['status' => 'suspended']);
                break;
            case 'non_system': $this->database->table('roles')->where('key', 'department_head')->update(['is_system' => 0]);
                break;
        }
        $sessions = $this->database->table('user_sessions')->orderBy('id')->get()->all();
        $accountBefore = $this->database->table('users')->where('id', $subject)->first();
        $browser = $this->store();
        try {
            $this->start($browser, $code, $password);
            $this->fail('The attempt must be rejected.');
        } catch (ValidationException $error) {
            $this->assertSame(['credentials' => [__('credentials.rejected')]], $error->errors());
        }
        $this->assertOnlySessionKey($browser, null);
        $this->assertEquals($sessions, $this->database->table('user_sessions')->orderBy('id')->get()->all());
        $accountAfter = $this->database->table('users')->where('id', $subject)->first();
        if ($counted) {
            $this->assertSame((int) $accountBefore->failed_login_attempts + 1, (int) $accountAfter->failed_login_attempts);
        } else {
            $this->assertEquals($accountBefore, $accountAfter);
        }
    }

    public function test_stale_classification_fails_inside_the_selected_service(): void
    {
        $this->prepareStaff();
        $this->activateStaff();
        $changed = false;
        DB::listen(function (QueryExecuted $query) use (&$changed): void {
            if (! $changed && str_contains($query->sql, 'inner join `roles`') && in_array($this->staff['account_code'], $query->bindings, true)) {
                $changed = true;
                $this->database->table('users')->where('id', $this->staff['id'])->update(['status' => 'suspended']);
            }
        });
        $sessions = $this->database->table('user_sessions')->count();
        $browser = $this->store();
        try {
            $this->start($browser, $this->staff['account_code'], self::PASSWORD);
            $this->fail('A stale classification must not authenticate.');
        } catch (ValidationException $error) {
            $this->assertSame(['credentials' => [__('credentials.rejected')]], $error->errors());
        }
        $this->assertTrue($changed);
        $this->assertOnlySessionKey($browser, null);
        $this->assertSame($sessions, $this->database->table('user_sessions')->count());
    }

    public function test_surrounding_transaction_is_refused_before_any_lookup(): void
    {
        $this->database->beginTransaction();
        try {
            $this->expectException(RuntimeException::class);
            $this->start($this->store(), $this->credentials['account_code'], $this->password);
        } finally {
            $this->database->rollBack();
            $this->assertSame(0, $this->database->table('user_sessions')->count());
        }
    }
}
