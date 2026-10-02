<?php

namespace Tests\Feature;

use App\Identity\FirstOwnerBootstrap;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class FirstOwnerOnboardingHttpTest extends TestCase
{
    private ConnectionInterface $database;

    private array $credentials;

    private int $counterBefore;

    private string $password;

    private string $sessionDirectory;

    private ?string $sessionCookie = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('CRM_MARIADB_TEST') !== '1') {
            $this->markTestSkipped('Onboarding HTTP persistence requires isolated MariaDB CI.');
        }
        $this->assertSame('crm_ci_test', getenv('CRM_MARIADB_DATABASE'));
        $this->assertSame(getenv('CRM_MARIADB_DATABASE'), getenv('DB_DATABASE'));
        config()->set('database.connections.mariadb', array_merge(config('database.connections.mariadb'), [
            'url' => null, 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'crm_ci_test',
            'username' => getenv('CRM_MARIADB_USERNAME'), 'password' => getenv('CRM_MARIADB_PASSWORD'),
            'unix_socket' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
        ]));
        config()->set('hashing.argon.memory', 1024);
        config()->set('hashing.argon.time', 1);
        config()->set('onboarding.http_enabled', true);
        config()->set('app.debug', false);
        config()->set('session.driver', 'file');
        config()->set('session.http_only', true);
        config()->set('session.encrypt', false);
        $this->sessionDirectory = sys_get_temp_dir().'/crm-onboarding-http-'.bin2hex(random_bytes(12));
        mkdir($this->sessionDirectory, 0700);
        config()->set('session.files', $this->sessionDirectory);
        // Exercise the real web CSRF path, not Laravel's default unit-test exemption.
        $this->app->instance('env', 'local');
        DB::purge('mariadb');
        $this->database = DB::connection('mariadb');
        foreach (['users', 'roles', 'recovery_email_changes', 'outbox_events', 'user_totp_credentials', 'recovery_codes'] as $table) {
            $this->assertSame(0, $this->database->table($table)->count());
        }
        $this->clock(1790800000);
        $this->counterBefore = (int) $this->database->table('account_code_sequences')->where('namespace', 'OWN')->value('next_value');
        $this->credentials = app(FirstOwnerBootstrap::class)->create('crm_ci_test', 'مالك', 'Owner', 'owner@example.test', 'ar');
        $this->password = ' كلمة عربية '.bin2hex(random_bytes(12));
        Http::preventStrayRequests();
        Http::fake(['api.pwnedpasswords.com/*' => Http::response(str_repeat('A', 35).':0')]);
        Mail::fake();
        $this->readPage('/onboarding/login?lang=en')->assertOk();
    }

    protected function tearDown(): void
    {
        if (isset($this->credentials)) {
            foreach (['audit_events', 'user_status_changes', 'user_sessions', 'recovery_codes', 'user_totp_credentials', 'outbox_events', 'recovery_email_changes'] as $table) {
                $this->database->table($table)->delete();
            }
            $this->database->table('owner_bootstrap')->update(['owner_user_id' => null, 'completed_at' => null]);
            $this->database->table('users')->delete();
            $this->database->table('roles')->delete();
            $this->database->table('account_code_sequences')->where('namespace', 'OWN')->update(['next_value' => $this->counterBefore]);
            $this->database->statement('SET timestamp = 0');
        }
        if (isset($this->sessionDirectory)) {
            foreach (glob($this->sessionDirectory.'/*') as $file) {
                unlink($file);
            }
            rmdir($this->sessionDirectory);
        }
        Date::setTestNow();
        parent::tearDown();
    }

    private function clock(int $seconds): void
    {
        $this->database->statement('SET timestamp = '.$seconds);
        Date::setTestNow(Date::createFromTimestampUTC($seconds));
    }

    private function postForm(string $path, array $data = []): TestResponse
    {
        $id = $this->sessionCookie ?? session()->getId();
        $token = session()->token();
        $this->withCookie(config('session.cookie'), $id);
        $this->resetSessionStore();
        $response = $this->post((str_starts_with($path, '/') ? $path : '/onboarding/'.$path).'?lang=en', $data + ['_token' => $token]);
        $this->sessionCookie = $response->getCookie(config('session.cookie'))->getValue();

        return $response;
    }

    private function getStep(): TestResponse
    {
        return $this->readPage('/onboarding?lang=en');
    }

    private function resetSessionStore(): void
    {
        app('session')->forgetDrivers();
        app()->forgetInstance('session.store');
        // Laravel's redirect singleton retains the previous store in a multi-request test.
        app('redirect')->setSession(app('session.store'));
    }

    private function readPage(string $path, ?string $cookie = null): TestResponse
    {
        $this->withCookie(config('session.cookie'), $cookie ?? $this->sessionCookie ?? session()->getId());
        $this->resetSessionStore();
        $writes = [];
        DB::listen(function (QueryExecuted $query) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete|replace|alter|create|drop|truncate)\b/i', $query->sql)) {
                $writes[] = $query->sql;
            }
        });
        $response = $this->get($path);
        $this->sessionCookie = $response->getCookie(config('session.cookie'))->getValue();
        $this->assertSame([], $writes, 'GET pages must not write business data.');

        return $response;
    }

    private function passwordAndEmail(): void
    {
        $before = session()->getId();
        $this->postForm('login', ['account_code' => $this->credentials['account_code'], 'password' => $this->credentials['temporary_password']])->assertRedirect();
        $this->assertNotSame($before, session()->getId());
        $this->assertStringContainsString('first_owner_onboarding', file_get_contents($this->sessionDirectory.'/'.session()->getId()));
        $this->getStep()->assertOk()->assertSee('Change password');
        $this->postForm('password', ['temporary_password' => $this->credentials['temporary_password'], 'password' => $this->password])->assertRedirect();
        $this->getStep()->assertOk()->assertSee('Verify your email');
        $this->postForm('email/request')->assertRedirect()->assertSessionHas('status');
        $this->assertSame(1, $this->database->table('outbox_events')->where('state', 'queued')->count());
        Mail::assertNothingSent();
        // Explicit delivery fixture: this test does not execute live SMTP or its hard-disabled command.
        $token = bin2hex(random_bytes(32));
        $this->database->table('recovery_email_changes')->update([
            'verification_token_hash' => hash('sha256', $token), 'expires_at' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 900 SECOND'),
        ]);
        $before = session()->getId();
        $this->postForm('email/verify', ['token' => $token])->assertRedirect();
        $this->assertNotSame($before, session()->getId());
        $this->getStep()->assertOk()->assertSee('Generate setup key');
        $this->assertNoStoredSecrets([$token, $this->password, $this->credentials['temporary_password']]);
    }

    private function assertNoStoredSecrets(array $secrets): void
    {
        $this->assertFalse(session()->has('_old_input'));
        $stored = json_encode(session()->all());
        foreach (glob($this->sessionDirectory.'/*') as $file) {
            $stored .= file_get_contents($file);
        }
        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
        }
        $this->assertFalse((bool) array_filter(array_keys(session()->all()), fn ($key) => str_starts_with($key, 'login_web_')));
        $this->assertGuest();
    }

    private function setupKey(): string
    {
        $response = $this->postForm('totp/begin')->assertOk()->assertHeader('Referrer-Policy', 'no-referrer');
        $secret = Crypt::decryptString($this->database->table('user_totp_credentials')->value('secret_ciphertext'));
        $response->assertSee($secret)->assertSee('otpauth://totp/', false)->assertDontSee('<img', false);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString($secret, json_encode($response->headers->all()));
        $this->assertNoStoredSecrets([$secret]);
        $this->getStep()->assertOk()->assertDontSee($secret)->assertSee('Replace unconfirmed key');

        return $secret;
    }

    private function code(string $secret): string
    {
        return (new Google2FA)->oathTotp($secret, intdiv(Date::now()->getTimestamp(), 30));
    }

    private function displayedCodes(TestResponse $response): array
    {
        preg_match_all('/<li>([0-9a-f]{32})<\/li>/', $response->getContent(), $matches);
        $this->assertCount(10, $matches[1]);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertNoStoredSecrets($matches[1]);
        foreach ($matches[1] as $raw) {
            $this->assertStringNotContainsString($raw, json_encode($response->headers->all()));
        }

        return $matches[1];
    }

    public function test_full_restricted_http_flow_never_activates_or_grants_owner_access(): void
    {
        $this->passwordAndEmail();
        $secret = $this->setupKey();
        $response = $this->postForm('totp/confirm', ['code' => $this->code($secret)])->assertOk();
        $codes = $this->displayedCodes($response);
        $this->getStep()->assertOk()->assertSee('Did the code display fail?')->assertDontSee($codes[0]);
        $this->postForm('totp/confirm', ['code' => $this->code($secret)])->assertRedirect()->assertSessionHasErrors('totp');
        $this->postForm('totp/acknowledge', ['set_version' => '1'])->assertRedirect();
        $this->getStep()->assertOk()->assertSee('Setup complete')->assertSee('activation pending');
        $this->assertSame('pending_first_login', $this->database->table('users')->value('status'));
        $this->assertNoStoredSecrets([$secret, ...$codes]);
        $this->postForm('logout')->assertRedirect();
        $this->assertFalse(session()->has('first_owner_onboarding'));
    }

    public function test_explicit_http_activation_requires_completed_setup_and_does_not_issue_login(): void
    {
        $this->passwordAndEmail();
        $this->postForm('activate')->assertRedirect()->assertSessionHasErrors('totp');
        $this->assertSame('pending_first_login', $this->database->table('users')->value('status'));
        $secret = $this->setupKey();
        $this->displayedCodes($this->postForm('totp/confirm', ['code' => $this->code($secret)])->assertOk());
        $this->postForm('totp/acknowledge', ['set_version' => '1'])->assertRedirect();
        $this->getStep()->assertOk()->assertSee('Activate account');
        $this->postForm('activate')->assertRedirect(route('login', ['lang' => 'en']));
        $this->assertSame('active', $this->database->table('users')->value('status'));
        $this->assertFalse(session()->has('first_owner_onboarding'));
        $this->assertFalse(session()->has('owner_session'));
        $this->assertSame(0, $this->database->table('user_sessions')->count());
        $this->assertSame(1, $this->database->table('audit_events')->where('event_type', 'user.activated')->count());
        $this->getStep()->assertRedirect(route('onboarding.login', ['lang' => 'en']));
        $this->postForm('/login', ['account_code' => $this->credentials['account_code'], 'password' => $this->password])->assertRedirect();
        $this->postForm('/login/verify', ['code' => $this->code($secret)])->assertRedirect()->assertSessionHasErrors('totp');
        $this->clock(1790800030);
        $this->postForm('/login/verify', ['code' => $this->code($secret)])->assertRedirect(route('owner.home', ['lang' => 'en']));
        $this->withCookie(config('session.cookie'), $this->sessionCookie);
        $this->resetSessionStore();
        $this->get('/owner?lang=en')->assertOk()->assertSee($this->credentials['account_code']);
    }

    public function test_reissue_and_stale_ack_are_wired_without_secret_flash(): void
    {
        $this->passwordAndEmail();
        $secret = $this->setupKey();
        $first = $this->displayedCodes($this->postForm('totp/confirm', ['code' => $this->code($secret)])->assertOk());
        $wrongPassword = bin2hex(random_bytes(16));
        $this->postForm('totp/recovery-codes', ['password' => $wrongPassword, 'code' => $this->code($secret)])
            ->assertRedirect()->assertSessionHasErrors('credentials');
        $this->assertNoStoredSecrets([$wrongPassword, $secret, ...$first]);
        $this->clock(1790800030);
        $second = $this->displayedCodes($this->postForm('totp/recovery-codes', ['password' => $this->password, 'code' => $this->code($secret)])->assertOk());
        $this->assertSame([], array_intersect($first, $second));
        $this->postForm('totp/acknowledge', ['set_version' => '1'])->assertRedirect()->assertSessionHasErrors('totp');
        $this->assertNull($this->database->table('user_totp_credentials')->value('recovery_codes_acknowledged_at'));
        $this->postForm('totp/acknowledge', ['set_version' => '2'])->assertRedirect();
        $this->getStep()->assertSee('Setup complete');
        $this->clock(1790800060);
        $this->postForm('totp/recovery-codes', ['password' => $this->password, 'code' => $this->code($secret)])->assertRedirect()->assertSessionHasErrors('totp');
    }

    public function test_expired_proof_redirects_to_login_without_deleting_saved_progress(): void
    {
        $this->passwordAndEmail();
        $secret = $this->setupKey();
        $this->clock(1790800900);
        $this->postForm('totp/confirm', ['code' => $this->code($secret)])
            ->assertRedirect(route('onboarding.login', ['lang' => 'en']))->assertSessionHasErrors('onboarding');
        $this->assertFalse(session()->has('first_owner_onboarding'));
        $this->assertSame(1, $this->database->table('user_totp_credentials')->count());
        $this->assertNotNull($this->database->table('users')->value('recovery_email_verified_at'));
        $this->assertSame('pending_first_login', $this->database->table('users')->value('status'));
    }

    public function test_wrong_password_is_not_flashed_and_account_limit_is_enforced(): void
    {
        $wrongPassword = bin2hex(random_bytes(16));
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postForm('login', ['account_code' => $this->credentials['account_code'], 'password' => $wrongPassword])
                ->assertRedirect()->assertSessionHasErrors('credentials');
            $this->assertSame($attempt, (int) $this->database->table('users')->value('failed_login_attempts'));
            $this->assertNoStoredSecrets([$wrongPassword]);
        }
        $this->postForm('login', ['account_code' => $this->credentials['account_code'], 'password' => $this->credentials['temporary_password']])
            ->assertRedirect()->assertSessionHasErrors('credentials');
        $this->assertNotNull($this->database->table('users')->value('locked_until'));
        $this->assertFalse(session()->has('first_owner_onboarding'));
    }

    public function test_password_failure_and_bad_email_token_do_not_flash_and_get_does_not_consume(): void
    {
        $this->postForm('login', ['account_code' => $this->credentials['account_code'], 'password' => $this->credentials['temporary_password']])->assertRedirect();
        $this->postForm('password', ['temporary_password' => $this->credentials['temporary_password'], 'password' => 'short'])
            ->assertRedirect()->assertSessionHasErrors('password');
        $this->assertNoStoredSecrets(['short', $this->credentials['temporary_password']]);
        $this->postForm('password', ['temporary_password' => $this->credentials['temporary_password'], 'password' => $this->password])->assertRedirect();
        $this->postForm('email/request')->assertRedirect();
        $before = $this->database->table('recovery_email_changes')->first();
        $this->readPage('/onboarding/email/verify?lang=en')->assertOk();
        $this->assertEquals($before, $this->database->table('recovery_email_changes')->first());
        $raw = bin2hex(random_bytes(32));
        $this->postForm('email/verify', ['token' => $raw])->assertRedirect()->assertSessionHasErrors('email_verification');
        $this->assertNoStoredSecrets([$raw]);
        $this->assertNull($this->database->table('users')->value('recovery_email_verified_at'));
    }

    public function test_verification_in_fresh_browser_invalidates_old_browser_proof(): void
    {
        $this->postForm('login', ['account_code' => $this->credentials['account_code'], 'password' => $this->credentials['temporary_password']])->assertRedirect();
        $this->postForm('password', ['temporary_password' => $this->credentials['temporary_password'], 'password' => $this->password])->assertRedirect();
        $this->postForm('email/request')->assertRedirect();
        $desktopId = session()->getId();
        $token = bin2hex(random_bytes(32));
        $this->database->table('recovery_email_changes')->update([
            'verification_token_hash' => hash('sha256', $token), 'expires_at' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 900 SECOND'),
        ]);
        $this->readPage('/onboarding/login?lang=en', bin2hex(random_bytes(20)))->assertOk();
        $this->postForm('login', ['account_code' => $this->credentials['account_code'], 'password' => $this->password])->assertRedirect();
        $this->assertNotSame($desktopId, session()->getId());
        $this->postForm('email/verify', ['token' => $token])->assertRedirect();
        $this->getStep()->assertOk()->assertSee('Generate setup key');
        $this->readPage('/onboarding?lang=en', $desktopId)
            ->assertRedirect(route('onboarding.login', ['lang' => 'en']))->assertSessionHasErrors('onboarding');
        $this->assertFalse(session()->has('first_owner_onboarding'));
        $this->assertNoStoredSecrets([$token, $this->password]);
    }

    public function test_progress_exposes_lock_expiry_and_disabled_state_without_secret_or_reset(): void
    {
        $this->passwordAndEmail();
        $secret = $this->setupKey();
        $this->database->table('user_totp_credentials')->update([
            'failed_attempts' => 5, 'locked_until' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 900 SECOND'),
        ]);
        $this->getStep()->assertOk()->assertSee('Verification is locked')->assertDontSee($secret);
        $this->assertSame(5, (int) $this->database->table('user_totp_credentials')->value('failed_attempts'));
        $this->clock(1790800900);
        $this->postForm('login', ['account_code' => $this->credentials['account_code'], 'password' => $this->password])->assertRedirect();
        $this->getStep()->assertOk()->assertSee('previous setup key expired')->assertDontSee($secret);
        $this->database->table('user_totp_credentials')->update(['disabled_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $this->getStep()->assertOk()->assertSee('Authenticator setup is unavailable')->assertDontSee($secret);
    }
}
