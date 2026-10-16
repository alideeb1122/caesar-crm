<?php

namespace Tests\Feature;

use App\Identity\OwnerRecoveryCodes;
use App\Identity\PasswordResetDelivery;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\StaffSetupTestCase;
use Tests\Support\StaffVerificationTransport;

/** Public recovery over real HTTP: CSRF, file sessions, MariaDB and services; only SMTP and HIBP are boundary fakes. */
class PasswordRecoveryHttpTest extends StaffSetupTestCase
{
    private const NEW_PASSWORD = 'A recovered passphrase over HTTP 2026!';

    private StaffVerificationTransport $transport;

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

    private function startHttp(): void
    {
        config()->set('mail.default', 'smtp');
        config()->set('mail.mailers.smtp', ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 2525, 'timeout' => 30]);
        config()->set('app.url', 'https://crm.example.test');
        $this->transport = new StaffVerificationTransport;
        Mail::mailer('smtp')->setSymfonyTransport($this->transport);
        $this->enableHttp();
    }

    private function deliver(): string
    {
        $this->assertSame(['completed' => 1, 'cancelled' => 0, 'unknown' => 0], app(PasswordResetDelivery::class)->deliverDue());
        $message = $this->transport->messages[array_key_last($this->transport->messages)];
        $this->assertSame(1, preg_match('/#token=([^\s]+)/', $message->getTextBody(), $matches));

        return rawurldecode($matches[1]);
    }

    private function requestLink(string $accountCode, string $locale = 'ar'): void
    {
        $this->httpRequest('/password/forgot?lang='.$locale)->assertOk();
        $this->httpRequest('/password/forgot?lang='.$locale, ['account_code' => $accountCode])
            ->assertRedirect(route('password.forgot', ['lang' => $locale]));
    }

    private function submitReset(array $input, string $locale = 'ar'): TestResponse
    {
        return $this->assertPrivate($this->httpRequest('/password/reset?lang='.$locale, $input));
    }

    private function assertPrivate(TestResponse $response): TestResponse
    {
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        return $response->assertHeader('Referrer-Policy', 'no-referrer');
    }

    private function assertNotStored(array $secrets): void
    {
        foreach (glob($this->sessionDirectory.'/*') as $file) {
            $saved = file_get_contents($file);
            $this->assertStringNotContainsString('_old_input', $saved);
            foreach ($secrets as $secret) {
                $this->assertStringNotContainsString($secret, $saved);
            }
        }
    }

    private function staffPassword(): string
    {
        return $this->database->table('users')->where('id', $this->staff['id'])->value('password_hash');
    }

    #[DataProvider('locales')]
    public function test_staff_recovers_by_link_only_with_retry_and_without_session_or_stored_secrets(string $locale): void
    {
        $this->activeStaff();
        $this->startHttp();
        $direction = $locale === 'ar' ? 'rtl' : 'ltr';
        $this->assertPrivate($this->httpRequest('/password/forgot?lang='.$locale)->assertOk()->assertSee('dir="'.$direction.'"', false));
        $this->requestLink($this->staff['account_code'], $locale);
        $this->httpRequest('/password/forgot?lang='.$locale)->assertOk()->assertSee(trans('password_recovery.request_queued', [], $locale));
        $token = $this->deliver();

        // The fragment never reaches the server; a query token is neither echoed nor consumed by GET.
        $this->httpRequest('/password/reset?lang='.$locale.'&token='.rawurlencode($token))->assertOk()
            ->assertSee('dir="'.$direction.'"', false)->assertDontSee($token, false);
        $this->assertNull($this->database->table('password_reset_tokens')->value('used_at'));

        $weak = 'weak-'.bin2hex(random_bytes(3));
        $this->submitReset(['token' => $token, 'password' => $weak, 'password_confirmation' => $weak], $locale)->assertStatus(422)
            ->assertSee(trans('password_policy.too_short', [], $locale))->assertSee('value="'.$token.'"', false)->assertDontSee($weak);
        $this->submitReset(['token' => $token, 'password' => self::NEW_PASSWORD, 'password_confirmation' => self::NEW_PASSWORD.'x'], $locale)->assertStatus(422)
            ->assertSee('value="'.$token.'"', false)->assertDontSee(self::NEW_PASSWORD);
        $this->assertTrue(Hash::check(self::PASSWORD, $this->staffPassword()));

        // A staff link ignores the Owner-only field.
        $this->submitReset(['token' => $token, 'password' => self::NEW_PASSWORD, 'password_confirmation' => self::NEW_PASSWORD, 'recovery_code' => ''], $locale)
            ->assertRedirect(route('password.done', ['lang' => $locale]));
        $this->httpRequest('/password/done?lang='.$locale)->assertOk()->assertSee(trans('password_recovery.done_title', [], $locale));
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $this->staffPassword()));
        $this->assertSame(0, $this->database->table('user_sessions')->where('user_id', $this->staff['id'])->whereNull('revoked_at')->count());
        $this->httpRequest('/staff?lang='.$locale)->assertRedirect(route('login', ['lang' => $locale]));
        $this->submitReset(['token' => $token, 'password' => 'Yet another passphrase 2026!', 'password_confirmation' => 'Yet another passphrase 2026!'], $locale)
            ->assertStatus(422)->assertSee(trans('password_recovery.rejected', [], $locale));
        $this->assertNotStored([$token, $weak, self::NEW_PASSWORD, self::PASSWORD]);
    }

    public function test_owner_needs_the_link_and_a_backup_code_and_gets_no_session(): void
    {
        $this->login($this->session, 1790800030);
        $codes = app(OwnerRecoveryCodes::class)->issue($this->session, $this->password)['codes'];
        $this->startHttp();
        $this->requestLink($this->credentials['account_code']);
        $token = $this->deliver();
        $input = ['token' => $token, 'password' => self::NEW_PASSWORD, 'password_confirmation' => self::NEW_PASSWORD];

        $this->submitReset($input)->assertStatus(422)->assertSee(trans('password_recovery.code_rejected', [], 'ar'))->assertSee('value="'.$token.'"', false);
        $this->submitReset($input + ['recovery_code' => bin2hex(random_bytes(16))])->assertStatus(422)->assertSee(trans('password_recovery.code_rejected', [], 'ar'));
        $this->submitReset($input + ['recovery_code' => strtoupper($codes[0])])->assertRedirect(route('password.done', ['lang' => 'ar']));

        $owner = $this->database->table('users')->where('account_code', $this->credentials['account_code'])->first();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $owner->password_hash));
        $this->assertSame(1, $this->database->table('recovery_codes')->whereNotNull('used_at')->count());
        $this->assertSame(0, $this->database->table('user_sessions')->whereNull('revoked_at')->count());
        $this->httpRequest('/owner')->assertRedirect(route('login', ['lang' => 'ar']));
        $this->assertNotStored([$token, $codes[0], strtoupper($codes[0]), self::NEW_PASSWORD]);
    }

    public function test_request_answer_is_generic_and_throttled_by_ip_and_hashed_account(): void
    {
        $this->activeStaff();
        $this->startHttp();
        $answers = [];
        // Unknown, ineligible Owner (no backup set), eligible staff, then the same staff inside the 60-second cap.
        foreach (['OWN-0000', $this->credentials['account_code'], $this->staff['account_code'], $this->staff['account_code'], 'CR-1'] as $code) {
            $this->httpRequest('/password/forgot');
            $response = $this->httpRequest('/password/forgot', ['account_code' => $code]);
            $answers[] = [$response->status(), $response->headers->get('Location')];
            $this->httpRequest('/password/forgot')->assertSee(trans('password_recovery.request_queued', [], 'ar'));
        }
        $this->assertCount(1, array_unique($answers, SORT_REGULAR));
        $this->assertSame(1, $this->database->table('password_reset_tokens')->count());
        $this->assertSame(2, RateLimiter::attempts('password-recovery:request-account:'.hash('sha256', $this->staff['account_code'])));

        // After ten requests from one address, an otherwise allowed request is silently skipped.
        foreach (range(1, 5) as $index) {
            $this->httpRequest('/password/forgot', ['account_code' => 'OWN-'.$index])->assertRedirect(route('password.forgot', ['lang' => 'ar']));
        }
        $this->clock(1790800100);
        $this->httpRequest('/password/forgot', ['account_code' => $this->staff['account_code']])->assertRedirect(route('password.forgot', ['lang' => 'ar']));
        $this->assertSame(1, $this->database->table('password_reset_tokens')->count());
        $this->assertNotStored([$this->staff['account_code']]);
    }

    public function test_attempts_per_link_are_bounded_including_wrong_owner_codes(): void
    {
        $this->login($this->session, 1790800030);
        $codes = app(OwnerRecoveryCodes::class)->issue($this->session, $this->password)['codes'];
        $this->startHttp();
        $this->requestLink($this->credentials['account_code']);
        $token = $this->deliver();
        $input = ['token' => $token, 'password' => self::NEW_PASSWORD, 'password_confirmation' => self::NEW_PASSWORD];
        foreach (range(1, 10) as $attempt) {
            $this->submitReset($input + ['recovery_code' => bin2hex(random_bytes(16))])->assertStatus(422);
        }
        $before = $this->database->table('users')->where('account_code', $this->credentials['account_code'])->value('password_hash');
        $this->submitReset($input + ['recovery_code' => $codes[0]])->assertStatus(429)->assertSee('value="'.$token.'"', false);
        $this->assertSame($before, $this->database->table('users')->where('account_code', $this->credentials['account_code'])->value('password_hash'));
        $this->assertSame(0, $this->database->table('recovery_codes')->whereNotNull('used_at')->count());
        $this->assertNull($this->database->table('password_reset_tokens')->value('used_at'));
    }

    public static function malformed(): array
    {
        $valid = ['password' => self::NEW_PASSWORD, 'password_confirmation' => self::NEW_PASSWORD];

        return [
            'token-array' => [['token' => ['x']] + $valid, 'password_recovery.rejected', false],
            'token-oversized' => [['token' => str_repeat('A', 2000)] + $valid, 'password_recovery.rejected', false],
            'password-array' => [['password' => ['x'], 'password_confirmation' => ['x']], 'login.invalid_input', true],
            'password-invalid-utf8' => [['password' => "\xC3\x28".str_repeat('a', 20), 'password_confirmation' => "\xC3\x28".str_repeat('a', 20)], 'login.invalid_input', true],
            'password-oversized' => [['password' => str_repeat('a', 1025), 'password_confirmation' => str_repeat('a', 1025)], 'login.invalid_input', true],
            'confirmation-array' => [['password' => self::NEW_PASSWORD, 'password_confirmation' => ['x']], 'password_recovery.mismatch', true],
            'code-array' => [$valid + ['recovery_code' => ['x']], 'password_recovery.code_rejected', true],
            'code-oversized' => [$valid + ['recovery_code' => str_repeat('a', 129)], 'password_recovery.code_rejected', true],
        ];
    }

    #[DataProvider('malformed')]
    public function test_malformed_reset_input_is_bounded_without_errors_echo_or_consumption(array $input, string $message, bool $withToken): void
    {
        $this->activeStaff();
        $this->startHttp();
        $this->requestLink($this->staff['account_code']);
        $token = $this->deliver();
        $this->httpRequest('/password/reset')->assertOk();
        $response = $this->submitReset(($withToken ? ['token' => $token] : []) + $input)->assertStatus(422)->assertSee(__($message, [], 'ar'));
        $withToken ? $response->assertSee('value="'.$token.'"', false) : $response->assertSee('name="token" value=""', false);
        $this->assertTrue(Hash::check(self::PASSWORD, $this->staffPassword()));
        // The link survives the malformed attempt.
        $this->submitReset(['token' => $token, 'password' => self::NEW_PASSWORD, 'password_confirmation' => self::NEW_PASSWORD])
            ->assertRedirect(route('password.done', ['lang' => 'ar']));
    }

    public function test_malformed_request_input_is_rejected_without_lookup_or_flash(): void
    {
        $this->startHttp();
        foreach ([['account_code' => ['x']], ['account_code' => str_repeat('A', 65)], ['account_code' => "\xC3\x28"], []] as $input) {
            $this->httpRequest('/password/forgot');
            $this->httpRequest('/password/forgot', $input)->assertRedirect(route('password.forgot', ['lang' => 'ar']));
            $this->httpRequest('/password/forgot')->assertSee(__('login.invalid_input', [], 'ar'))->assertDontSee(trans('password_recovery.request_queued', [], 'ar'));
        }
        $this->assertSame(0, $this->database->table('password_reset_tokens')->count());
        $this->assertNotStored([str_repeat('A', 65)]);
    }

    public function test_infrastructure_failures_stay_generic_and_log_only_a_class(): void
    {
        $this->activeStaff();
        $this->startHttp();
        Log::spy();
        $fail = null;
        $this->database->beforeExecuting(function (string $query) use (&$fail): void {
            if ($fail !== null && str_starts_with($query, $fail)) {
                // One-shot fault: fixture cleanup must not fail after the behavior under test.
                $fail = null;
                throw new RuntimeException('injected failure '.$this->staff['account_code']);
            }
        });
        $fail = 'insert into `password_reset_tokens`';
        $this->requestLink($this->staff['account_code']);
        $this->httpRequest('/password/forgot')->assertSee(trans('password_recovery.request_queued', [], 'ar'));
        $this->assertSame(0, $this->database->table('password_reset_tokens')->count());
        Log::shouldHaveReceived('warning')->with('password_recovery_request_unavailable', ['exception' => RuntimeException::class])->once();

        $fail = null;
        $this->clock(1790800100);
        $this->requestLink($this->staff['account_code']);
        $token = $this->deliver();
        $fail = 'update `users`';
        $this->submitReset(['token' => $token, 'password' => self::NEW_PASSWORD, 'password_confirmation' => self::NEW_PASSWORD])
            ->assertStatus(503)->assertSee('value="'.$token.'"', false)->assertDontSee('injected failure');
        $this->assertTrue(Hash::check(self::PASSWORD, $this->staffPassword()));
        $this->assertNull($this->database->table('password_reset_tokens')->whereNotNull('token_hash')->value('used_at'));
        Log::shouldHaveReceived('warning')->with('password_recovery_reset_unavailable', ['exception' => RuntimeException::class])->once();
        Log::shouldNotHaveReceived('error');
    }

    public static function locales(): array
    {
        return [['ar'], ['en']];
    }
}
