<?php

namespace Tests\Feature;

use App\Identity\StaffActivation;
use App\Identity\StaffFirstLogin;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\StaffSetupTestCase;

class StaffActivationTest extends StaffSetupTestCase
{
    private function prepared(): void
    {
        $this->prepareStaff();
        $this->database->table('users')->where('id', $this->staff['id'])->update(['recovery_email_verified_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        app(StaffFirstLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD);
    }

    public function test_prepared_head_activates_once_without_totp_or_operational_session(): void
    {
        $this->prepared();
        app(StaffActivation::class)->activate($this->staffSession);
        $this->assertSame('active', $this->database->table('users')->where('id', $this->staff['id'])->value('status'));
        $this->assertSame('inactive', $this->database->table('departments')->where('id', $this->staff['department'])->value('status'));
        $this->assertFalse($this->staffSession->has('staff_first_login'));
        $history = $this->database->table('user_status_changes')->where('user_id', $this->staff['id'])->get();
        $this->assertCount(1, $history);
        $this->assertSame('active', $history[0]->to_status);
        $audit = $this->database->table('audit_events')->where('event_type', 'user.activated')->where('subject_id', $this->staff['id'])->get();
        $this->assertCount(1, $audit);
        $this->assertSame($this->staff['department'], (int) $audit[0]->department_id);
        foreach (['user_sessions', 'user_totp_credentials', 'recovery_codes'] as $table) {
            $this->assertSame(0, $this->database->table($table)->where('user_id', $this->staff['id'])->count());
        }
        $this->reject(fn () => app(StaffActivation::class)->activate($this->staffSession));
        $this->assertSame(1, $this->database->table('user_status_changes')->where('user_id', $this->staff['id'])->count());
    }

    public static function invalidPrepared(): array
    {
        return [['unverified'], ['password'], ['expired'], ['stamp'], ['locked'], ['suspended'], ['department']];
    }

    #[DataProvider('invalidPrepared')]
    public function test_invalid_or_changed_setup_cannot_activate(string $case): void
    {
        $this->prepared();
        match ($case) {
            'unverified' => $this->database->table('users')->where('id', $this->staff['id'])->update(['recovery_email_verified_at' => null]),
            'password' => $this->database->table('users')->where('id', $this->staff['id'])->update(['must_change_password' => 1, 'temporary_password_expires_at' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 1 HOUR')]),
            'expired' => $this->clock(1790800930),
            'stamp' => $this->staffSession->put('staff_first_login.stamp', str_repeat('0', 64)),
            'locked' => $this->database->table('users')->where('id', $this->staff['id'])->update(['locked_until' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 15 MINUTE')]),
            'suspended' => $this->database->table('users')->where('id', $this->staff['id'])->update(['status' => 'suspended']),
            'department' => $this->database->table('users')->where('id', $this->staff['id'])->update(['current_department_id' => null]),
        };
        $this->reject(fn () => app(StaffActivation::class)->activate($this->staffSession));
        $this->assertSame(0, $this->database->table('user_status_changes')->where('user_id', $this->staff['id'])->count());
        $this->assertSame(0, $this->database->table('audit_events')->where('event_type', 'user.activated')->where('subject_id', $this->staff['id'])->count());
    }

    public function test_history_failure_rolls_back_activation_and_preserves_retry_proof(): void
    {
        $this->prepared();
        $this->database->unprepared("CREATE TRIGGER crm_staff_activation_fail BEFORE INSERT ON user_status_changes FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'test activation failure'");
        try {
            try {
                app(StaffActivation::class)->activate($this->staffSession);
                $this->fail('Activation must propagate persistence failure.');
            } catch (QueryException) {
                $this->assertSame('pending_first_login', $this->database->table('users')->where('id', $this->staff['id'])->value('status'));
                $this->assertTrue($this->staffSession->has('staff_first_login'));
            }
        } finally {
            $this->database->statement('DROP TRIGGER crm_staff_activation_fail');
        }
        app(StaffActivation::class)->activate($this->staffSession);
        $this->assertSame('active', $this->database->table('users')->where('id', $this->staff['id'])->value('status'));
    }
}
