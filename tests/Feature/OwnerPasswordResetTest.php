<?php

namespace Tests\Feature;

use App\Identity\OwnerLogin;
use App\Identity\OwnerRecoveryCodes;
use App\Identity\OwnerSessions;
use App\Identity\PasswordResetConsumption;
use App\Identity\PasswordResetDelivery;
use App\Identity\PasswordResetNoticeDelivery;
use App\Identity\PasswordResetRequests;
use App\Identity\PasswordResetToken;
use App\Identity\StaffSessions;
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

/** D-247: Owner recovery needs the verified-email link AND an unused code of the newest backup set, spent atomically. */
class OwnerPasswordResetTest extends StaffSetupTestCase
{
    private const NEW_PASSWORD = 'A recovered owner passphrase 2026!';

    private StaffVerificationTransport $transport;

    /** @var list<string> */
    private array $codes = [];

    protected function tearDown(): void
    {
        if (isset($this->credentials)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $this->database->table('outbox_events')->delete();
            $this->database->table('recovery_email_changes')->delete();
            $this->database->table('password_reset_tokens')->delete();
        }
        parent::tearDown();
    }

    private function mailer(): void
    {
        config()->set('mail.default', 'smtp');
        config()->set('mail.mailers.smtp', ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 2525, 'timeout' => 30]);
        config()->set('app.url', 'https://crm.example.test');
        $this->transport = new StaffVerificationTransport;
        Mail::mailer('smtp')->setSymfonyTransport($this->transport);
    }

    /** Signs the Owner in and issues a backup set through the real reauthenticated service. */
    private function issueCodes(): array
    {
        $this->login($this->session, 1790800030);

        return $this->codes = app(OwnerRecoveryCodes::class)->issue($this->session, $this->password)['codes'];
    }

    /** Owner request and delivery through the real services; returns the raw token from the sent fragment. */
    private function link(): string
    {
        $this->mailer();
        app(PasswordResetRequests::class)->requestOwner($this->credentials['account_code']);
        $this->assertSame(['completed' => 1, 'cancelled' => 0, 'unknown' => 0], app(PasswordResetDelivery::class)->deliverDue());
        $message = $this->transport->messages[array_key_last($this->transport->messages)];
        $this->assertSame(['owner@example.test'], array_map(fn ($address) => $address->getAddress(), $message->getTo()));
        $this->assertSame(1, preg_match('/#token=([^\s]+)/', $message->getTextBody(), $matches));

        return rawurldecode($matches[1]);
    }

    private function owner(): object
    {
        return $this->database->table('users')->where('account_code', $this->credentials['account_code'])->first();
    }

    private function snapshot(): array
    {
        return [
            $this->owner(), $this->database->table('password_reset_tokens')->orderBy('id')->get()->all(),
            $this->database->table('recovery_codes')->orderBy('id')->get()->all(), $this->database->table('user_sessions')->orderBy('id')->get()->all(),
            $this->database->table('audit_events')->count(), $this->database->table('outbox_events')->orderBy('id')->get()->all(),
        ];
    }

    private function rejected(callable $action, string $field): void
    {
        try {
            $action();
            $this->fail('An unusable Owner recovery attempt must be rejected.');
        } catch (ValidationException $error) {
            $this->assertSame([$field => [__($field === 'recovery_code' ? 'password_recovery.code_rejected' : 'password_recovery.rejected')]], $error->errors());
        }
    }

    private function consume(string $token, ?string $code, string $password = self::NEW_PASSWORD): void
    {
        app(PasswordResetConsumption::class)->consume($token, $password, $code);
    }

    public function test_link_and_code_reset_the_owner_atomically_without_a_session(): void
    {
        $codes = $this->issueCodes();
        $live = $this->session;
        $this->login($second = $this->store(), 1790800040);
        $token = $this->link();
        $request = $this->database->table('password_reset_tokens')->sole();
        $event = $this->database->table('outbox_events')->where('aggregate_id', $request->id)->sole();
        $this->assertSame(PasswordResetRequests::OWNER_EVENT, $event->event_type);
        $this->assertSame(PasswordResetRequests::OWNER_EVENT.':'.$request->id, $event->event_key);
        $this->assertSame('owner', app(PasswordResetToken::class)->purpose($token));
        $sessionsBefore = $this->database->table('user_sessions')->count();

        $this->clock(1790800100);
        // Case, spaces and hyphens are presentation only.
        $this->consume($token, ' '.strtoupper(implode('-', str_split($codes[3], 8))).' ');

        $now = '2026-09-30 20:28:20.000000';
        $owner = $this->owner();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $owner->password_hash));
        $this->assertSame($now, $owner->password_changed_at);
        $this->assertSame('active', $owner->status);
        $this->assertSame($now, $this->database->table('password_reset_tokens')->value('used_at'));
        $used = $this->database->table('recovery_codes')->whereNotNull('used_at')->get();
        $this->assertSame([hash('sha256', $codes[3])], $used->pluck('code_hash')->all());
        $this->assertSame($now, $used->first()->used_at);
        $this->assertSame(9, $this->database->table('recovery_codes')->whereNull('used_at')->whereNull('revoked_at')->count());

        // No session is granted; every earlier one is revoked.
        $this->assertSame($sessionsBefore, $this->database->table('user_sessions')->count());
        $this->assertSame(0, $this->database->table('user_sessions')->whereNull('revoked_at')->count());
        $this->assertSame(['password_reset'], $this->database->table('user_sessions')->pluck('revocation_reason')->unique()->values()->all());
        $this->reject(fn () => app(OwnerSessions::class)->current($live));
        $this->reject(fn () => app(OwnerSessions::class)->current($second));

        $reset = $this->database->table('audit_events')->where('event_type', 'user.password_reset')->sole();
        $this->assertSame((int) $owner->id, (int) $reset->subject_id);
        $this->assertEquals(['password_changed' => true, 'sessions_revoked' => 2, 'reset_tokens_revoked' => 0, 'recovery_code_used' => true], json_decode($reset->after_json, true));
        $this->assertSame(2, $this->database->table('audit_events')->where('event_type', 'session.revoked')->where('occurred_at', $now)->count());
        $notice = $this->database->table('outbox_events')->where('event_type', PasswordResetConsumption::OWNER_NOTICE_EVENT)->sole();
        $this->assertSame(PasswordResetConsumption::OWNER_NOTICE_EVENT.':'.$request->id, $notice->event_key);
        $this->assertSame(0, $this->database->table('outbox_events')->where('event_type', PasswordResetConsumption::NOTICE_EVENT)->count());
        $persisted = json_encode([$this->snapshot(), $this->database->table('audit_events')->get()], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach ([$token, self::NEW_PASSWORD, $this->password, $codes[3]] as $secret) {
            $this->assertStringNotContainsString($secret, $persisted);
        }

        // Neither the link nor the spent code works again; ordinary login needs no code.
        $this->rejected(fn () => $this->consume($token, $codes[4], 'Yet another owner passphrase 2026!'), 'password_recovery');
        $this->assertSame('authenticated', app(OwnerLogin::class)->start($this->store(), $this->credentials['account_code'], self::NEW_PASSWORD, $this->device()));

        // The one generic own-account notice goes to the verified address, without link or secret.
        $this->assertSame(['completed' => 1, 'cancelled' => 0, 'unknown' => 0], app(PasswordResetNoticeDelivery::class)->deliverDue());
        $message = $this->transport->messages[array_key_last($this->transport->messages)];
        $this->assertSame(['owner@example.test'], array_map(fn ($address) => $address->getAddress(), $message->getTo()));
        $this->assertSame(trans('password_recovery.notice_message', [], 'ar'), $message->getTextBody());
        $this->assertStringNotContainsString('token', $message->getTextBody());
    }

    public static function unusableCodes(): array
    {
        return array_map(fn ($case) => [$case], ['missing', 'empty', 'malformed', 'oversized', 'unknown', 'used', 'revoked', 'older-set', 'foreign-owner']);
    }

    #[DataProvider('unusableCodes')]
    public function test_an_unusable_code_is_rejected_without_writes_and_the_link_stays_usable(string $case): void
    {
        $codes = $this->issueCodes();
        $token = $this->link();
        $good = $codes[1];
        $code = match ($case) {
            'missing' => null,
            'empty' => '',
            'malformed' => 'not-a-code',
            'oversized' => str_repeat($codes[0], 5),
            'unknown' => bin2hex(random_bytes(16)),
            'used' => $this->spend($codes[0]),
            'revoked' => $this->revokeAll($codes[0]),
            'older-set' => $codes[0],
            'foreign-owner' => $this->foreignCode(),
        };
        if ($case === 'older-set') {
            // Rotation keeps the link valid (no security field changes) but retires the whole previous set.
            $good = app(OwnerRecoveryCodes::class)->issue($this->session, $this->password)['codes'][0];
        }
        $before = $this->snapshot();
        $this->rejected(fn () => $this->consume($token, $code), 'recovery_code');
        $this->assertEquals($before, $this->snapshot());
        if ($case === 'revoked') {
            return;
        }
        $this->consume($token, $good);
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $this->owner()->password_hash));
    }

    private function spend(string $code): string
    {
        $this->database->table('recovery_codes')->where('code_hash', hash('sha256', $code))->update(['used_at' => DB::raw('UTC_TIMESTAMP(6)')]);

        return $code;
    }

    private function revokeAll(string $code): string
    {
        $this->database->table('recovery_codes')->update(['revoked_at' => DB::raw('UTC_TIMESTAMP(6)')]);

        return $code;
    }

    /** A valid-looking code stored for another user only. */
    private function foreignCode(): string
    {
        $foreign = (array) $this->owner();
        unset($foreign['id']);
        $id = $this->database->table('users')->insertGetId(['account_code' => 'OWN-9999', 'recovery_email' => 'foreign@example.test'] + $foreign);
        $code = bin2hex(random_bytes(16));
        $this->database->table('recovery_codes')->insert([
            'user_id' => $id, 'set_version' => 1, 'code_hash' => hash('sha256', $code), 'created_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);

        return $code;
    }

    public function test_only_the_newest_set_counts_even_if_an_older_code_is_still_unused_and_unrevoked(): void
    {
        $older = $this->issueCodes();
        // A newer set inserted directly, leaving the older set untouched (issuance would have revoked it).
        $newer = [];
        foreach (range(1, 3) as $index) {
            $newer[] = $code = bin2hex(random_bytes(16));
            $this->database->table('recovery_codes')->insert([
                'user_id' => $this->owner()->id, 'set_version' => 2, 'code_hash' => hash('sha256', $code), 'created_at' => DB::raw('UTC_TIMESTAMP(6)'),
            ]);
        }
        $this->assertSame(10, $this->database->table('recovery_codes')->where('set_version', 1)->whereNull('used_at')->whereNull('revoked_at')->count());
        $token = $this->link();
        $before = $this->snapshot();
        $this->rejected(fn () => $this->consume($token, $older[0]), 'recovery_code');
        $this->assertEquals($before, $this->snapshot());
        $this->consume($token, $newer[0]);
        $this->assertSame([hash('sha256', $newer[0])], $this->database->table('recovery_codes')->whereNotNull('used_at')->pluck('code_hash')->all());
    }

    public function test_failure_after_the_code_is_spent_rolls_back_everything_and_the_same_link_and_code_work(): void
    {
        $codes = $this->issueCodes();
        $token = $this->link();
        $this->clock(1790800100);
        $before = $this->snapshot();
        $armed = true;
        // The notice row is the last write, after the link, code, password, sessions and audits.
        $this->database->beforeExecuting(function (string $query) use (&$armed): void {
            if ($armed && str_starts_with($query, 'insert into `outbox_events`')) {
                $armed = false;
                throw new RuntimeException('Injected notice failure.');
            }
        });
        try {
            $this->consume($token, $codes[0]);
            $this->fail('Persistence failure must propagate.');
        } catch (RuntimeException $error) {
            $this->assertSame('Injected notice failure.', $error->getMessage());
        }
        $this->assertFalse($armed);
        $this->assertSame(0, $this->database->transactionLevel());
        $this->assertEquals($before, $this->snapshot());
        $this->assertSame(0, $this->database->table('recovery_codes')->whereNotNull('used_at')->count());

        $this->consume($token, $codes[0]);
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $this->owner()->password_hash));
        $this->assertSame(1, $this->database->table('recovery_codes')->whereNotNull('used_at')->count());
        $this->assertSame(1, $this->database->table('outbox_events')->where('event_type', PasswordResetConsumption::OWNER_NOTICE_EVENT)->count());
    }

    public static function unusableLinks(): array
    {
        return array_map(fn ($case) => [$case], ['staff-purpose', 'password-changed', 'suspended', 'email-changed', 'expired', 'rotated-key']);
    }

    #[DataProvider('unusableLinks')]
    public function test_an_unusable_owner_link_is_rejected_even_with_a_valid_code(string $case): void
    {
        $codes = $this->issueCodes();
        $token = $this->link();
        $owners = $this->database->table('users')->where('account_code', $this->credentials['account_code']);
        match ($case) {
            // Authentic and correctly bound to the Owner's fingerprint, but minted for the staff purpose.
            'staff-purpose' => $this->database->table('password_reset_tokens')->update(['token_hash' => ($forged = app(PasswordResetToken::class)->mint(
                'staff', app(OwnerSessions::class)->fingerprint(app(OwnerSessions::class)->owners()->where('users.id', $this->owner()->id)->first())))['hash']]),
            'password-changed' => $owners->update(['password_hash' => Hash::make('Another owner passphrase 2026!')]),
            'suspended' => $owners->update(['status' => 'suspended']),
            'email-changed' => $owners->update(['recovery_email' => 'other@example.test']),
            'expired' => $this->clock(1790800930),
            'rotated-key' => $this->rotateKey(),
        };
        $before = $this->snapshot();
        $this->rejected(fn () => $this->consume($forged['token'] ?? $token, $codes[0]), 'password_recovery');
        $this->assertEquals($before, $this->snapshot());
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

    public function test_staff_and_owner_entry_points_and_events_never_cross(): void
    {
        $this->activeStaff();
        $this->mailer();
        // No backup set yet: the Owner link would be unusable, so none is queued.
        app(PasswordResetRequests::class)->requestOwner($this->credentials['account_code']);
        // Each entry point ignores the other subject's account code.
        app(PasswordResetRequests::class)->requestOwner($this->staff['account_code']);
        app(PasswordResetRequests::class)->request($this->credentials['account_code']);
        $this->assertSame(0, $this->database->table('password_reset_tokens')->count());

        $this->codes = app(OwnerRecoveryCodes::class)->issue($this->session, $this->password)['codes'];
        app(PasswordResetRequests::class)->requestOwner($this->credentials['account_code']);
        app(PasswordResetRequests::class)->request($this->staff['account_code']);
        $events = $this->database->table('outbox_events')->orderBy('id')->get();
        $this->assertSame([PasswordResetRequests::OWNER_EVENT, PasswordResetRequests::EVENT], $events->pluck('event_type')->all());
        // Swap the subjects of both events: each must be cancelled, never minted for the wrong account.
        foreach ($events as $index => $event) {
            $type = $index === 0 ? PasswordResetRequests::EVENT : PasswordResetRequests::OWNER_EVENT;
            $this->database->table('outbox_events')->where('id', $event->id)->update(['event_type' => $type, 'event_key' => $type.':'.$event->aggregate_id]);
        }
        $this->assertSame(['completed' => 0, 'cancelled' => 2, 'unknown' => 0], app(PasswordResetDelivery::class)->deliverDue());
        $this->assertCount(0, $this->transport->messages);
        $this->assertSame(2, $this->database->table('password_reset_tokens')->whereNotNull('revoked_at')->whereNull('token_hash')->count());

        // A staff link re-minted for the owner purpose is still the staff account's link: rejected even with an Owner code.
        $this->clock(1790800100);
        app(PasswordResetRequests::class)->request($this->staff['account_code']);
        $this->assertSame(['completed' => 1, 'cancelled' => 0, 'unknown' => 0], app(PasswordResetDelivery::class)->deliverDue());
        $staffUser = $this->database->table('users')->where('id', $this->staff['id'])->first();
        $forged = app(PasswordResetToken::class)->mint('owner', app(StaffSessions::class)->fingerprint($staffUser));
        $this->database->table('password_reset_tokens')->whereNull('revoked_at')->update(['token_hash' => $forged['hash']]);
        $before = $this->snapshot();
        $this->rejected(fn () => $this->consume($forged['token'], $this->codes[0]), 'password_recovery');
        $this->assertEquals($before, $this->snapshot());
    }

    public function test_spent_set_queues_no_link_and_new_requests_revoke_older_owner_links(): void
    {
        $codes = $this->issueCodes();
        $first = $this->link();
        $this->clock(1790800100);
        $second = $this->link();
        $this->rejected(fn () => $this->consume($first, $codes[0]), 'password_recovery');
        $this->assertSame(1, $this->database->table('password_reset_tokens')->whereNotNull('revoked_at')->count());

        $this->database->table('recovery_codes')->update(['used_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $this->clock(1790800200);
        app(PasswordResetRequests::class)->requestOwner($this->credentials['account_code']);
        $this->assertSame(2, $this->database->table('password_reset_tokens')->count());
        $this->rejected(fn () => $this->consume($second, $codes[0]), 'recovery_code');
    }

    public function test_command_delivers_owner_links_and_notices_with_counts_only(): void
    {
        $codes = $this->issueCodes();
        $this->mailer();
        app(PasswordResetRequests::class)->requestOwner($this->credentials['account_code']);
        $this->artisan('identity:deliver-password-recovery', ['--limit' => 5])
            ->expectsOutput('{"links":{"completed":1,"cancelled":0,"unknown":0},"notices":{"completed":0,"cancelled":0,"unknown":0}}')
            ->assertExitCode(0);
        $this->assertSame(1, preg_match('/#token=([^\s]+)/', $this->transport->messages[0]->getTextBody(), $matches));
        $this->consume(rawurldecode($matches[1]), $codes[0]);
        $this->artisan('identity:deliver-password-recovery')
            ->expectsOutput('{"links":{"completed":0,"cancelled":0,"unknown":0},"notices":{"completed":1,"cancelled":0,"unknown":0}}')
            ->assertExitCode(0);
        $this->assertCount(2, $this->transport->messages);

        // A transport that is not the guarded SMTP refuses before any claim, with a fixed error only.
        $this->clock(1790800200);
        app(PasswordResetRequests::class)->requestOwner($this->credentials['account_code']);
        config()->set('mail.default', 'log');
        $this->artisan('identity:deliver-password-recovery')->expectsOutputToContain('email_delivery_unavailable')->assertExitCode(1);
        $this->assertSame('queued', $this->database->table('outbox_events')->orderByDesc('id')->value('state'));
    }

    /**
     * Real PHP consumers (real crypto, HIBP boundary faked) block on the Owner's user lock held here. $whileBlocked runs
     * once every consumer waits at FOR UPDATE; its writes are then committed before the consumers continue.
     *
     * @param  list<array{0: string, 1: string}>  $attempts  [password, code] pairs
     * @return list<string> sorted outcomes, 'changed' or 'rejected'
     */
    private function consumeWhileOwnerLocked(string $token, array $attempts, ?callable $whileBlocked = null): array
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
            Illuminate\Support\Facades\Date::setTestNow(Illuminate\Support\Facades\Date::createFromTimestampUTC(1790800100));
            Illuminate\Support\Facades\DB::connection('mariadb')->statement('SET timestamp = 1790800100');
            try {
                $app->make(App\Identity\PasswordResetConsumption::class)->consume(getenv('CRM_RESET_TOKEN'), getenv('CRM_RESET_PASSWORD'), getenv('CRM_RESET_CODE'));
                echo 'changed';
            } catch (Illuminate\Validation\ValidationException) {
                echo 'rejected';
            }
            PHP;
        $processes = [];
        $outcomes = [];
        $this->database->beginTransaction();
        $this->database->table('users')->where('id', $this->owner()->id)->lockForUpdate()->first();
        try {
            foreach ($attempts as [$password, $code]) {
                $process = new Process([PHP_BINARY, '-r', $script], base_path(), [
                    'APP_KEY' => config('app.key'), 'CRM_RESET_TOKEN' => $token, 'CRM_RESET_PASSWORD' => $password, 'CRM_RESET_CODE' => $code,
                ], null, 30);
                $process->start();
                $processes[] = $process;
            }
            $deadline = microtime(true) + 15;
            while ((int) $this->database->selectOne("SELECT COUNT(*) AS waiting FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND DB = 'crm_ci_test' AND INFO LIKE '%for update%'")->waiting < count($attempts)) {
                if (microtime(true) >= $deadline) {
                    $this->fail('Every consumer must reach the user lock.');
                }
                usleep(10000);
            }
            if ($whileBlocked !== null) {
                $whileBlocked();
            }
            $this->database->commit();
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

    public function test_competing_consumers_spend_one_link_and_one_code_exactly_once(): void
    {
        $codes = $this->issueCodes();
        $token = $this->link();
        $this->clock(1790800100);
        $passwords = [self::NEW_PASSWORD, 'Another recovered owner passphrase 2026!'];
        $this->assertSame(['changed', 'rejected'], $this->consumeWhileOwnerLocked($token, [[$passwords[0], $codes[0]], [$passwords[1], $codes[1]]]));
        $this->assertCount(1, array_filter($passwords, fn (string $password) => Hash::check($password, $this->owner()->password_hash)));
        $this->assertSame(1, $this->database->table('recovery_codes')->whereNotNull('used_at')->count());
        $this->assertSame(1, $this->database->table('audit_events')->where('event_type', 'user.password_reset')->count());
        $this->assertSame(1, $this->database->table('outbox_events')->where('event_type', PasswordResetConsumption::OWNER_NOTICE_EVENT)->count());
    }

    public function test_code_revocation_committed_while_a_consumer_waits_fails_closed(): void
    {
        $codes = $this->issueCodes();
        $token = $this->link();
        $this->clock(1790800100);
        $before = $this->owner()->password_hash;
        // The consumer's unlocked pre-check passed; revoking the set (what rotation does to it) lands before its locked recheck.
        $outcomes = $this->consumeWhileOwnerLocked($token, [[self::NEW_PASSWORD, $codes[0]]], function (): void {
            $this->database->table('recovery_codes')->update(['revoked_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        });
        $this->assertSame(['rejected'], $outcomes);
        $this->assertSame($before, $this->owner()->password_hash);
        $this->assertSame(0, $this->database->table('recovery_codes')->whereNotNull('used_at')->count());
        $this->assertNull($this->database->table('password_reset_tokens')->value('used_at'));
        $this->assertSame(0, $this->database->table('audit_events')->where('event_type', 'user.password_reset')->count());
    }
}
