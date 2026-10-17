<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ActiveOwnerTestCase;

// D-245 retired the second-factor and recovery-code HTTP cases; password, cookie, flash, cap and isolation cases remain.
class OwnerLoginHttpTest extends ActiveOwnerTestCase
{
    private function credentials(array $extra = []): array
    {
        return ['account_code' => $this->credentials['account_code'], 'password' => $this->password] + $extra;
    }

    public function test_password_alone_opens_real_owner_page_without_storing_secrets(): void
    {
        $this->enableHttp();
        $this->httpRequest('/owner')->assertRedirect(route('login', ['lang' => 'ar']));
        $this->httpRequest('/login?lang=en')->assertOk()->assertSee('autocomplete="current-password"', false);
        $this->assertSame(0, $this->database->table('user_sessions')->count());
        $this->httpRequest('/login?lang=en', $this->credentials())->assertRedirect(route('owner.home', ['lang' => 'en']));
        $this->httpRequest('/owner?lang=en')->assertOk()->assertSee($this->credentials['account_code'])->assertDontSee('/preview/owner');
        $this->assertSame(1, $this->database->table('user_sessions')->count());
        $this->assertSame(0, $this->database->table('user_totp_credentials')->count());
        $this->assertFalse(session()->has('_old_input'));
        $this->assertFalse(session()->has('owner_login'));
        $this->assertStringNotContainsString($this->password, json_encode(session()->all()));
        foreach (glob($this->sessionDirectory.'/*') as $file) {
            $this->assertStringNotContainsString($this->password, file_get_contents($file));
        }
    }

    public function test_logged_in_get_and_post_login_preserve_full_session_during_attempt_locks(): void
    {
        $this->signInHttp();
        $payload = session('owner_session');
        $this->httpRequest('/?lang=en')->assertRedirect(route('login', ['lang' => 'en']));
        $this->httpRequest('/login?lang=en')->assertRedirect(route('owner.home', ['lang' => 'en']));
        $this->database->table('users')->update(['failed_login_attempts' => 5, 'locked_until' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 15 MINUTE')]);
        $this->httpRequest('/login')->assertRedirect(route('owner.home', ['lang' => 'ar']));
        $this->httpRequest('/login', ['password' => 'wrong'])->assertRedirect(route('owner.home', ['lang' => 'ar']));
        $this->assertSame($payload, session('owner_session'));
        $this->assertSame(1, $this->database->table('user_sessions')->count());
        $this->assertSame(5, (int) $this->database->table('users')->value('failed_login_attempts'));
    }

    public function test_single_remember_cookie_follows_full_login_and_clears_legacy_staff_cookie(): void
    {
        $this->enableHttp();
        $this->httpRequest('/login')->assertOk()->assertCookie('caesar_device');
        $response = $this->httpRequest('/login', $this->credentials(['remember' => '1']))->assertRedirect(route('owner.home', ['lang' => 'ar']))
            ->assertCookie('caesar_account_code', $this->credentials['account_code']);
        $cookie = $response->getCookie('caesar_account_code');
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertStringNotContainsString($this->credentials['account_code'], $response->getCookie('caesar_account_code', false)->getValue());
        $this->assertTrue($response->getCookie('caesar_staff_code', false)->isCleared());
        $this->assertFalse(session()->has('owner_login'));
    }

    public function test_choice_stage_issues_no_remember_cookie_and_no_session(): void
    {
        $this->login($this->session, 1790800030);
        $this->login($this->store(), 1790800060);
        $this->enableHttp();
        $this->httpRequest('/login')->assertOk();
        $this->httpRequest('/login', $this->credentials(['remember' => '1']))->assertRedirect(route('login.sessions', ['lang' => 'ar']))
            ->assertCookieMissing('caesar_account_code');
        $this->assertFalse(session()->has('owner_session'));
        $this->assertSame(2, $this->database->table('user_sessions')->count());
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
        $this->httpRequest('/login', $this->credentials())->assertRedirect(route('owner.home', ['lang' => 'ar']));
        $row = $this->database->table('user_sessions')->sole();
        $this->assertLessThanOrEqual(255, mb_strlen($row->user_agent_summary));
        $this->assertSame(0, preg_match('/\p{C}/u', $row->user_agent_summary));
    }

    public function test_bad_password_is_not_saved_in_flash_or_response_and_is_counted(): void
    {
        $this->enableHttp();
        $this->httpRequest('/login')->assertOk();
        $wrong = 'wrong-private-password';
        $this->httpRequest('/login', ['account_code' => $this->credentials['account_code'], 'password' => $wrong])
            ->assertRedirect(route('login', ['lang' => 'ar']))->assertSessionHasErrors('credentials')->assertDontSee($wrong);
        $this->assertStringNotContainsString($wrong, json_encode(session()->all()));
        $this->assertFalse(session()->has('_old_input'));
        $this->assertSame(1, (int) $this->database->table('users')->value('failed_login_attempts'));
        $this->httpRequest('/login')->assertOk()->assertDontSee($wrong)->assertSee('role="alert"', false);
        $this->assertSame(0, $this->database->table('user_sessions')->count());
    }

    public function test_full_session_survives_back_navigation_choice_posts_and_retired_paths(): void
    {
        $this->signInHttp();
        $payload = session('owner_session');
        $auditCount = $this->database->table('audit_events')->count();
        $this->httpRequest('/login/sessions')->assertRedirect(route('owner.home', ['lang' => 'ar']));
        $this->httpRequest('/login/sessions/1/revoke', [])->assertRedirect(route('owner.home', ['lang' => 'ar']));
        $this->httpRequest('/login', $this->credentials())->assertRedirect(route('owner.home', ['lang' => 'ar']));
        $this->httpRequest('/login/verify')->assertNotFound();
        $this->httpRequest('/login/verify', ['code' => '123456'])->assertNotFound();
        $this->httpRequest('/login/recovery', ['recovery_code' => str_repeat('a', 32)])->assertNotFound();
        // Missing routes do not run StartSession. Reload through a real route before inspecting the persisted binding.
        $this->httpRequest('/owner')->assertOk();
        $this->assertSame($payload, session('owner_session'));
        $this->assertSame(1, $this->database->table('user_sessions')->whereNull('revoked_at')->count());
        $this->assertSame($auditCount, $this->database->table('audit_events')->count());
    }

    public function test_cap_choice_revocation_requires_a_fresh_password_login(): void
    {
        $this->login($this->session, 1790800030);
        $this->login($this->store(), 1790800060);
        $id = (int) $this->database->table('user_sessions')->orderBy('id')->value('id');
        $this->enableHttp();
        $this->httpRequest('/login/sessions')->assertRedirect(route('login', ['lang' => 'ar']));
        $this->httpRequest('/login')->assertOk();
        $this->httpRequest('/login', $this->credentials())->assertRedirect(route('login.sessions', ['lang' => 'ar']));
        $this->assertSame(2, $this->database->table('user_sessions')->count());
        $this->httpRequest('/login/sessions?lang=en')->assertOk()->assertSee(trans('login.choice_title', [], 'en'))->assertDontSee('127.0.0.1');
        $this->httpRequest('/login/sessions/'.$id.'/revoke', [])->assertRedirect(route('login', ['lang' => 'ar']))->assertSessionHas('status');
        $this->httpRequest('/login')->assertOk()->assertSee(trans('login.restart_after_choice', [], 'ar'));
        $this->assertFalse(session()->has('owner_session'));
        $this->assertFalse(session()->has('owner_login'));
        $this->assertSame('user_revoked', $this->database->table('user_sessions')->where('id', $id)->value('revocation_reason'));
        $this->httpRequest('/login', $this->credentials())->assertRedirect(route('owner.home', ['lang' => 'ar']));
        $this->httpRequest('/owner')->assertOk();
    }

    public function test_owner_choice_proof_cannot_be_used_on_the_staff_choice_scope(): void
    {
        $this->login($this->session, 1790800030);
        $this->login($this->store(), 1790800060);
        $id = (int) $this->database->table('user_sessions')->orderBy('id')->value('id');
        $this->enableHttp();
        $this->httpRequest('/login')->assertOk();
        $this->httpRequest('/login', $this->credentials())->assertRedirect(route('login.sessions', ['lang' => 'ar']));
        $this->httpRequest('/staff/login/sessions')->assertRedirect(route('login', ['lang' => 'ar']));
        $this->httpRequest('/staff/login/sessions/'.$id.'/revoke', [])->assertRedirect(route('login', ['lang' => 'ar']));
        $this->assertSame(0, $this->database->table('user_sessions')->whereNotNull('revoked_at')->count());
        $this->assertSame(0, $this->database->table('audit_events')->where('event_type', 'session.revoked')->count());
    }
}
