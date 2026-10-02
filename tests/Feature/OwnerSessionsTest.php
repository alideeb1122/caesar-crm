<?php

namespace Tests\Feature;

use App\Identity\OwnerLogin;
use App\Identity\OwnerSessions;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\ActiveOwnerTestCase;

class OwnerSessionsTest extends ActiveOwnerTestCase
{
    public function test_cap_consumes_totp_without_issuing_or_eviction_and_choice_requires_new_login(): void
    {
        $first = $this->session;
        $second = $this->store();
        $third = $this->store();
        $this->assertSame('authenticated', $this->login($first, 1790800030));
        $this->assertSame('authenticated', $this->login($second, 1790800060));
        $before = $this->database->table('user_sessions')->orderBy('id')->get()->all();
        $this->database->table('user_totp_credentials')->update(['failed_attempts' => 3]);
        $this->assertSame('choice', $this->login($third, 1790800090));
        $this->assertFalse($third->has('owner_session'));
        $this->assertEquals($before, $this->database->table('user_sessions')->orderBy('id')->get()->all());
        $this->assertSame(2, $this->database->table('audit_events')->where('event_type', 'user.logged_in')->count());
        $this->assertSame(intdiv(1790800090, 30), (int) $this->database->table('user_totp_credentials')->value('last_used_timestep'));
        $this->assertSame(0, (int) $this->database->table('user_totp_credentials')->value('failed_attempts'));
        $this->assertNull($this->database->table('user_totp_credentials')->value('locked_until'));
        $choices = app(OwnerLogin::class)->choices($third);
        $this->assertCount(2, $choices);
        $this->assertSame(['id', 'device_name', 'user_agent_summary', 'last_activity_at'], array_keys($choices[0]));
        $this->reject(fn () => app(OwnerLogin::class)->complete($third, $this->code(1790800120), $this->device()));
        // Stage misuse discarded the proof; the next valid attempt consumes a newer code, not a replay.
        $this->assertSame('choice', $this->login($third, 1790800120));
        app(OwnerLogin::class)->revokeForChoice($third, (int) $choices[0]['id']);
        $this->assertFalse($third->has('owner_login'));
        $this->reject(fn () => app(OwnerSessions::class)->current($third));
        $this->reject(fn () => app(OwnerSessions::class)->current($first));
        $revocation = $this->database->table('audit_events')->where('event_type', 'session.revoked')->sole();
        $this->assertSame((int) $choices[0]['id'], (int) $revocation->subject_id);
        $this->assertSame((int) $revocation->actor_user_id, (int) $this->database->table('users')->value('id'));
        $this->assertSame('user_revoked', $this->database->table('user_sessions')->where('id', $choices[0]['id'])->value('revocation_reason'));
        $this->assertSame('authenticated', $this->login($third, 1790800150));
        $this->assertSame(3, $this->database->table('audit_events')->where('event_type', 'user.logged_in')->count());
        $this->assertSame(3, $this->database->table('user_sessions')->count());
    }

    public static function inactiveRows(): array
    {
        return [['expired'], ['revoked']];
    }

    #[DataProvider('inactiveRows')]
    public function test_inactive_rows_do_not_use_a_device_slot(string $state): void
    {
        $this->login($this->session, 1790800030);
        $this->login($this->store(), 1790800060);
        if ($state === 'expired') {
            $this->clock(1790803660);
        } else {
            $this->database->table('user_sessions')->update([
                'revoked_at' => DB::raw('UTC_TIMESTAMP(6)'), 'revoked_by_user_id' => $this->database->table('users')->value('id'),
                'revocation_reason' => 'user_revoked',
            ]);
        }
        $now = $state === 'expired' ? 1790803660 : 1790800090;
        $this->assertSame('authenticated', $this->login($this->store(), $now));
        $this->assertSame(3, $this->database->table('user_sessions')->count());
    }

    public function test_choice_deadline_is_new_five_minutes_but_does_not_grant_current_session(): void
    {
        $this->login($this->session, 1790800030);
        $this->login($this->store(), 1790800060);
        $third = $this->store();
        app(OwnerLogin::class)->start($third, $this->credentials['account_code'], $this->password);
        $this->clock(1790800359);
        $this->assertSame('choice', app(OwnerLogin::class)->complete($third, $this->code(1790800359), $this->device()));
        $this->assertSame(1790800659, $third->get('owner_login')['expires_at']);
        $this->clock(1790800658);
        $this->assertCount(2, app(OwnerLogin::class)->choices($third));
        $this->clock(1790800659);
        $this->reject(fn () => app(OwnerLogin::class)->choices($third));
        $this->assertSame(2, $this->database->table('user_sessions')->count());
    }

    public static function invalidChoiceTargets(): array
    {
        return [['deadline'], ['revoked'], ['expired']];
    }

    #[DataProvider('invalidChoiceTargets')]
    public function test_choice_cannot_revoke_after_deadline_or_revoke_an_inactive_target(string $state): void
    {
        $this->login($this->session, 1790800030);
        $this->login($this->store(), 1790800060);
        $choice = $this->store();
        $this->assertSame('choice', $this->login($choice, 1790800090));
        $id = (int) $this->database->table('user_sessions')->orderBy('id')->value('id');
        if ($state === 'deadline') {
            $this->clock(1790800390);
        } elseif ($state === 'revoked') {
            $this->database->table('user_sessions')->where('id', $id)->update([
                'revoked_at' => DB::raw('UTC_TIMESTAMP(6)'),
                'revoked_by_user_id' => $this->database->table('users')->value('id'),
                'revocation_reason' => 'user_revoked',
            ]);
        } else {
            $this->database->table('user_sessions')->where('id', $id)->update(['idle_expires_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        }
        $before = $this->database->table('user_sessions')->orderBy('id')->get()->all();
        $this->reject(fn () => app(OwnerLogin::class)->revokeForChoice($choice, $id));
        $this->assertEquals($before, $this->database->table('user_sessions')->orderBy('id')->get()->all());
        $this->assertSame(0, $this->database->table('audit_events')->where('event_type', 'session.revoked')->count());
    }

    public function test_current_session_is_read_only_and_survives_temporary_login_locks(): void
    {
        $this->login($this->session, 1790800030);
        $before = $this->database->table('user_sessions')->first();
        $this->database->table('users')->update(['failed_login_attempts' => 5, 'locked_until' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 15 MINUTE')]);
        $this->database->table('user_totp_credentials')->update(['failed_attempts' => 5, 'locked_until' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 15 MINUTE')]);
        $this->clock(1790800200);
        $this->assertSame((int) $before->user_id, (int) app(OwnerSessions::class)->current($this->session)->id);
        $this->assertEquals($before, $this->database->table('user_sessions')->first());
        $other = $this->store();
        $this->reject(fn () => app(OwnerLogin::class)->start($other, $this->credentials['account_code'], $this->password));
    }

    public function test_choice_cannot_revoke_a_foreign_users_session(): void
    {
        $this->login($this->session, 1790800030);
        $this->login($this->store(), 1790800060);
        $owner = (array) $this->database->table('users')->first();
        unset($owner['id']);
        $owner['account_code'] = 'OWN-9999';
        $owner['recovery_email'] = 'foreign@example.test';
        $foreignId = $this->database->table('users')->insertGetId($owner);
        $foreignSession = (array) $this->database->table('user_sessions')->first();
        unset($foreignSession['id']);
        $foreignSession['user_id'] = $foreignId;
        $foreignSession['session_hash'] = bin2hex(random_bytes(32));
        $foreignSessionId = $this->database->table('user_sessions')->insertGetId($foreignSession);
        $choice = $this->store();
        $this->assertSame('choice', $this->login($choice, 1790800090));
        $before = $this->database->table('user_sessions')->orderBy('id')->get()->all();
        $this->reject(fn () => app(OwnerLogin::class)->revokeForChoice($choice, (int) $foreignSessionId));
        $this->assertEquals($before, $this->database->table('user_sessions')->orderBy('id')->get()->all());
        $this->assertSame(0, $this->database->table('audit_events')->where('event_type', 'session.revoked')->count());
        $this->assertCount(2, app(OwnerLogin::class)->choices($choice));
    }

    public static function staleSessions(): array
    {
        return array_map(fn (string $state) => [$state], [
            'copied', 'old_id', 'changed_hash', 'changed_email', 'changed_bootstrap', 'changed_role',
            'suspended', 'disabled_totp', 'changed_secret', 'changed_recovery_version', 'idle_deadline',
        ]);
    }

    #[DataProvider('staleSessions')]
    public function test_changed_identity_or_copied_or_expired_session_cannot_authorize(string $state): void
    {
        $beforeId = $this->session->getId();
        $this->login($this->session, 1790800030);
        $target = $this->session;
        switch ($state) {
            case 'copied': $target = $this->store();
                $target->put('owner_session', $this->session->get('owner_session'));
                break;
            case 'old_id': $this->session->setId($beforeId);
                break;
            case 'changed_hash': $this->database->table('users')->update(['password_hash' => 'different hash']);
                break;
            case 'changed_email': $this->database->table('users')->update(['recovery_email' => 'changed@example.test']);
                break;
            case 'changed_bootstrap': $this->database->table('owner_bootstrap')->update(['completed_at' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 1 SECOND')]);
                break;
            case 'changed_role': $this->database->table('roles')->update(['key' => 'employee']);
                break;
            case 'suspended': $this->database->table('users')->update(['status' => 'suspended']);
                break;
            case 'disabled_totp': $this->database->table('user_totp_credentials')->update(['disabled_at' => DB::raw('UTC_TIMESTAMP(6)')]);
                break;
            case 'changed_secret': $this->database->table('user_totp_credentials')->update(['secret_ciphertext' => 'different encrypted secret']);
                break;
            case 'changed_recovery_version': $this->database->table('user_totp_credentials')->update(['recovery_set_version' => 2]);
                break;
            case 'idle_deadline': $this->clock(1790803630);
                break;
        }
        $before = $this->database->table('user_sessions')->first();
        $this->reject(fn () => app(OwnerSessions::class)->current($target));
        $this->assertFalse($target->has('owner_session'));
        $this->assertEquals($before, $this->database->table('user_sessions')->first());
    }

    public function test_proof_expiring_at_credential_lock_rejects_without_consuming_code(): void
    {
        app(OwnerLogin::class)->start($this->session, $this->credentials['account_code'], $this->password);
        $before = $this->database->table('user_totp_credentials')->first();
        $waiting = true;
        DB::listen(function (QueryExecuted $query) use (&$waiting): void {
            if ($waiting && str_contains($query->sql, 'user_totp_credentials') && str_contains($query->sql, 'for update')) {
                $waiting = false;
                Date::setTestNow(Date::createFromTimestampUTC(1790800330));
            }
        });
        $this->reject(fn () => app(OwnerLogin::class)->complete($this->session, $this->code(1790800030), $this->device()));
        $this->assertFalse($waiting);
        $this->assertEquals($before, $this->database->table('user_totp_credentials')->first());
        $this->assertSame(0, $this->database->table('user_sessions')->count());
    }

    public function test_two_competing_completions_cannot_issue_a_third_session(): void
    {
        $this->login($this->session, 1790800030);
        $this->clock(1790800060);
        $competitors = [];
        foreach ([1790800060, 1790800090] as $codeTime) {
            $session = $this->store();
            app(OwnerLogin::class)->start($session, $this->credentials['account_code'], $this->password);
            $session->save();
            $competitors[] = $this->completionProcess($session->getId(), $this->code($codeTime));
        }
        $this->database->beginTransaction();
        $this->database->table('users')->lockForUpdate()->first();
        try {
            foreach ($competitors as $process) {
                $process->start();
            }
            $deadline = microtime(true) + 10;
            while ((int) $this->database->selectOne("SELECT COUNT(*) AS waiting FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND DB = 'crm_ci_test' AND INFO LIKE '%for update%'")->waiting < 2) {
                if (microtime(true) >= $deadline) {
                    $this->fail('Both competitors must reach the user lock.');
                }
                usleep(10000);
            }
            $this->database->commit();
            $outcomes = [];
            foreach ($competitors as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
                $outcomes[] = $process->getOutput();
            }
            $this->assertSame(1, count(array_filter($outcomes, fn (string $outcome) => $outcome === 'authenticated')));
            $this->assertContains($outcomes[0] === 'authenticated' ? $outcomes[1] : $outcomes[0], ['choice', 'rejected']);
            $this->assertSame(2, $this->database->table('user_sessions')->count());
            $this->assertSame(2, $this->database->table('audit_events')->where('event_type', 'user.logged_in')->count());
        } finally {
            if ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            foreach ($competitors as $process) {
                $process->stop();
            }
        }
    }

    private function completionProcess(string $sessionId, string $code): Process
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
            Illuminate\Support\Facades\DB::connection('mariadb')->statement('SET timestamp = 1790800060');
            Illuminate\Support\Facades\Date::setTestNow(Illuminate\Support\Facades\Date::createFromTimestampUTC(1790800060));
            $session = new Illuminate\Session\Store('owner', new Illuminate\Session\FileSessionHandler(new Illuminate\Filesystem\Filesystem, getenv('CRM_LOGIN_SESSION_DIR'), 120), getenv('CRM_LOGIN_SESSION_ID'));
            $session->start();
            try {
                echo $app->make(App\Identity\OwnerLogin::class)->complete($session, getenv('CRM_LOGIN_CODE'), new App\Identity\LoginDevice(bin2hex(random_bytes(32)), 'Concurrent browser', 'Test', '127.0.0.1'));
            } catch (Illuminate\Validation\ValidationException) { echo 'rejected'; }
            PHP;

        return new Process([PHP_BINARY, '-r', $script], base_path(), [
            'APP_KEY' => config('app.key'), 'CRM_LOGIN_SESSION_DIR' => $this->sessionDirectory,
            'CRM_LOGIN_SESSION_ID' => $sessionId, 'CRM_LOGIN_CODE' => $code,
        ], null, 20);
    }
}
