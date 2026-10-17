<?php

namespace Tests\Feature;

use App\Identity\OwnerSessions;
use App\Identity\StaffActivation;
use App\Identity\StaffFirstLogin;
use App\Identity\StaffLogin;
use App\Identity\StaffSessions;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\StaffSetupTestCase;

class StaffSessionsTest extends StaffSetupTestCase
{
    private function activated(string $role = 'department_head'): void
    {
        $this->prepareStaff($role);
        $this->database->table('users')->where('id', $this->staff['id'])->update(['recovery_email_verified_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        app(StaffFirstLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD);
        app(StaffActivation::class)->activate($this->staffSession);
    }

    private function signIn(): void
    {
        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
    }

    public function test_no_totp_normal_login_is_isolated_and_owner_enable_does_not_invalidate_head(): void
    {
        $this->activated();
        $oldId = $this->staffSession->getId();
        $this->signIn();
        $this->assertNotSame($oldId, $this->staffSession->getId());
        $this->assertFalse($this->staffSession->has('staff_first_login'));
        $this->assertFalse($this->staffSession->has('owner_session'));
        $sessions = app(StaffSessions::class);
        $this->assertSame($this->staff['id'], (int) $sessions->current($this->staffSession)->id);
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['status' => 'active']);
        $this->assertSame($this->staff['id'], (int) $sessions->current($this->staffSession)->id);
        $this->assertCount(1, $sessions->listOwn($this->staffSession));
        $this->assertSame(3600, $sessions->status($this->staffSession)['idle_seconds']);
        $payload = $this->staffSession->get('staff_session');
        $this->assertStringNotContainsString(self::PASSWORD, json_encode($this->staffSession->all()));
        $row = $this->database->table('user_sessions')->where('id', $payload['user_session_id'])->first();
        $this->assertNotSame($payload['token'], $row->session_hash);
        $forged = $this->store();
        $forged->put('owner_session', $payload);
        $this->reject(fn () => app(OwnerSessions::class)->current($forged));
        $this->reject(fn () => $sessions->current($this->session));
        $this->assertSame(0, $this->database->table('user_totp_credentials')->where('user_id', $this->staff['id'])->count());
    }

    public function test_third_device_requires_choice_then_relogin_and_cannot_revoke_other_users(): void
    {
        $this->activated();
        $this->signIn();
        $second = $this->store();
        $login = app(StaffLogin::class);
        $this->assertSame('authenticated', $login->start($second, $this->staff['account_code'], self::PASSWORD, $this->device()));
        $third = $this->store();
        $this->assertSame('choice', $login->start($third, $this->staff['account_code'], self::PASSWORD, $this->device()));
        $this->assertFalse($third->has('staff_session'));
        $this->assertCount(2, $login->choices($third));
        $this->reject(fn () => $login->revokeForChoice($third, $this->session->get('owner_session')['user_session_id']));
        $this->assertCount(2, $login->choices($third));
        $login->revokeForChoice($third, $second->get('staff_session')['user_session_id']);
        $this->assertFalse($third->has('staff_login'));
        $this->assertSame('authenticated', $login->start($third, $this->staff['account_code'], self::PASSWORD, $this->device()));
        $this->reject(fn () => app(StaffSessions::class)->current($second));
        app(StaffSessions::class)->revokeAll($this->staffSession);
        $this->reject(fn () => app(StaffSessions::class)->current($third));
        $this->assertFalse($this->staffSession->has('staff_session'));
    }

    public static function staleCases(): array
    {
        return [['idle'], ['absolute'], ['password'], ['role'], ['department'], ['email'], ['suspended'], ['stamp']];
    }

    #[DataProvider('staleCases')]
    public function test_stale_or_changed_sessions_are_denied(string $case): void
    {
        $this->activated();
        $this->signIn();
        $users = $this->database->table('users')->where('id', $this->staff['id']);
        switch ($case) {
            case 'idle': $this->clock(1790803630);
                break;
            case 'absolute':
                for ($elapsed = 3500; $elapsed < 43200; $elapsed += 3500) {
                    $this->clock(1790800030 + $elapsed);
                    app(StaffSessions::class)->touch($this->staffSession);
                }
                $this->clock(1790843230);
                break;
            case 'password': $users->update(['password_hash' => Hash::make('A different permanent staff password')]);
                break;
            case 'role': $users->update(['current_role_id' => $this->database->table('roles')->where('key', 'owner')->value('id')]);
                break;
            case 'department': $users->update(['current_department_id' => null]);
                break;
            case 'email': $users->update(['recovery_email_verified_at' => null]);
                break;
            case 'suspended': $users->update(['status' => 'suspended']);
                break;
            case 'stamp': $this->staffSession->put('staff_session.stamp', str_repeat('0', 64));
                break;
        }
        $this->reject(fn () => app(StaffSessions::class)->current($this->staffSession));
        $this->assertFalse($this->staffSession->has('staff_session'));
    }

    public function test_employee_loses_access_when_department_disabled_and_logout_is_audited(): void
    {
        $this->activated('employee');
        $this->signIn();
        app(StaffSessions::class)->touch($this->staffSession);
        app(StaffSessions::class)->logout($this->staffSession);
        $this->assertSame(1, $this->database->table('audit_events')->where('event_type', 'user.logged_out')->where('actor_user_id', $this->staff['id'])->count());
        $this->signIn();
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['status' => 'inactive']);
        $this->reject(fn () => app(StaffSessions::class)->current($this->staffSession));
        $this->reject(fn () => app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
    }

    public function test_idle_expiring_during_session_lock_cannot_be_refreshed(): void
    {
        $this->activated();
        $this->signIn();
        $before = $this->database->table('user_sessions')->where('user_id', $this->staff['id'])->first();
        $atLock = true;
        DB::listen(function (QueryExecuted $query) use (&$atLock): void {
            if ($atLock && str_contains($query->sql, 'user_sessions') && str_contains($query->sql, 'for update')) {
                $atLock = false;
                $this->clock(1790803630);
            }
        });
        $this->reject(fn () => app(StaffSessions::class)->touch($this->staffSession));
        $this->assertFalse($atLock);
        $this->assertFalse($this->staffSession->has('staff_session'));
        $this->assertEquals($before, $this->database->table('user_sessions')->where('user_id', $this->staff['id'])->first());
    }
}
