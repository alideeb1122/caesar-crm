<?php

namespace Tests\Feature;

use App\Identity\StaffEmailDelivery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\StaffSetupTestCase;
use Tests\Support\StaffVerificationTransport;

class StaffEmailHttpTest extends StaffSetupTestCase
{
    private StaffVerificationTransport $transport;

    private function startHttp(string $locale): void
    {
        $this->prepareStaff();
        $this->database->table('users')->where('id', $this->staff['id'])->update(['preferred_locale' => $locale]);
        config()->set('mail.default', 'smtp');
        config()->set('mail.mailers.smtp', ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 2525, 'timeout' => 30]);
        config()->set('app.url', 'https://crm.example.test');
        $this->transport = new StaffVerificationTransport;
        Mail::mailer('smtp')->setSymfonyTransport($this->transport);
        $this->enableHttp();
        $this->httpRequest('/staff/first-login?lang='.$locale)->assertOk();
        $this->httpRequest('/staff/first-login?lang='.$locale, [
            'account_code' => $this->staff['account_code'], 'password' => self::PASSWORD,
        ])->assertRedirect(route('staff-first-login.step', ['lang' => $locale]));
    }

    private function queueAndSend(string $locale): string
    {
        $this->httpRequest('/staff/first-login/email/request?lang='.$locale, [])
            ->assertRedirect(route('staff-first-login.step', ['lang' => $locale]));
        $this->httpRequest('/staff/first-login/step?lang='.$locale)->assertOk()
            ->assertSee(trans('staff_first_login.email_queued', [], $locale))
            ->assertSee('role="status"', false);
        $this->assertSame(['completed' => 1, 'cancelled' => 0, 'unknown' => 0], app(StaffEmailDelivery::class)->deliverDue());
        $message = $this->transport->messages[array_key_last($this->transport->messages)];
        $this->assertSame(1, preg_match('/#token=([a-f0-9]{64})/', $message->getTextBody(), $matches));

        return $matches[1];
    }

    #[DataProvider('locales')]
    public function test_real_http_queue_verify_and_saved_progress_without_staff_totp_or_access(string $locale): void
    {
        $this->startHttp($locale);
        $this->httpRequest('/staff/first-login/step?lang='.$locale)->assertOk()
            ->assertSee(trans('staff_first_login.email_limits', [], $locale))
            ->assertSee(trans('staff_first_login.email_browser', [], $locale))
            ->assertSee('data-busy-form', false)->assertSee('staff@example.test');
        $token = $this->queueAndSend($locale);
        $this->httpRequest('/staff/first-login/email/verify?lang='.$locale)->assertOk()
            ->assertSee('js/onboarding-email-token.js', false)->assertSee('data-submit-spinner', false);
        $this->httpRequest('/staff/first-login/email/verify?lang='.$locale, ['token' => $token])
            ->assertRedirect(route('staff-first-login.step', ['lang' => $locale]));
        $this->httpRequest('/staff/first-login/step?lang='.$locale)->assertOk()
            ->assertSee(trans('staff_first_login.email_verified', [], $locale))
            ->assertSee(trans('staff_first_login.activation_pending', [], $locale))
            ->assertDontSee('email/request', false)->assertDontSee('totp/begin', false);
        $this->httpRequest('/owner')->assertRedirect(route('login', ['lang' => 'ar']));
        // The Owner guard denies access without elevating or destroying the staff proof.
        $this->httpRequest('/staff/first-login/step?lang='.$locale)->assertOk()
            ->assertSee(trans('staff_first_login.email_verified', [], $locale));
        $user = $this->database->table('users')->where('id', $this->staff['id'])->first();
        $this->assertSame('pending_first_login', $user->status);
        $this->assertNotNull($user->recovery_email_verified_at);
        foreach (['user_sessions', 'user_totp_credentials', 'recovery_codes'] as $table) {
            $this->assertSame(0, $this->database->table($table)->where('user_id', $user->id)->count());
        }
        foreach (glob($this->sessionDirectory.'/*') as $file) {
            $saved = file_get_contents($file);
            $this->assertStringNotContainsString($token, $saved);
            $this->assertStringNotContainsString(self::PASSWORD, $saved);
        }
        // Starting a new restricted setup session preserves the verified email progress.
        $this->httpRequest('/staff/first-login?lang='.$locale, [
            'account_code' => $this->staff['account_code'], 'password' => self::PASSWORD,
        ])->assertRedirect();
        $this->httpRequest('/staff/first-login/step?lang='.$locale)->assertOk()
            ->assertSee(trans('staff_first_login.email_verified', [], $locale));
    }

    #[DataProvider('locales')]
    public function test_http_throttle_replacement_and_wrong_link_keep_progress_and_secrets_out_of_flash(string $locale): void
    {
        $this->startHttp($locale);
        $oldToken = $this->queueAndSend($locale);
        $this->httpRequest('/staff/first-login/email/request?lang='.$locale, [])->assertRedirect();
        $this->httpRequest('/staff/first-login/step?lang='.$locale)->assertOk()
            ->assertSee(trans('email_verification.throttled', [], $locale));
        $this->clock(1790800090);
        $newToken = $this->queueAndSend($locale);
        $this->httpRequest('/staff/first-login/email/verify?lang='.$locale, ['token' => $oldToken])
            ->assertRedirect(route('staff-first-login.step', ['lang' => $locale]));
        $this->httpRequest('/staff/first-login/step?lang='.$locale)->assertOk()
            ->assertSee(trans('email_verification.rejected', [], $locale))->assertDontSee($oldToken);
        $this->assertNull($this->database->table('users')->where('id', $this->staff['id'])->value('recovery_email_verified_at'));
        $this->httpRequest('/staff/first-login/email/verify?lang='.$locale, ['token' => $newToken])->assertRedirect();
        $this->assertNotNull($this->database->table('users')->where('id', $this->staff['id'])->value('recovery_email_verified_at'));
        foreach (glob($this->sessionDirectory.'/*') as $file) {
            $this->assertStringNotContainsString($oldToken, file_get_contents($file));
            $this->assertStringNotContainsString($newToken, file_get_contents($file));
        }
    }

    #[DataProvider('expiredStates')]
    public function test_http_expired_link_or_setup_cannot_verify(string $state, string $route): void
    {
        $this->startHttp('ar');
        $token = $this->queueAndSend('ar');
        if ($state === 'link') {
            $this->database->table('recovery_email_changes')->update(['expires_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        } else {
            $this->clock(1790800930);
        }
        $this->httpRequest('/staff/first-login/email/verify?lang=ar', ['token' => $token])
            ->assertRedirect(route($route, ['lang' => 'ar']));
        $this->assertNull($this->database->table('users')->where('id', $this->staff['id'])->value('recovery_email_verified_at'));
        $this->assertNull($this->database->table('recovery_email_changes')->value('verified_at'));
    }

    public static function expiredStates(): array
    {
        return [['link', 'staff-first-login.step'], ['setup', 'staff-first-login.login']];
    }

    public static function locales(): array
    {
        return [['ar'], ['en']];
    }
}
