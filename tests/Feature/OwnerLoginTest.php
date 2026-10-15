<?php

namespace Tests\Feature;

use App\Identity\FirstOwnerCredentials;
use App\Identity\OwnerLogin;
use App\Identity\OwnerSessions;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\ActiveOwnerTestCase;

// D-245 retired the TOTP stage cases (window/replay/corrupt secret/TOTP lock); password, lock, session and race cases remain.
class OwnerLoginTest extends ActiveOwnerTestCase
{
    public function test_password_alone_issues_hashed_session_without_authenticator_material(): void
    {
        $this->assertSame(0, $this->database->table('user_totp_credentials')->count());
        $beforeId = $this->session->getId();
        $device = $this->device();
        $this->assertSame('authenticated', app(OwnerLogin::class)->start($this->session, $this->credentials['account_code'], $this->password, $device));
        $this->assertNotSame($beforeId, $this->session->getId());
        $this->assertFalse($this->session->has('owner_login'));
        $payload = $this->session->get('owner_session');
        $row = $this->database->table('user_sessions')->sole();
        $key = app('encrypter')->getKey();
        $this->assertSame(hash_hmac('sha256', $payload['token'], hash_hmac('sha256', 'caesar:user-session:v1', $key, true)), $row->session_hash);
        $this->assertSame(hash_hmac('sha256', $device->deviceKey, hash_hmac('sha256', 'caesar:user-device:v1', $key, true)), $row->device_key_hash);
        $this->assertSame(43200, strtotime($row->absolute_expires_at.' UTC') - strtotime($row->created_at.' UTC'));
        $this->assertSame(3600, strtotime($row->idle_expires_at.' UTC') - strtotime($row->created_at.' UTC'));
        $this->assertSame((int) $row->user_id, (int) app(OwnerSessions::class)->current($this->session)->id);
        $audit = $this->database->table('audit_events')->where('event_type', 'user.logged_in')->sole();
        $this->assertSame((int) $row->user_id, (int) $audit->actor_user_id);
        $this->assertSame((int) $row->id, (int) $audit->subject_id);
        $this->assertNull($audit->department_id);
        $this->assertSame(['issued' => true, 'revoked' => false], json_decode($audit->after_json, true, flags: JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString($payload['token'], json_encode($audit));
        $this->assertSame(0, $this->database->table('user_totp_credentials')->count());
    }

    public function test_historical_authenticator_rows_are_ignored_and_never_mutated(): void
    {
        $ownerId = (int) $this->database->table('users')->value('id');
        // Deliberate non-production fixture shaped like pre-D-245 enrollment data.
        $this->database->table('user_totp_credentials')->insert([
            'user_id' => $ownerId, 'secret_ciphertext' => Crypt::encryptString(str_repeat('A', 32)),
            'confirmed_at' => DB::raw('UTC_TIMESTAMP(6)'), 'last_used_timestep' => 1, 'failed_attempts' => 5,
            'locked_until' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 15 MINUTE'), 'recovery_set_version' => 1,
            'disabled_at' => DB::raw('UTC_TIMESTAMP(6)'), 'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
        $this->database->table('recovery_codes')->insert([
            'user_id' => $ownerId, 'set_version' => 1, 'code_hash' => hash('sha256', 'historical-fixture'), 'created_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
        $credential = $this->database->table('user_totp_credentials')->sole();
        $codes = $this->database->table('recovery_codes')->get()->all();
        $this->assertSame('authenticated', $this->login($this->session, 1790800030));
        $this->assertSame($ownerId, (int) app(OwnerSessions::class)->current($this->session)->id);
        $this->assertEquals($credential, $this->database->table('user_totp_credentials')->sole());
        $this->assertEquals($codes, $this->database->table('recovery_codes')->get()->all());
    }

    public function test_fifth_bad_password_locks_and_records_only_one_anonymous_onset(): void
    {
        for ($attempt = 0; $attempt < 6; $attempt++) {
            $this->reject(fn () => app(OwnerLogin::class)->start($this->session, $this->credentials['account_code'], 'wrong-password', $this->device()));
        }
        $owner = $this->database->table('users')->first();
        $this->assertSame(5, (int) $owner->failed_login_attempts);
        $this->assertSame(900, strtotime($owner->locked_until.' UTC') - 1790800030);
        $this->assertSame(0, $this->database->table('user_sessions')->count());
        $audit = $this->database->table('audit_events')->where('event_type', 'user.password_locked')->sole();
        foreach (['actor_user_id', 'actor_role_id', 'actor_department_id', 'department_id', 'ip_address', 'user_agent_summary'] as $column) {
            $this->assertNull($audit->$column);
        }
        $this->assertSame('user', $audit->subject_type);
        $this->assertSame((int) $owner->id, (int) $audit->subject_id);
        $this->assertSame('failure', $audit->result);
        $this->assertSame(['locked' => false], json_decode($audit->before_json, true));
        $this->assertSame(['locked' => true], json_decode($audit->after_json, true));
        $this->reject(fn () => $this->login($this->store(), 1790800929));
        $this->assertSame('authenticated', $this->login($this->session, 1790800930));
        $this->assertSame(0, (int) $this->database->table('users')->value('failed_login_attempts'));
    }

    public static function blockedStates(): array
    {
        return array_map(fn (string $state) => [$state], [
            'pending_first_login', 'suspended', 'terminated', 'wrong_role', 'non_system_role', 'bootstrap',
            'temporary', 'unchanged_password', 'email', 'password_locked',
        ]);
    }

    #[DataProvider('blockedStates')]
    public function test_ineligible_account_cannot_obtain_session_or_choice_proof(string $state): void
    {
        $users = $this->database->table('users');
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
            case 'password_locked': $users->update(['failed_login_attempts' => 5, 'locked_until' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 15 MINUTE')]);
                break;
        }
        $before = $users->first();
        try {
            app(OwnerLogin::class)->start($this->session, $this->credentials['account_code'], $this->password, $this->device());
            $this->fail('Ineligible Owner login must be rejected.');
        } catch (ValidationException $error) {
            $this->assertSame(['credentials' => [__('credentials.rejected')]], $error->errors());
        }
        $this->assertFalse($this->session->has('owner_login'));
        $this->assertFalse($this->session->has('owner_session'));
        $this->assertEquals($before, $users->first());
        $this->assertSame(0, $this->database->table('user_sessions')->count());
    }

    public function test_security_change_after_password_check_rejects_before_session_issue(): void
    {
        $changed = false;
        DB::listen(function (QueryExecuted $query) use (&$changed): void {
            if (! $changed && str_contains($query->sql, 'from `users`') && str_contains($query->sql, 'for update')) {
                $changed = true;
                $this->database->table('users')->update(['recovery_email' => 'changed@example.test']);
            }
        });
        $this->reject(fn () => app(OwnerLogin::class)->start($this->session, $this->credentials['account_code'], $this->password, $this->device()));
        $this->assertTrue($changed);
        $this->assertSame(0, $this->database->table('user_sessions')->count());
        $this->assertSame(0, $this->database->table('audit_events')->where('event_type', 'user.logged_in')->count());
        $this->assertFalse($this->session->has('owner_session'));
    }

    public function test_unknown_account_has_no_counter_or_audit_and_no_proof(): void
    {
        $before = $this->database->table('users')->first();
        $this->reject(fn () => app(OwnerLogin::class)->start($this->session, 'OWN-9999', $this->password, $this->device()));
        $this->assertEquals($before, $this->database->table('users')->first());
        $this->assertSame(1, $this->database->table('audit_events')->count());
        $this->assertFalse($this->session->has('owner_login'));
    }

    public function test_cookie_session_configuration_is_refused(): void
    {
        config()->set('session.driver', 'cookie');
        $this->expectException(RuntimeException::class);
        app(OwnerLogin::class)->start($this->session, $this->credentials['account_code'], $this->password, $this->device());
    }

    public static function failedWrites(): array
    {
        return [['user_sessions'], ['audit_events']];
    }

    #[DataProvider('failedWrites')]
    public function test_persistence_failure_issues_nothing_and_can_retry(string $table): void
    {
        $this->database->unprepared("CREATE TRIGGER crm_login_fail BEFORE INSERT ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected login failure'");
        try {
            try {
                app(OwnerLogin::class)->start($this->session, $this->credentials['account_code'], $this->password, $this->device());
                $this->fail('Persistence failure must propagate.');
            } catch (QueryException) {
                $this->assertSame(0, $this->database->table('user_sessions')->count());
                $this->assertSame(0, $this->database->table('audit_events')->where('event_type', 'user.logged_in')->count());
                $this->assertFalse($this->session->has('owner_session'));
            }
        } finally {
            $this->database->statement('DROP TRIGGER crm_login_fail');
        }
        $this->assertSame('authenticated', $this->login($this->session, 1790800030));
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
            app(OwnerLogin::class)->start($this->session, $this->credentials['account_code'], $this->password, $this->device());
        } finally {
            $this->database->rollBack();
            $this->assertSame(0, $this->database->table('user_sessions')->count());
        }
    }
}
