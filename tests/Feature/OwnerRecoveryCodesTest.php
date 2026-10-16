<?php

namespace Tests\Feature;

use App\Identity\OwnerRecoveryCodes;
use App\Identity\OwnerSessions;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use ReflectionMethod;
use ReflectionParameter;
use Symfony\Component\Process\Process;
use Tests\Support\StaffSetupTestCase;

class OwnerRecoveryCodesTest extends StaffSetupTestCase
{
    public function test_issues_ten_unique_codes_once_and_persists_only_hashes(): void
    {
        $this->login($this->session, 1790800030);
        $sessionRows = $this->database->table('user_sessions')->get()->all();
        $password = $this->database->table('users')->value('password_hash');
        $issued = app(OwnerRecoveryCodes::class)->issue($this->session, $this->password);

        $this->assertSame(['set_version', 'codes'], array_keys($issued));
        $this->assertSame(1, $issued['set_version']);
        $this->assertCount(10, array_unique($issued['codes']));
        $this->assertSame(range(0, 9), array_keys($issued['codes']));
        foreach ($issued['codes'] as $code) {
            $this->assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/D', $code);
        }
        $hashes = array_map(fn (string $code): string => hash('sha256', $code), $issued['codes']);
        sort($hashes);
        $rows = $this->database->table('recovery_codes')->orderBy('code_hash')->get();
        $this->assertSame($hashes, $rows->pluck('code_hash')->all());
        $this->assertSame([1], $rows->pluck('set_version')->unique()->values()->all());
        $this->assertSame([null], $rows->pluck('used_at')->merge($rows->pluck('revoked_at'))->unique()->values()->all());
        $audit = $this->database->table('audit_events')->where('event_type', 'user.recovery_codes_issued')->sole();
        $this->assertSame(['set_version' => 0, 'revoked_codes' => 0], json_decode($audit->before_json, true));
        $this->assertSame(['set_version' => 1, 'codes' => 10], json_decode($audit->after_json, true));
        $this->assertSame((int) $rows->first()->user_id, (int) $audit->subject_id);

        $persisted = json_encode([
            $this->database->table('recovery_codes')->get(), $this->database->table('audit_events')->get(),
            $this->database->table('users')->get(), $this->database->table('user_sessions')->get(),
            $this->database->table('outbox_events')->get(), $this->session->all(),
        ]);
        foreach ($issued['codes'] as $code) {
            $this->assertStringNotContainsString($code, $persisted);
        }
        // Rotation neither changes the password nor issues or revokes a session; ordinary login still needs no code.
        $this->assertSame($password, $this->database->table('users')->value('password_hash'));
        $this->assertEquals($sessionRows, $this->database->table('user_sessions')->get()->all());
        $this->assertSame(10, app(OwnerRecoveryCodes::class)->remaining($this->session));
        $this->assertSame('authenticated', $this->login($this->store(), 1790800060));
    }

    public function test_rotation_versions_retain_used_and_revoked_history_and_ignore_other_accounts(): void
    {
        $this->login($this->session, 1790800030);
        $ownerId = (int) $this->database->table('users')->value('id');
        $foreign = (array) $this->database->table('users')->first();
        unset($foreign['id']);
        $foreignId = $this->database->table('users')->insertGetId(['account_code' => 'OWN-9999', 'recovery_email' => 'foreign@example.test'] + $foreign);
        $earlier = '2026-09-01 00:00:00.000000';
        $this->database->table('recovery_codes')->insert([
            $this->legacy($ownerId, 1, used: $earlier, revoked: $earlier), $this->legacy($ownerId, 1, revoked: $earlier),
            $this->legacy($ownerId, 4, used: $earlier), $this->legacy($ownerId, 4), $this->legacy($ownerId, 4),
            $this->legacy($foreignId, 9), $this->legacy($foreignId, 9),
        ]);
        $history = $this->database->table('recovery_codes')->where('set_version', 1)->orderBy('id')->get()->all();
        $foreignRows = $this->database->table('recovery_codes')->where('user_id', $foreignId)->orderBy('id')->get()->all();
        $this->assertSame(2, app(OwnerRecoveryCodes::class)->remaining($this->session));

        $first = app(OwnerRecoveryCodes::class)->issue($this->session, $this->password);
        $this->assertSame(5, $first['set_version']);
        $this->assertSame(10, app(OwnerRecoveryCodes::class)->remaining($this->session));
        $this->assertEquals($history, $this->database->table('recovery_codes')->where('set_version', 1)->orderBy('id')->get()->all());
        $this->assertSame(0, $this->database->table('recovery_codes')->where('user_id', $ownerId)->where('set_version', 4)->whereNull('revoked_at')->count());
        $this->assertSame(1, $this->database->table('recovery_codes')->where('set_version', 4)->whereNotNull('used_at')->count());

        $this->database->table('recovery_codes')->where('code_hash', hash('sha256', $first['codes'][0]))->update(['used_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $this->assertSame(9, app(OwnerRecoveryCodes::class)->remaining($this->session));
        $second = app(OwnerRecoveryCodes::class)->issue($this->session, $this->password);
        $this->assertSame(6, $second['set_version']);
        $this->assertSame([], array_intersect($first['codes'], $second['codes']));
        $this->assertSame(10, app(OwnerRecoveryCodes::class)->remaining($this->session));
        $this->assertSame(25, $this->database->table('recovery_codes')->where('user_id', $ownerId)->count());
        $this->assertSame(10, $this->database->table('recovery_codes')->where('user_id', $ownerId)->whereNull('revoked_at')->where('set_version', 6)->count());
        $this->assertSame(0, $this->database->table('recovery_codes')->where('user_id', $ownerId)->whereNull('revoked_at')->where('set_version', '<', 6)->count());
        $this->assertSame(1, $this->database->table('recovery_codes')->where('set_version', 5)->whereNotNull('used_at')->whereNotNull('revoked_at')->count());
        $this->assertEquals($foreignRows, $this->database->table('recovery_codes')->where('user_id', $foreignId)->orderBy('id')->get()->all());
        $audits = $this->database->table('audit_events')->where('event_type', 'user.recovery_codes_issued')->orderBy('id')->get();
        $this->assertSame([['set_version' => 4, 'revoked_codes' => 3], ['set_version' => 5, 'revoked_codes' => 10]],
            $audits->map(fn (object $audit): array => json_decode($audit->before_json, true))->all());
        $this->assertSame([$ownerId], $audits->pluck('subject_id')->map(fn ($id): int => (int) $id)->unique()->values()->all());
    }

    public static function totpStates(): array
    {
        return [['absent'], ['pending'], ['confirmed'], ['disabled']];
    }

    #[DataProvider('totpStates')]
    public function test_totp_state_neither_gates_nor_receives_writes(string $state): void
    {
        $this->login($this->session, 1790800030);
        if ($state !== 'absent') {
            $confirmed = $state === 'pending' ? null : '2026-09-01 00:00:00.000000';
            $this->database->table('user_totp_credentials')->insert([
                'user_id' => $this->database->table('users')->value('id'), 'secret_ciphertext' => 'retired-ciphertext',
                'enrollment_expires_at' => $confirmed === null ? '2026-09-02 00:00:00.000000' : null,
                'confirmed_at' => $confirmed, 'last_used_timestep' => $confirmed === null ? null : 1,
                'recovery_set_version' => $confirmed === null ? 0 : 7,
                'disabled_at' => $state === 'disabled' ? '2026-09-03 00:00:00.000000' : null,
                'created_at' => '2026-09-01 00:00:00.000000', 'updated_at' => '2026-09-01 00:00:00.000000',
            ]);
        }
        $before = $this->database->table('user_totp_credentials')->get()->all();
        $issued = app(OwnerRecoveryCodes::class)->issue($this->session, $this->password);
        // The newest version comes only from retained code rows, not the retired TOTP recovery_set_version.
        $this->assertSame(1, $issued['set_version']);
        $this->assertSame(10, app(OwnerRecoveryCodes::class)->remaining($this->session));
        $this->assertEquals($before, $this->database->table('user_totp_credentials')->get()->all());
    }

    public function test_wrong_password_uses_existing_counter_and_lock(): void
    {
        $this->login($this->session, 1790800030);
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->reject(fn () => app(OwnerRecoveryCodes::class)->issue($this->session, $this->password.'x'));
            $this->assertSame($attempt, (int) $this->database->table('users')->value('failed_login_attempts'));
        }
        $this->assertNotNull($this->database->table('users')->value('locked_until'));
        $this->assertSame(1, $this->database->table('audit_events')->where('event_type', 'user.password_locked')->count());
        $this->reject(fn () => app(OwnerRecoveryCodes::class)->issue($this->session, $this->password));
        $this->assertSame(0, $this->database->table('recovery_codes')->count());
        $this->assertSame(0, $this->database->table('audit_events')->where('event_type', 'user.recovery_codes_issued')->count());
        $this->clock(1790801000);
        $this->assertSame(1, app(OwnerRecoveryCodes::class)->issue($this->session, $this->password)['set_version']);
        $this->assertSame(0, (int) $this->database->table('users')->value('failed_login_attempts'));
    }

    public static function rejectedBindings(): array
    {
        return array_map(fn (string $state) => [$state], [
            'not_signed_in', 'logged_out', 'copied', 'staff_session', 'staff_payload_as_owner', 'suspended', 'changed_role', 'idle_expired',
        ]);
    }

    #[DataProvider('rejectedBindings')]
    public function test_missing_staff_forged_or_stale_binding_cannot_issue_or_count(string $state): void
    {
        $target = $this->session;
        $password = $this->password;
        if (str_starts_with($state, 'staff')) {
            $this->activeStaff();
            $target = $this->staffSession;
            $password = self::PASSWORD;
            if ($state === 'staff_payload_as_owner') {
                $target->put('owner_session', $target->get('staff_session'));
            }
        } elseif ($state !== 'not_signed_in') {
            $this->login($this->session, 1790800030);
        }
        $owner = $this->database->table('users')->orderBy('id')->first();
        switch ($state) {
            case 'logged_out': app(OwnerSessions::class)->logout($this->session);
                break;
            case 'copied': $target = $this->store();
                $target->put('owner_session', $this->session->get('owner_session'));
                break;
            case 'suspended': $this->database->table('users')->where('id', $owner->id)->update(['status' => 'suspended']);
                break;
            case 'changed_role': $this->database->table('roles')->where('id', $owner->current_role_id)->update(['key' => 'employee']);
                break;
            case 'idle_expired': $this->clock(1790803630);
                break;
        }
        $users = $this->database->table('users')->orderBy('id')->get(['id', 'failed_login_attempts', 'locked_until'])->all();
        $this->reject(fn () => app(OwnerRecoveryCodes::class)->issue($target, $password));
        $this->reject(fn () => app(OwnerRecoveryCodes::class)->remaining($target));
        $this->assertEquals($users, $this->database->table('users')->orderBy('id')->get(['id', 'failed_login_attempts', 'locked_until'])->all());
        $this->assertSame(0, $this->database->table('recovery_codes')->count());
        $this->assertSame(0, $this->database->table('audit_events')->where('event_type', 'user.recovery_codes_issued')->count());
    }

    public static function changesDuringReauthentication(): array
    {
        return array_map(fn (string $state) => [$state], [
            'changed_password', 'changed_email', 'changed_role', 'suspended', 'session_revoked', 'idle_expired',
        ]);
    }

    #[DataProvider('changesDuringReauthentication')]
    public function test_state_change_after_password_check_rejects_and_keeps_previous_set(string $state): void
    {
        $this->login($this->session, 1790800030);
        $previous = app(OwnerRecoveryCodes::class)->issue($this->session, $this->password);
        $rows = $this->database->table('recovery_codes')->orderBy('id')->get()->all();
        $pending = true;
        DB::listen(function (QueryExecuted $query) use (&$pending, $state): void {
            // The successful password check commits here, before issuance waits for the user lock.
            if (! $pending || ! str_contains($query->sql, 'update `users` set `failed_login_attempts`')) {
                return;
            }
            $pending = false;
            match ($state) {
                'changed_password' => $this->database->table('users')->update(['password_hash' => 'changed-credential']),
                'changed_email' => $this->database->table('users')->update(['recovery_email' => 'changed@example.test']),
                'changed_role' => $this->database->table('roles')->update(['key' => 'employee']),
                'suspended' => $this->database->table('users')->update(['status' => 'suspended']),
                'session_revoked' => $this->database->table('user_sessions')->update([
                    'revoked_at' => DB::raw('UTC_TIMESTAMP(6)'), 'revoked_by_user_id' => DB::raw('user_id'), 'revocation_reason' => 'user_revoked',
                ]),
                'idle_expired' => $this->clock(1790803630),
            };
        });
        $this->reject(fn () => app(OwnerRecoveryCodes::class)->issue($this->session, $this->password));
        $this->assertFalse($pending);
        $this->assertEquals($rows, $this->database->table('recovery_codes')->orderBy('id')->get()->all());
        $this->assertSame(10, $this->database->table('recovery_codes')->where('set_version', $previous['set_version'])->whereNull('revoked_at')->count());
        $this->assertSame(1, $this->database->table('audit_events')->where('event_type', 'user.recovery_codes_issued')->count());
    }

    public static function failingInserts(): array
    {
        return [
            'audit' => ["CREATE TRIGGER crm_recovery_codes_fail BEFORE INSERT ON audit_events FOR EACH ROW BEGIN IF NEW.event_type = 'user.recovery_codes_issued' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'test audit failure'; END IF; END"],
            'codes' => ["CREATE TRIGGER crm_recovery_codes_fail BEFORE INSERT ON recovery_codes FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'test insert failure'"],
        ];
    }

    #[DataProvider('failingInserts')]
    public function test_failed_insert_rolls_back_revocation_and_keeps_previous_set(string $trigger): void
    {
        $this->login($this->session, 1790800030);
        app(OwnerRecoveryCodes::class)->issue($this->session, $this->password);
        $rows = $this->database->table('recovery_codes')->orderBy('id')->get()->all();
        $audits = $this->database->table('audit_events')->orderBy('id')->get()->all();
        $this->database->unprepared($trigger);
        try {
            app(OwnerRecoveryCodes::class)->issue($this->session, $this->password);
            $this->fail('Issuance must fail when its rows or audit cannot be saved.');
        } catch (QueryException) {
            // The whole rotation, including revocation of the previous set, must roll back.
        } finally {
            $this->database->unprepared('DROP TRIGGER crm_recovery_codes_fail');
        }
        $this->assertEquals($rows, $this->database->table('recovery_codes')->orderBy('id')->get()->all());
        $this->assertEquals($audits, $this->database->table('audit_events')->orderBy('id')->get()->all());
        $this->assertSame(10, app(OwnerRecoveryCodes::class)->remaining($this->session));
        $this->assertSame(2, app(OwnerRecoveryCodes::class)->issue($this->session, $this->password)['set_version']);
    }

    public function test_competing_rotations_serialize_and_last_issuance_wins(): void
    {
        $this->login($this->session, 1790800030);
        app(OwnerRecoveryCodes::class)->issue($this->session, $this->password);
        $this->session->save();
        $competitors = [$this->rotationProcess(), $this->rotationProcess()];
        $this->database->beginTransaction();
        $this->database->table('users')->lockForUpdate()->first();
        try {
            foreach ($competitors as $process) {
                $process->start();
            }
            $deadline = microtime(true) + 10;
            while ((int) $this->database->selectOne("SELECT COUNT(*) AS waiting FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND DB = 'crm_ci_test' AND INFO LIKE '%for update%'")->waiting < 2) {
                if (microtime(true) >= $deadline) {
                    $this->fail('Both rotations must reach the user lock.');
                }
                usleep(10000);
            }
            $this->database->commit();
            $results = [];
            foreach ($competitors as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
                $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
                $results[$result['set_version']] = $result['codes'];
            }
        } finally {
            if ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            foreach ($competitors as $process) {
                $process->stop();
            }
        }
        ksort($results);
        $this->assertSame([2, 3], array_keys($results));
        $current = array_map(fn (string $code): string => hash('sha256', $code), $results[3]);
        sort($current);
        $this->assertSame($current, $this->database->table('recovery_codes')->whereNull('revoked_at')->orderBy('code_hash')->pluck('code_hash')->all());
        $this->assertSame(30, $this->database->table('recovery_codes')->count());
        $this->assertSame(10, $this->database->table('recovery_codes')->where('set_version', 2)->whereNotNull('revoked_at')->count());
        $this->assertSame(3, $this->database->table('audit_events')->where('event_type', 'user.recovery_codes_issued')->count());
    }

    public function test_public_api_takes_only_the_current_session_and_password(): void
    {
        $this->login($this->session, 1790800030);
        $methods = array_filter((new ReflectionClass(OwnerRecoveryCodes::class))->getMethods(ReflectionMethod::IS_PUBLIC),
            fn (ReflectionMethod $method): bool => ! $method->isConstructor());
        $signatures = [];
        foreach ($methods as $method) {
            $signatures[$method->getName()] = array_map(fn (ReflectionParameter $parameter): string => $parameter->getName().':'.$parameter->getType(), $method->getParameters());
        }
        ksort($signatures);
        // Every method acts on the current session's Owner; none accepts a target user ID.
        $this->assertSame([
            'acknowledge' => ['session:Illuminate\Contracts\Session\Session', 'setVersion:int'],
            'issue' => ['session:Illuminate\Contracts\Session\Session', 'password:string'],
            'remaining' => ['session:Illuminate\Contracts\Session\Session'],
        ], $signatures);
    }

    private function legacy(int $userId, int $version, ?string $used = null, ?string $revoked = null): array
    {
        return ['user_id' => $userId, 'set_version' => $version, 'code_hash' => hash('sha256', bin2hex(random_bytes(16))),
            'created_at' => '2026-08-01 00:00:00.000000', 'used_at' => $used, 'revoked_at' => $revoked];
    }

    private function rotationProcess(): Process
    {
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            config()->set('database.connections.mariadb', array_merge(config('database.connections.mariadb'), [
                'url' => null, 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'crm_ci_test',
                'username' => getenv('CRM_MARIADB_USERNAME'), 'password' => getenv('CRM_MARIADB_PASSWORD'), 'unix_socket' => '',
            ]));
            config()->set('session.driver', 'file');
            Illuminate\Support\Facades\DB::connection('mariadb')->statement('SET timestamp = 1790800030');
            $session = new Illuminate\Session\Store('owner', new Illuminate\Session\FileSessionHandler(new Illuminate\Filesystem\Filesystem, getenv('CRM_CODES_SESSION_DIR'), 120), getenv('CRM_CODES_SESSION_ID'));
            $session->start();
            echo json_encode($app->make(App\Identity\OwnerRecoveryCodes::class)->issue($session, getenv('CRM_CODES_PASSWORD')), JSON_THROW_ON_ERROR);
            PHP;

        return new Process([PHP_BINARY, '-r', $script], base_path(), [
            'APP_KEY' => config('app.key'), 'CRM_CODES_SESSION_DIR' => $this->sessionDirectory,
            'CRM_CODES_SESSION_ID' => $this->session->getId(), 'CRM_CODES_PASSWORD' => $this->password,
        ], null, 20);
    }
}
