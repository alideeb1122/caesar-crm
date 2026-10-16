<?php

namespace Tests\Feature;

use App\Identity\PasswordResetRequests;
use App\Identity\StaffLogin;
use App\Identity\StaffPasswordResetConsumption;
use App\Identity\StaffPasswordResetDelivery;
use App\Identity\StaffPasswordResetToken;
use App\Identity\StaffSessions;
use App\Organization\Departments;
use Illuminate\Database\Query\Builder;
use Illuminate\Encryption\Encrypter;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Support\StaffSetupTestCase;
use Tests\Support\StaffVerificationTransport;

class StaffPasswordResetConsumptionTest extends StaffSetupTestCase
{
    private const NEW_PASSWORD = 'A recovered staff passphrase 2026!';

    // Delivery at 1790800030 mints a link that expires at 1790800930 (2026-09-30 20:42:10).
    private const EXPIRES = 1790800930;

    /** Request and deliver through the real services; returns the raw token taken from the sent fragment. */
    private function issue(): string
    {
        config()->set('mail.default', 'smtp');
        config()->set('mail.mailers.smtp', ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 2525, 'timeout' => 30]);
        config()->set('app.url', 'https://crm.example.test');
        $transport = new StaffVerificationTransport;
        Mail::mailer('smtp')->setSymfonyTransport($transport);
        app(PasswordResetRequests::class)->request($this->staff['account_code']);
        $this->assertSame(['completed' => 1, 'cancelled' => 0, 'unknown' => 0], app(StaffPasswordResetDelivery::class)->deliverDue());
        $this->assertSame(1, preg_match('/#token=([^\s]+)/', $transport->messages[0]->getTextBody(), $matches));

        return rawurldecode($matches[1]);
    }

    private function consume(string $token, string $password = self::NEW_PASSWORD): void
    {
        app(StaffPasswordResetConsumption::class)->consume($token, $password);
    }

    private function assertRejected(string $token, string $password = self::NEW_PASSWORD): void
    {
        try {
            $this->consume($token, $password);
            $this->fail('An unusable reset link must be rejected.');
        } catch (ValidationException $error) {
            $this->assertSame(['password_recovery' => [__('password_recovery.rejected')]], $error->errors());
        }
    }

    private function user(): object
    {
        return $this->database->table('users')->where('id', $this->staff['id'])->first();
    }

    private function snapshot(): array
    {
        return [
            $this->user(), $this->database->table('password_reset_tokens')->orderBy('id')->get()->all(),
            $this->database->table('user_sessions')->orderBy('id')->get()->all(),
            $this->database->table('audit_events')->count(), $this->database->table('outbox_events')->orderBy('id')->get()->all(),
        ];
    }

    private function staffSessions(): Builder
    {
        return $this->database->table('user_sessions')->where('user_id', $this->staff['id']);
    }

    private function signIn(): Store
    {
        $session = $this->store();
        $this->assertSame('authenticated', app(StaffLogin::class)->start($session, $this->staff['account_code'], self::PASSWORD, $this->device()));

        return $session;
    }

    public function test_success_replaces_credentials_and_revokes_sessions_and_links_atomically_without_login(): void
    {
        $this->activeStaff();
        // Revoked history, an unrevoked but expired session, then a live one.
        $logout = $this->signIn();
        $expired = $this->signIn();
        app(StaffSessions::class)->logout($logout);
        $this->staffSessions()->whereNull('revoked_at')->update([
            'created_at' => '2026-09-30 19:00:00.000000', 'last_activity_at' => '2026-09-30 19:00:00.000000',
            'idle_expires_at' => '2026-09-30 20:00:00.000000', 'absolute_expires_at' => '2026-09-30 20:00:00.000000',
        ]);
        $live = $this->signIn();
        $token = $this->issue();
        // Deliberately inserted extra unused row (serialized P1 requests would have revoked it): proves blanket invalidation.
        // Login lock and counters are not security-bound and must not break recovery.
        $other = $this->database->table('password_reset_tokens')->insertGetId(['user_id' => $this->staff['id'], 'created_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $this->database->table('outbox_events')->insert([
            'event_key' => PasswordResetRequests::EVENT.':'.$other, 'event_type' => PasswordResetRequests::EVENT,
            'aggregate_kind' => 'password_reset_token', 'aggregate_id' => $other, 'payload_ref' => 'password_reset_tokens:'.$other,
            'state' => 'queued', 'available_at' => DB::raw('UTC_TIMESTAMP(6)'), 'created_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
        $this->database->table('users')->where('id', $this->staff['id'])->update([
            'failed_login_attempts' => 5, 'locked_until' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 15 MINUTE'),
        ]);
        $sessionsBefore = $this->staffSessions()->count();
        $this->clock(1790800100);
        $this->assertNull(app(StaffPasswordResetConsumption::class)->consume($token, self::NEW_PASSWORD));

        $now = '2026-09-30 20:28:20.000000';
        $user = $this->user();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->password_hash));
        $this->assertSame($now, $user->password_changed_at);
        $this->assertSame(0, (int) $user->failed_login_attempts);
        $this->assertNull($user->locked_until);
        $this->assertSame(0, (int) $user->must_change_password);
        $this->assertNull($user->temporary_password_expires_at);
        $this->assertSame('active', $user->status);
        $this->assertSame('staff@example.test', $user->recovery_email);

        $tokens = $this->database->table('password_reset_tokens')->get()->keyBy('id');
        $used = $tokens->firstWhere('token_hash', hash('sha256', $token));
        $this->assertSame($now, $used->used_at);
        $this->assertNull($used->revoked_at);
        $this->assertSame($now, $tokens[$other]->revoked_at);
        $this->assertSame('cancelled', $this->database->table('outbox_events')->where('aggregate_id', $other)->where('event_type', PasswordResetRequests::EVENT)->value('state'));

        // Every session row is revoked, including the expired one; earlier history keeps its own reason.
        $this->assertSame(3, $sessionsBefore);
        $this->assertSame($sessionsBefore, $this->staffSessions()->count());
        $sessions = $this->staffSessions()->orderBy('id')->get();
        $this->assertSame(['logout', 'password_reset', 'password_reset'], $sessions->pluck('revocation_reason')->all());
        foreach ($sessions->slice(1) as $row) {
            $this->assertSame($now, $row->revoked_at);
            $this->assertSame($this->staff['id'], (int) $row->revoked_by_user_id);
        }
        $this->reject(fn () => app(StaffSessions::class)->current($live));
        $this->reject(fn () => app(StaffSessions::class)->current($expired));

        $audits = $this->database->table('audit_events')->where('occurred_at', $now)->orderBy('id')->get();
        $this->assertSame(['session.revoked', 'session.revoked', 'user.password_reset'], $audits->pluck('event_type')->all());
        $reset = $audits->last();
        $this->assertSame($this->staff['id'], (int) $reset->actor_user_id);
        $this->assertSame('user', $reset->subject_type);
        $this->assertSame($this->staff['id'], (int) $reset->subject_id);
        $this->assertEquals(['password_changed' => true, 'sessions_revoked' => 2, 'reset_tokens_revoked' => 1], json_decode($reset->after_json, true));
        $notice = $this->database->table('outbox_events')->where('event_type', StaffPasswordResetConsumption::NOTICE_EVENT)->sole();
        $this->assertSame(StaffPasswordResetConsumption::NOTICE_EVENT.':'.$used->id, $notice->event_key);
        $this->assertSame('password_reset_tokens:'.$used->id, $notice->payload_ref);
        $this->assertSame('queued', $notice->state);
        $persisted = json_encode([$audits, $this->database->table('outbox_events')->get(), $tokens], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach ([$token, self::NEW_PASSWORD, self::PASSWORD, $user->password_hash, 'staff@example.test'] as $secret) {
            $this->assertStringNotContainsString($secret, $persisted);
        }

        // Replay fails; only an ordinary login with the new password issues a session.
        $this->assertRejected($token);
        $this->assertSame($sessionsBefore, $this->staffSessions()->count());
        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->store(), $this->staff['account_code'], self::NEW_PASSWORD, $this->device()));
    }

    public static function unusable(): array
    {
        return array_map(fn ($case) => [$case], [
            'malformed', 'oversized', 'unknown-but-valid-shape', 'tampered', 'foreign-key', 'rotated-key', 'expired', 'revoked', 'used',
            'password-changed', 'status', 'department', 'role', 'email-changed', 'email-unverified', 'pending-email-change',
        ]);
    }

    /** Head of an active department becomes an employee there: still eligible staff, but a different role than at mint. */
    private function demoteToEmployee(): void
    {
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['status' => 'active']);
        $role = $this->database->table('roles')->insertGetId([
            'key' => 'employee', 'name_ar' => 'موظف', 'name_en' => 'Employee', 'is_system' => 1,
            'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
        $this->database->table('users')->where('id', $this->staff['id'])->update(['current_role_id' => $role]);
    }

    #[DataProvider('unusable')]
    public function test_unusable_links_get_one_generic_rejection_without_writes(string $case): void
    {
        $this->activeStaff();
        $token = $this->issue();
        $users = $this->database->table('users')->where('id', $this->staff['id']);
        $tokens = $this->database->table('password_reset_tokens');
        match ($case) {
            'malformed' => $token = 'not a token!',
            'oversized' => $token = str_repeat('A', 1028),
            'unknown-but-valid-shape' => $token = app(StaffPasswordResetToken::class)->mint($this->user())['token'],
            'tampered' => $token = substr($token, 0, 20).($token[20] === 'A' ? 'B' : 'A').substr($token, 21),
            // Matching stored hash, but encrypted under a key the application never held.
            'foreign-key' => $tokens->update(['token_hash' => hash('sha256', $token = (new Encrypter(random_bytes(32), 'AES-256-CBC'))->encryptString('{}'))]),
            'rotated-key' => $this->rotateKey(),
            'expired' => $this->clock(self::EXPIRES),
            'revoked' => $tokens->update(['revoked_at' => DB::raw('UTC_TIMESTAMP(6)')]),
            'used' => $tokens->update(['used_at' => DB::raw('UTC_TIMESTAMP(6)')]),
            'password-changed' => $users->update(['password_hash' => Hash::make('Another permanent passphrase 2026!')]),
            'status' => $users->update(['status' => 'suspended']),
            'department' => $users->update(['current_department_id' => app(Departments::class)->createForOwner($this->session, [
                'code' => 'OPS', 'name_ar' => 'عمليات', 'name_en' => 'Operations', 'display_order' => 2,
            ])]),
            'role' => $this->demoteToEmployee(),
            'email-changed' => $users->update(['recovery_email' => 'other@example.test']),
            'email-unverified' => $users->update(['recovery_email_verified_at' => null]),
            'pending-email-change' => $this->database->table('recovery_email_changes')->insert([
                'user_id' => $this->staff['id'], 'old_email' => 'staff@example.test', 'pending_email' => 'new@example.test',
                'requested_by_user_id' => $this->staff['id'], 'created_at' => DB::raw('UTC_TIMESTAMP(6)'),
            ]),
        };
        if (in_array($case, ['password-changed', 'department', 'role', 'email-changed'], true)) {
            // Still eligible staff: only the link's security binding can reject these.
            $this->assertTrue(app(StaffSessions::class)->staff()->where('users.id', $this->staff['id'])->exists());
        }
        $before = $this->snapshot();
        $this->assertRejected($token);
        $this->assertEquals($before, $this->snapshot());
        $this->assertSame(0, $this->database->table('outbox_events')->where('event_type', StaffPasswordResetConsumption::NOTICE_EVENT)->count());
    }

    /** The old key stays available as a previous key, as Laravel rotation allows; links must still fail closed. */
    private function rotateKey(): void
    {
        $old = config('app.key');
        config()->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        config()->set('app.previous_keys', [$old]);
        $this->app->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
    }

    public static function rejectedPasswords(): array
    {
        return [
            'unchanged' => [self::PASSWORD, 'password_recovery.different'],
            'too-short' => ['short phrase', 'password_policy.too_short'],
            'blank' => [str_repeat(' ', 20), 'password_policy.invalid'],
            'too-long' => [str_repeat('a', 1025), 'password_policy.too_long'],
        ];
    }

    #[DataProvider('rejectedPasswords')]
    public function test_password_policy_rejection_keeps_the_link_usable(string $password, string $message): void
    {
        $this->activeStaff();
        $token = $this->issue();
        $before = $this->snapshot();
        try {
            $this->consume($token, $password);
            $this->fail('A rejected password must not be stored.');
        } catch (ValidationException $error) {
            $this->assertSame(['password' => [__($message)]], $error->errors());
        }
        $this->assertEquals($before, $this->snapshot());
        $this->consume($token);
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $this->user()->password_hash));
    }

    public function test_persistence_failure_rolls_back_every_change(): void
    {
        $this->activeStaff();
        $this->signIn();
        $token = $this->issue();
        $before = $this->snapshot();
        $injected = false;
        $this->database->beforeExecuting(function (string $query) use (&$injected): void {
            if (! $injected && str_starts_with($query, 'insert into `outbox_events`')) {
                $injected = true;
                throw new RuntimeException('Injected notice failure.');
            }
        });
        try {
            $this->consume($token);
            $this->fail('Persistence failure must propagate.');
        } catch (RuntimeException $error) {
            $this->assertSame('Injected notice failure.', $error->getMessage());
        }
        $this->assertTrue($injected);
        $this->assertSame(0, $this->database->transactionLevel());
        $this->assertEquals($before, $this->snapshot());
        $this->consume($token);
        $this->assertSame(1, $this->database->table('outbox_events')->where('event_type', StaffPasswordResetConsumption::NOTICE_EVENT)->count());
    }

    /**
     * Real PHP consumers (real crypto, HIBP boundary faked) block on the user lock held here. $whileBlocked runs
     * once every consumer waits at FOR UPDATE, before release. A zero clock keeps the real server time.
     *
     * @return list<string> sorted outcomes, 'changed' or 'rejected'
     */
    private function consumeWhileUserLocked(string $token, array $passwords, int $clock, ?callable $whileBlocked = null): array
    {
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            config()->set('database.connections.mariadb', array_merge(config('database.connections.mariadb'), [
                'url' => null, 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'crm_ci_test',
                'username' => getenv('CRM_MARIADB_USERNAME'), 'password' => getenv('CRM_MARIADB_PASSWORD'), 'unix_socket' => '',
            ]));
            config()->set('hashing.argon.memory', 1024);
            config()->set('hashing.argon.time', 1);
            Illuminate\Support\Facades\Http::preventStrayRequests();
            Illuminate\Support\Facades\Http::fake(['api.pwnedpasswords.com/*' => Illuminate\Support\Facades\Http::response(str_repeat('A', 35).':0')]);
            $clock = (int) getenv('CRM_RESET_CLOCK');
            if ($clock > 0) {
                Illuminate\Support\Facades\Date::setTestNow(Illuminate\Support\Facades\Date::createFromTimestampUTC($clock));
                Illuminate\Support\Facades\DB::connection('mariadb')->statement('SET timestamp = '.$clock);
            }
            try {
                $app->make(App\Identity\StaffPasswordResetConsumption::class)->consume(getenv('CRM_RESET_TOKEN'), getenv('CRM_RESET_PASSWORD'));
                echo 'changed';
            } catch (Illuminate\Validation\ValidationException) {
                echo 'rejected';
            }
            PHP;
        $processes = [];
        $outcomes = [];
        $this->database->beginTransaction();
        $this->database->table('users')->where('id', $this->staff['id'])->lockForUpdate()->first();
        try {
            foreach ($passwords as $password) {
                $process = new Process([PHP_BINARY, '-r', $script], base_path(), [
                    'APP_KEY' => config('app.key'), 'CRM_RESET_TOKEN' => $token, 'CRM_RESET_PASSWORD' => $password, 'CRM_RESET_CLOCK' => (string) $clock,
                ], null, 30);
                $process->start();
                $processes[] = $process;
            }
            $deadline = microtime(true) + 15;
            // A consumer reaches FOR UPDATE only after its read-only link, binding and password checks passed.
            while ((int) $this->database->selectOne("SELECT COUNT(*) AS waiting FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND DB = 'crm_ci_test' AND INFO LIKE '%for update%'")->waiting < count($passwords)) {
                if (microtime(true) >= $deadline) {
                    $this->fail('Every consumer must reach the user lock.');
                }
                usleep(10000);
            }
            if ($whileBlocked !== null) {
                $whileBlocked();
            }
            $this->database->rollBack();
            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
                $outcomes[] = $process->getOutput();
            }
        } finally {
            if ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            foreach ($processes as $process) {
                $process->stop();
            }
        }
        sort($outcomes);

        return $outcomes;
    }

    public function test_expiry_reached_while_waiting_for_the_lock_is_rejected(): void
    {
        $this->activeStaff();
        $token = $this->issue();
        // Real server clock from here on; the link expires a few seconds from now.
        $this->database->statement('SET timestamp = 0');
        $this->database->table('password_reset_tokens')->update(['expires_at' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 3 SECOND')]);
        $expiresAt = $this->database->table('password_reset_tokens')->value('expires_at');
        $before = $this->snapshot();
        $outcomes = $this->consumeWhileUserLocked($token, [self::NEW_PASSWORD], 0, function () use ($expiresAt): void {
            $this->assertSame(1, (int) $this->database->selectOne('SELECT UTC_TIMESTAMP(6) < ? AS valid', [$expiresAt])->valid,
                'The consumer must pass its pre-lock checks and block before the link expires.');
            // Keep the lock until the real server clock is past expiry (bounded).
            $deadline = microtime(true) + 10;
            while ((int) $this->database->selectOne('SELECT UTC_TIMESTAMP(6) > ? AS expired', [$expiresAt])->expired !== 1) {
                if (microtime(true) >= $deadline) {
                    $this->fail('The server clock must pass the link expiry.');
                }
                usleep(50000);
            }
        });
        // Only a clock read taken after the lock wait sees the expiry; an earlier read would have changed the password.
        $this->assertSame(['rejected'], $outcomes);
        $this->assertEquals($before, $this->snapshot());
    }

    public function test_competing_consumers_change_the_password_exactly_once(): void
    {
        $this->activeStaff();
        $token = $this->issue();
        $passwords = [self::NEW_PASSWORD, 'Another recovered passphrase 2026!'];
        $this->assertSame(['changed', 'rejected'], $this->consumeWhileUserLocked($token, $passwords, 1790800030));
        $hash = $this->user()->password_hash;
        $this->assertCount(1, array_filter($passwords, fn (string $password) => Hash::check($password, $hash)));
        $this->assertSame(1, $this->database->table('audit_events')->where('event_type', 'user.password_reset')->count());
        $this->assertSame(1, $this->database->table('outbox_events')->where('event_type', StaffPasswordResetConsumption::NOTICE_EVENT)->count());
        $this->assertNotNull($this->database->table('password_reset_tokens')->value('used_at'));
    }
}
