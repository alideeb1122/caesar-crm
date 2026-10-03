<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ActiveOwnerTestCase;

class OwnerLoginHttpTest extends ActiveOwnerTestCase
{
    public function test_password_only_is_not_access_then_fresh_totp_opens_real_owner_page(): void
    {
        $this->enableHttp();
        $this->httpRequest('/login?lang=en')->assertOk()->assertSee('autocomplete="current-password"', false);
        $this->httpRequest('/login', ['account_code' => $this->credentials['account_code'], 'password' => $this->password])->assertRedirect();
        $this->httpRequest('/owner')->assertRedirect(route('login', ['lang' => 'ar']));
        $this->assertSame(0, $this->database->table('user_sessions')->count());
        $this->httpRequest('/login/verify')->assertOk();
        $this->httpRequest('/login/verify', ['code' => $this->code(1790800030)])->assertRedirect(route('owner.home', ['lang' => 'ar']));
        $this->httpRequest('/owner?lang=en')->assertOk()->assertSee('Owner')->assertSee($this->credentials['account_code'])->assertDontSee('/preview/owner');
        $this->assertSame(1, $this->database->table('user_sessions')->count());
        $this->assertFalse(session()->has('_old_input'));
        $this->assertStringNotContainsString($this->password, json_encode(session()->all()));
    }

    public function test_logged_in_get_and_post_login_preserve_full_session_during_attempt_locks(): void
    {
        $this->signInHttp();
        $payload = session('owner_session');
        $this->httpRequest('/?lang=en')->assertRedirect(route('login', ['lang' => 'en']));
        $this->httpRequest('/login?lang=en')->assertRedirect(route('owner.home', ['lang' => 'en']));
        $this->database->table('users')->update(['failed_login_attempts' => 5, 'locked_until' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 15 MINUTE')]);
        $this->database->table('user_totp_credentials')->update(['failed_attempts' => 5, 'locked_until' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 15 MINUTE')]);
        $this->httpRequest('/login')->assertRedirect(route('owner.home', ['lang' => 'ar']));
        $this->httpRequest('/login', ['password' => 'wrong'])->assertRedirect(route('owner.home', ['lang' => 'ar']));
        $this->assertSame($payload, session('owner_session'));
        $this->assertSame(1, $this->database->table('user_sessions')->count());
    }

    public function test_remember_cookie_is_issued_only_after_full_login_and_no_secrets_are_flashed(): void
    {
        $this->enableHttp();
        $this->httpRequest('/login')->assertOk()->assertCookie('caesar_device');
        $this->httpRequest('/login', ['account_code' => $this->credentials['account_code'], 'password' => $this->password, 'remember' => '1'])->assertRedirect()->assertCookieMissing('caesar_account_code');
        $response = $this->httpRequest('/login/verify', ['code' => $this->code(1790800030)])->assertRedirect()->assertCookie('caesar_account_code', $this->credentials['account_code']);
        $cookie = $response->getCookie('caesar_account_code');
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', $cookie->getSameSite());
        $rawCookie = $response->getCookie('caesar_account_code', false)->getValue();
        $this->assertStringNotContainsString($this->credentials['account_code'], $rawCookie);
        $this->assertFalse(session()->has('owner_login'));
    }

    public static function badAgents(): array
    {
        return [["Windows\x00\u{200b}\u{200e}\u{feff}"], ["bad\xffagent"], [str_repeat('x', 1000)], ['']];
    }

    #[DataProvider('badAgents')]
    public function test_untrusted_agent_metadata_never_causes_a_500(string $agent): void
    {
        $this->enableHttp();
        $this->withHeaders(['User-Agent' => $agent]);
        $this->httpRequest('/login')->assertOk();
        $this->httpRequest('/login', ['account_code' => $this->credentials['account_code'], 'password' => $this->password])->assertRedirect();
        $this->httpRequest('/login/verify', ['code' => $this->code(1790800030)])->assertRedirect(route('owner.home', ['lang' => 'ar']));
        $row = $this->database->table('user_sessions')->sole();
        $this->assertLessThanOrEqual(255, mb_strlen($row->user_agent_summary));
        $this->assertSame(0, preg_match('/\p{C}/u', $row->user_agent_summary));
    }

    public function test_bad_password_and_otp_are_not_saved_in_flash_or_response(): void
    {
        $this->enableHttp();
        $this->httpRequest('/login')->assertOk();
        $wrong = 'wrong-private-password';
        $this->httpRequest('/login', ['account_code' => $this->credentials['account_code'], 'password' => $wrong])->assertRedirect()->assertDontSee($wrong);
        $this->assertStringNotContainsString($wrong, json_encode(session()->all()));
        $this->httpRequest('/login', ['account_code' => $this->credentials['account_code'], 'password' => $this->password])->assertRedirect();
        $this->httpRequest('/login/verify', ['code' => 'bad'])->assertRedirect()->assertSessionHasErrors('totp');
        $this->assertFalse(session()->has('_old_input'));
        $this->assertSame(1, (int) $this->database->table('user_totp_credentials')->value('failed_attempts'));
    }

    public function test_full_session_survives_back_navigation_and_second_factor_posts(): void
    {
        $this->signInHttp();
        $payload = session('owner_session');
        $auditCount = $this->database->table('audit_events')->count();
        foreach (['/login/verify', '/login/sessions'] as $path) {
            $this->httpRequest($path)->assertRedirect(route('owner.home', ['lang' => 'ar']));
        }
        foreach (['/login/verify', '/login/recovery', '/login/sessions/1/revoke'] as $path) {
            $this->httpRequest($path, [])->assertRedirect(route('owner.home', ['lang' => 'ar']));
        }
        $this->assertSame($payload, session('owner_session'));
        $this->assertSame(1, $this->database->table('user_sessions')->whereNull('revoked_at')->count());
        $this->assertSame($auditCount, $this->database->table('audit_events')->count());
    }

    public function test_http_recovery_failure_then_success_is_private_and_uses_shared_counter(): void
    {
        $this->enableHttp();
        $this->httpRequest('/login')->assertOk();
        $this->httpRequest('/login', ['account_code' => $this->credentials['account_code'], 'password' => $this->password])->assertRedirect();
        $wrong = str_repeat('b', 32);
        $this->httpRequest('/login/recovery', ['recovery_code' => $wrong])->assertRedirect()->assertSessionHasErrors('totp')->assertDontSee($wrong);
        $this->assertStringNotContainsString($wrong, json_encode(session()->all()));
        $this->assertSame(1, (int) $this->database->table('user_totp_credentials')->value('failed_attempts'));
        $this->httpRequest('/login/recovery', ['recovery_code' => $this->recoveryCodes[0]])->assertRedirect(route('owner.home', ['lang' => 'ar']))->assertDontSee($this->recoveryCodes[0]);
        $this->assertStringNotContainsString($this->recoveryCodes[0], json_encode(session()->all()));
        $this->assertSame(0, (int) $this->database->table('user_totp_credentials')->value('failed_attempts'));
        $this->httpRequest('/owner')->assertOk();
    }

    public function test_http_recovery_at_cap_shows_choice_and_revocation_requires_fresh_login(): void
    {
        $this->login($this->session, 1790800030);
        $this->login($this->store(), 1790800060);
        $id = (int) $this->database->table('user_sessions')->orderBy('id')->value('id');
        $this->enableHttp();
        $this->httpRequest('/login')->assertOk();
        $this->httpRequest('/login', ['account_code' => $this->credentials['account_code'], 'password' => $this->password])->assertRedirect();
        $this->httpRequest('/login/recovery', ['recovery_code' => $this->recoveryCodes[0]])->assertRedirect(route('login.sessions', ['lang' => 'ar']));
        $this->assertSame(1, $this->database->table('recovery_codes')->whereNotNull('used_at')->count());
        $this->assertSame(2, $this->database->table('user_sessions')->count());
        $this->httpRequest('/login/sessions?lang=en')->assertOk()->assertSee('Two sessions are already active')->assertDontSee('127.0.0.1');
        $this->httpRequest('/login/sessions/'.$id.'/revoke', [])->assertRedirect(route('login', ['lang' => 'ar']))->assertSessionHas('status');
        $this->httpRequest('/login')->assertOk()->assertSee('أُغلقت الجلسة المحددة');
        $this->assertFalse(session()->has('owner_session'));
        $this->assertFalse(session()->has('owner_login'));
    }
}
