<?php

namespace Tests\Feature;

use App\Identity\FirstOwnerCredentials;
use App\Identity\OwnerLogin;
use App\Identity\OwnerSessions;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\ActiveOwnerTestCase;

class OwnerLoginTest extends ActiveOwnerTestCase
{
    public function test_password_proof_cannot_authenticate_and_fresh_totp_issues_hashed_session(): void
    {
        $login = app(OwnerLogin::class);
        $login->start($this->session, $this->credentials['account_code'], $this->password);
        $this->assertFalse($this->session->has('owner_session'));
        $this->assertSame(0, $this->database->table('user_sessions')->count());
        $beforeId = $this->session->getId();
        $device = $this->device();
        $this->assertSame('authenticated', $login->complete($this->session, $this->code(1790800030), $device));
        $this->assertNotSame($beforeId, $this->session->getId());
        $this->assertFalse($this->session->has('owner_login'));
        $payload = $this->session->get('owner_session');
        $row = $this->database->table('user_sessions')->first();
        $key = app('encrypter')->getKey();
        $this->assertSame(hash_hmac('sha256', $payload['token'], hash_hmac('sha256', 'caesar:user-session:v1', $key, true)), $row->session_hash);
        $this->assertSame(hash_hmac('sha256', $device->deviceKey, hash_hmac('sha256', 'caesar:user-device:v1', $key, true)), $row->device_key_hash);
        $this->assertNotSame($payload['token'], $row->session_hash);
        $this->assertSame(43200, strtotime($row->absolute_expires_at.' UTC') - strtotime($row->created_at.' UTC'));
        $this->assertSame(3600, strtotime($row->idle_expires_at.' UTC') - strtotime($row->created_at.' UTC'));
        $this->assertSame((int) $row->user_id, (int) app(OwnerSessions::class)->current($this->session)->id);
        $audit = $this->database->table('audit_events')->where('event_type', 'user.logged_in')->sole();
        $this->assertSame((int) $row->user_id, (int) $audit->actor_user_id);
        $this->assertSame((int) $row->id, (int) $audit->subject_id);
        $this->assertNull($audit->department_id);
        $this->assertNull($audit->ip_address);
        $this->assertSame(['issued' => true, 'revoked' => false], json_decode($audit->after_json, true, flags: JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString($payload['token'], json_encode($audit));
    }

    public function test_fifth_bad_password_locks_and_records_only_one_anonymous_onset(): void
    {
        for ($attempt = 0; $attempt < 6; $attempt++) {
            $this->reject(fn () => app(OwnerLogin::class)->start($this->session, $this->credentials['account_code'], 'wrong-password'));
        }
        $owner = $this->database->table('users')->first();
        $this->assertSame(5, (int) $owner->failed_login_attempts);
        $this->assertSame(900, strtotime($owner->locked_until.' UTC') - 1790800030);
        $this->assertAnonymousLock('user.password_locked');
        $this->clock(1790800930);
        app(OwnerLogin::class)->start($this->session, $this->credentials['account_code'], $this->password);
        $this->assertSame(0, (int) $this->database->table('users')->value('failed_login_attempts'));
    }

    public function test_fifth_bad_totp_locks_and_sixth_cannot_change_counter(): void
    {
        app(OwnerLogin::class)->start($this->session, $this->credentials['account_code'], $this->password);
        for ($attempt = 0; $attempt < 6; $attempt++) {
            $this->reject(fn () => app(OwnerLogin::class)->complete($this->session, 'not-a-code', $this->device()));
        }
        $credential = $this->database->table('user_totp_credentials')->first();
        $this->assertSame(5, (int) $credential->failed_attempts);
        $this->assertSame(900, strtotime($credential->locked_until.' UTC') - 1790800030);
        $this->assertAnonymousLock('user.totp_locked');
        $this->assertSame(0, $this->database->table('user_sessions')->count());
    }

    private function assertAnonymousLock(string $event): void
    {
        $audit = $this->database->table('audit_events')->where('event_type', $event)->sole();
        foreach (['actor_user_id', 'actor_role_id', 'actor_department_id', 'department_id', 'ip_address', 'user_agent_summary'] as $column) {
            $this->assertNull($audit->$column);
        }
        $this->assertSame('user', $audit->subject_type);
        $this->assertSame((int) $this->database->table('users')->value('id'), (int) $audit->subject_id);
        $this->assertSame('failure', $audit->result);
        $this->assertSame(['locked' => false], json_decode($audit->before_json, true));
        $this->assertSame(['locked' => true], json_decode($audit->after_json, true));
    }

    public static function blockedStates(): array
    {
        return array_map(fn (string $state) => [$state], [
            'pending_first_login', 'suspended', 'terminated', 'wrong_role', 'non_system_role', 'bootstrap',
            'temporary', 'unchanged_password', 'email', 'no_totp', 'unconfirmed', 'unacknowledged', 'disabled', 'password_locked',
        ]);
    }

    #[DataProvider('blockedStates')]
    public function test_ineligible_account_cannot_obtain_password_proof(string $state): void
    {
        $users = $this->database->table('users');
        $totp = $this->database->table('user_totp_credentials');
        switch ($state) {
            case 'pending_first_login': case 'suspended': $users->update(['status' => $state]);
                break;
            case 'terminated': $users->update(['status' => 'terminated', 'password_hash' => null, 'recovery_email' => null, 'recovery_email_verified_at' => null]);
                break;
            case 'wrong_role': $this->database->table('roles')->update(['key' => 'employee']);
                break;
            case 'non_system_role': $this->database->table('roles')->update(['is_system' => 0]);
                break;
            case 'bootstrap': $this->database->table('owner_bootstrap')->update(['owner_user_id' => null, 'completed_at' => null]);
                break;
            case 'temporary': $users->update(['must_change_password' => 1, 'temporary_password_expires_at' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 1 HOUR')]);
                break;
            case 'unchanged_password': $users->update(['password_changed_at' => null]);
                break;
            case 'email': $users->update(['recovery_email_verified_at' => null]);
                break;
            case 'no_totp': $this->database->table('recovery_codes')->delete();
                $totp->delete();
                break;
            case 'unconfirmed': $totp->update(['confirmed_at' => null, 'last_used_timestep' => null, 'recovery_set_version' => 0, 'recovery_codes_acknowledged_at' => null, 'enrollment_expires_at' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 1 HOUR')]);
                break;
            case 'unacknowledged': $totp->update(['recovery_codes_acknowledged_at' => null]);
                break;
            case 'disabled': $totp->update(['disabled_at' => DB::raw('UTC_TIMESTAMP(6)')]);
                break;
            case 'password_locked': $users->update(['failed_login_attempts' => 5, 'locked_until' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 15 MINUTE')]);
                break;
        }
        $before = $users->first();
        $this->reject(fn () => app(OwnerLogin::class)->start($this->session, $this->credentials['account_code'], $this->password));
        $this->assertFalse($this->session->has('owner_login'));
        $this->assertEquals($before, $users->first());
        $this->assertSame(0, $this->database->table('user_sessions')->count());
    }

    public static function invalidProofs(): array
    {
        return [['expired'], ['swapped'], ['changed_password'], ['disabled_totp'], ['totp_locked'], ['choice_stage']];
    }

    #[DataProvider('invalidProofs')]
    public function test_proof_is_rechecked_before_totp_or_session_writes(string $state): void
    {
        app(OwnerLogin::class)->start($this->session, $this->credentials['account_code'], $this->password);
        switch ($state) {
            case 'expired': $this->clock(1790800330);
                break;
            case 'swapped': $this->session->setId(null);
                break;
            case 'changed_password': $this->database->table('users')->update(['password_hash' => Hash::make('another permanent password')]);
                break;
            case 'disabled_totp': $this->database->table('user_totp_credentials')->update(['disabled_at' => DB::raw('UTC_TIMESTAMP(6)')]);
                break;
            case 'totp_locked': $this->database->table('user_totp_credentials')->update(['failed_attempts' => 5, 'locked_until' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 15 MINUTE')]);
                break;
            case 'choice_stage': $proof = $this->session->get('owner_login');
                $proof['stage'] = 'choice';
                $this->session->put('owner_login', $proof);
                break;
        }
        $before = $this->database->table('user_totp_credentials')->first();
        $this->reject(fn () => app(OwnerLogin::class)->complete($this->session, $this->code(1790800030), $this->device()));
        $this->assertEquals($before, $this->database->table('user_totp_credentials')->first());
        $this->assertSame(0, $this->database->table('user_sessions')->count());
    }

    public function test_corrupt_secret_is_unavailable_without_bad_code_count(): void
    {
        $this->database->table('user_totp_credentials')->update(['secret_ciphertext' => 'corrupt']);
        app(OwnerLogin::class)->start($this->session, $this->credentials['account_code'], $this->password);
        $this->reject(fn () => app(OwnerLogin::class)->complete($this->session, '123456', $this->device()));
        $this->assertSame(0, (int) $this->database->table('user_totp_credentials')->value('failed_attempts'));
        $this->assertSame(0, $this->database->table('user_sessions')->count());
    }

    public function test_consumed_enrollment_code_is_not_a_login_code(): void
    {
        app(OwnerLogin::class)->start($this->session, $this->credentials['account_code'], $this->password);
        $this->reject(fn () => app(OwnerLogin::class)->complete($this->session, $this->code(1790800000), $this->device()));
        $this->assertSame(1, (int) $this->database->table('user_totp_credentials')->value('failed_attempts'));
    }

    public static function otpWindow(): array
    {
        return [[-2, false], [-1, true], [0, true], [1, true], [2, false]];
    }

    #[DataProvider('otpWindow')]
    public function test_login_window_and_replay_use_the_actual_matched_step(int $offset, bool $accepted): void
    {
        $this->clock(1790800090);
        $login = app(OwnerLogin::class);
        $login->start($this->session, $this->credentials['account_code'], $this->password);
        $code = $this->code(1790800090 + 30 * $offset);
        if (! $accepted) {
            $this->reject(fn () => $login->complete($this->session, $code, $this->device()));
            $this->assertSame(0, $this->database->table('user_sessions')->count());

            return;
        }
        $this->assertSame('authenticated', $login->complete($this->session, $code, $this->device()));
        $this->assertSame(intdiv(1790800090, 30) + $offset, (int) $this->database->table('user_totp_credentials')->value('last_used_timestep'));
        $other = $this->store();
        $login->start($other, $this->credentials['account_code'], $this->password);
        $this->reject(fn () => $login->complete($other, $code, $this->device()));
        $this->assertSame(1, $this->database->table('user_sessions')->count());
    }

    public function test_password_proof_is_valid_at_299_seconds(): void
    {
        $login = app(OwnerLogin::class);
        $login->start($this->session, $this->credentials['account_code'], $this->password);
        $this->clock(1790800329);
        $this->assertSame('authenticated', $login->complete($this->session, $this->code(1790800329), $this->device()));
    }

    public function test_unknown_account_has_no_counter_or_audit_and_no_proof(): void
    {
        $before = $this->database->table('users')->first();
        $this->reject(fn () => app(OwnerLogin::class)->start($this->session, 'OWN-9999', $this->password));
        $this->assertEquals($before, $this->database->table('users')->first());
        $this->assertSame(1, $this->database->table('audit_events')->count());
        $this->assertFalse($this->session->has('owner_login'));
    }

    public function test_cookie_session_configuration_is_refused(): void
    {
        config()->set('session.driver', 'cookie');
        $this->expectException(RuntimeException::class);
        app(OwnerLogin::class)->start($this->session, $this->credentials['account_code'], $this->password);
    }

    public function test_totp_lock_audit_failure_rolls_back_fifth_attempt(): void
    {
        $login = app(OwnerLogin::class);
        $login->start($this->session, $this->credentials['account_code'], $this->password);
        for ($attempt = 0; $attempt < 4; $attempt++) {
            $this->reject(fn () => $login->complete($this->session, 'bad', $this->device()));
        }
        $this->database->unprepared("CREATE TRIGGER crm_totp_lock_fail BEFORE INSERT ON audit_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected TOTP lock failure'");
        try {
            $this->expectException(QueryException::class);
            $login->complete($this->session, 'bad', $this->device());
        } finally {
            $this->database->statement('DROP TRIGGER crm_totp_lock_fail');
            $this->assertSame(4, (int) $this->database->table('user_totp_credentials')->value('failed_attempts'));
            $this->assertNull($this->database->table('user_totp_credentials')->value('locked_until'));
            $this->assertTrue($this->session->has('owner_login'));
        }
    }

    public static function failedWrites(): array
    {
        return [['user_sessions'], ['audit_events']];
    }

    #[DataProvider('failedWrites')]
    public function test_persistence_failure_rolls_back_totp_and_session_and_can_retry(string $table): void
    {
        app(OwnerLogin::class)->start($this->session, $this->credentials['account_code'], $this->password);
        $before = $this->database->table('user_totp_credentials')->first();
        $this->database->unprepared("CREATE TRIGGER crm_login_fail BEFORE INSERT ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected login failure'");
        try {
            try {
                app(OwnerLogin::class)->complete($this->session, $this->code(1790800030), $this->device());
                $this->fail('Persistence failure must propagate.');
            } catch (QueryException) {
                $this->assertEquals($before, $this->database->table('user_totp_credentials')->first());
                $this->assertSame(0, $this->database->table('user_sessions')->count());
                $this->assertSame(0, $this->database->table('audit_events')->where('event_type', 'user.logged_in')->count());
                $this->assertTrue($this->session->has('owner_login'));
            }
        } finally {
            $this->database->statement('DROP TRIGGER crm_login_fail');
        }
        $this->assertSame('authenticated', app(OwnerLogin::class)->complete($this->session, $this->code(1790800030), $this->device()));
    }

    public function test_password_lock_audit_failure_rolls_back_fifth_attempt(): void
    {
        for ($attempt = 0; $attempt < 4; $attempt++) {
            $this->reject(fn () => app(FirstOwnerCredentials::class)->verifyActive($this->credentials['account_code'], 'wrong'));
        }
        $this->database->unprepared("CREATE TRIGGER crm_lock_fail BEFORE INSERT ON audit_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected lock failure'");
        try {
            $this->expectException(QueryException::class);
            app(FirstOwnerCredentials::class)->verifyActive($this->credentials['account_code'], 'wrong');
        } finally {
            $this->database->statement('DROP TRIGGER crm_lock_fail');
            $this->assertSame(4, (int) $this->database->table('users')->value('failed_login_attempts'));
            $this->assertNull($this->database->table('users')->value('locked_until'));
        }
    }

    public function test_surrounding_transaction_is_refused_before_login_mutation(): void
    {
        $this->database->beginTransaction();
        try {
            $this->expectException(RuntimeException::class);
            app(OwnerLogin::class)->start($this->session, $this->credentials['account_code'], $this->password);
        } finally {
            $this->database->rollBack();
            $this->assertSame(0, $this->database->table('user_sessions')->count());
        }
    }
}
