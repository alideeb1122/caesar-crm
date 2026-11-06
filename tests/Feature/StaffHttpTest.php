<?php

namespace Tests\Feature;

use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\StaffSetupTestCase;

class StaffHttpTest extends StaffSetupTestCase
{
    private function credentials(array $extra = []): array
    {
        return ['account_code' => $this->staff['account_code'], 'password' => self::PASSWORD] + $extra;
    }

    private function activateStaff(): void
    {
        $this->database->table('users')->where('id', $this->staff['id'])
            ->update(['status' => 'active', 'recovery_email_verified_at' => DB::raw('UTC_TIMESTAMP(6)')]);
    }

    private function at(int $seconds): string
    {
        return gmdate('Y-m-d H:i:s', $seconds).'.000000';
    }

    private function idleExpiry(): string
    {
        return $this->database->table('user_sessions')->where('user_id', $this->staff['id'])->value('idle_expires_at');
    }

    #[DataProvider('locales')]
    public function test_verified_setup_activates_then_unified_login_waits_for_owner_department_enable(string $locale): void
    {
        // Regression for CR-0003: verified setup previously had no activation command.
        $this->prepareStaff();
        $this->database->table('users')->where('id', $this->staff['id'])->update(['recovery_email_verified_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $this->enableHttp();
        $query = '?lang='.$locale;
        $this->httpRequest('/staff/first-login'.$query)->assertRedirect(route('login', ['lang' => $locale]));
        $this->httpRequest('/login'.$query)->assertOk();
        $this->httpRequest('/login'.$query, $this->credentials())->assertRedirect(route('staff-first-login.step', ['lang' => $locale]));
        $this->httpRequest('/staff/first-login/step'.$query)->assertOk()->assertSee('/staff/first-login/activate', false);
        $this->httpRequest('/staff'.$query)->assertRedirect(route('login', ['lang' => $locale]));
        $this->httpRequest('/staff/first-login/activate'.$query, [])->assertRedirect(route('login', ['lang' => $locale]));
        $this->httpRequest('/login'.$query)->assertOk()->assertSee(trans('staff_first_login.activated', [], $locale));
        $response = $this->httpRequest('/login'.$query, $this->credentials(['remember' => '1']))->assertRedirect(route('staff.home', ['lang' => $locale]))
            ->assertCookie('caesar_account_code', $this->staff['account_code']);
        $this->assertTrue($response->getCookie('caesar_staff_code', false)->isCleared());
        // A head of a still-inactive department sees only the waiting state, never operational tools.
        $this->httpRequest('/staff'.$query)->assertOk()->assertSee(trans('staff.waiting_title', [], $locale))->assertSee($this->staff['account_code'])
            ->assertDontSee(trans('staff.ready_title', [], $locale))->assertDontSee('totp/begin', false)->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('class="vuexy-workspace"', false)->assertSee('aria-current="page"', false)->assertSee('css/vuexy-workspace.css', false)->assertDontSee('ui-reference/', false);
        $this->httpRequest('/owner'.$query)->assertRedirect(route('login', ['lang' => $locale]));
        $this->httpRequest('/staff/sessions'.$query)->assertOk()->assertSee('127.0.0.1');
        $this->httpRequest('/staff/session-status')->assertOk()->assertJson(['idle_seconds' => 3600, 'absolute_seconds' => 43200, 'warning' => false]);
        $this->httpRequest('/staff/activity', [])->assertOk()->assertExactJson(['idle_seconds' => 3600, 'absolute_seconds' => 43200, 'warning' => false]);
        $this->httpRequest('/staff/logout'.$query, [])->assertRedirect(route('login', ['lang' => $locale]));
        $this->httpRequest('/staff'.$query)->assertRedirect(route('login', ['lang' => $locale]));
        $this->assertSame('logout', $this->database->table('user_sessions')->where('user_id', $this->staff['id'])->value('revocation_reason'));
        foreach (glob($this->sessionDirectory.'/*') as $file) {
            $this->assertStringNotContainsString(self::PASSWORD, file_get_contents($file));
        }
    }

    public function test_explicit_activity_and_navigation_extend_idle_but_status_polling_does_not(): void
    {
        $this->prepareStaff();
        $this->activateStaff();
        $this->enableHttp();
        $this->httpRequest('/login')->assertOk();
        $this->httpRequest('/login', $this->credentials())->assertRedirect(route('staff.home', ['lang' => 'ar']));
        $this->assertSame($this->at(1790803630), $this->idleExpiry());
        $this->clock(1790801830);
        $this->httpRequest('/staff/session-status')->assertOk()->assertJson(['idle_seconds' => 1800]);
        $this->assertSame($this->at(1790803630), $this->idleExpiry());
        // The shared session script needs the refreshed status shape, not an empty 204 (former B1 defect).
        $this->httpRequest('/staff/activity', [])->assertOk()->assertExactJson(['idle_seconds' => 3600, 'absolute_seconds' => 41400, 'warning' => false]);
        $this->assertSame($this->at(1790805430), $this->idleExpiry());
        $this->clock(1790803030);
        $this->httpRequest('/staff/session-status')->assertOk()->assertJson(['idle_seconds' => 2400]);
        $this->httpRequest('/staff/sessions')->assertOk();
        $this->assertSame($this->at(1790806630), $this->idleExpiry());
        $this->clock(1790806631);
        // Match owner-session.js polling headers: JSON gets401; ordinary page navigation redirects to login.
        $this->withHeaders(['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest']);
        $this->httpRequest('/staff/session-status')->assertStatus(401);
        $this->flushHeaders();
        $this->httpRequest('/staff')->assertRedirect(route('login', ['lang' => 'ar']));
    }

    public function test_owner_session_and_pending_staff_never_enter_staff_business_space(): void
    {
        $this->prepareStaff();
        $this->clock(1790800060);
        $this->enableHttp();
        $this->httpRequest('/login')->assertOk();
        $this->httpRequest('/login', ['account_code' => $this->credentials['account_code'], 'password' => $this->password])->assertRedirect(route('owner.home', ['lang' => 'ar']));
        $owner = session('owner_session');
        $this->httpRequest('/staff')->assertRedirect(route('login', ['lang' => 'ar']));
        $html = $this->httpRequest('/owner')->assertOk()->assertSee('css/vuexy-workspace.css', false)->assertDontSee('owner-data.js', false)->assertDontSee('ui-reference/', false)->getContent();
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);
        $xpath = new DOMXPath($dom);
        $this->assertSame(1, $xpath->query('//body[contains(concat(" ", normalize-space(@class), " "), " vuexy-workspace ") and contains(concat(" ", normalize-space(@class), " "), " owner-overview-page ")]')->length);
        // An authenticated Owner cannot switch roles through either the canonical form or a legacy alias.
        foreach (['/login', '/staff/login'] as $path) {
            $this->httpRequest($path, $this->credentials())->assertRedirect(route('owner.home', ['lang' => 'ar']));
        }
        $this->assertSame($owner, session('owner_session'));
        $this->assertFalse(session()->has('staff_first_login'));
        $this->httpRequest('/owner/logout', [])->assertRedirect(route('login', ['lang' => 'ar']));
        $this->httpRequest('/login', $this->credentials())->assertRedirect(route('staff-first-login.step', ['lang' => 'ar']));
        $this->httpRequest('/staff')->assertRedirect(route('login', ['lang' => 'ar']));
        $this->httpRequest('/owner')->assertRedirect(route('login', ['lang' => 'ar']));
        $this->assertSame(0, $this->database->table('user_sessions')->where('user_id', $this->staff['id'])->count());
    }

    public static function locales(): array
    {
        return [['ar'], ['en']];
    }
}
