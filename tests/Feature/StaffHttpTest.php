<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\StaffSetupTestCase;

class StaffHttpTest extends StaffSetupTestCase
{
    #[DataProvider('locales')]
    public function test_verified_setup_activates_then_normal_login_waits_for_owner_department_enable(string $locale): void
    {
        // Regression for CR-0003: verified setup previously had no activation command.
        $this->prepareStaff();
        $this->database->table('users')->where('id', $this->staff['id'])->update(['recovery_email_verified_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $this->enableHttp();
        $query = '?lang='.$locale;
        $credentials = ['account_code' => $this->staff['account_code'], 'password' => self::PASSWORD];
        $this->httpRequest('/staff/first-login'.$query)->assertOk();
        $this->httpRequest('/staff/first-login'.$query, $credentials)->assertRedirect();
        $this->httpRequest('/staff/first-login/step'.$query)->assertOk()->assertSee('/staff/first-login/activate', false);
        $this->httpRequest('/staff'.$query)->assertRedirect(route('staff.login', ['lang' => $locale]));
        $this->httpRequest('/staff/first-login/activate'.$query, [])->assertRedirect(route('staff.login', ['lang' => $locale]));
        $this->httpRequest('/staff/login'.$query)->assertOk()->assertSee(trans('staff_first_login.activated', [], $locale));
        $this->httpRequest('/staff/login'.$query, $credentials + ['remember' => '1'])->assertRedirect(route('staff.home', ['lang' => $locale]));
        $this->httpRequest('/staff'.$query)->assertOk()->assertSee(trans('staff.waiting_title', [], $locale))->assertSee($this->staff['account_code'])
            ->assertDontSee('totp/begin', false)->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('class="reference-runtime staff-workspace"', false)->assertSee('aria-current="page"', false)->assertSee('ui-reference/owner-clean.css', false);
        $this->httpRequest('/owner'.$query)->assertRedirect(route('login', ['lang' => $locale]));
        $this->httpRequest('/staff/sessions'.$query)->assertOk()->assertSee('127.0.0.1');
        $this->httpRequest('/staff/session-status')->assertOk()->assertJson(['idle_seconds' => 3600, 'absolute_seconds' => 43200, 'warning' => false]);
        $this->httpRequest('/staff/activity', [])->assertNoContent();
        $this->httpRequest('/staff/logout'.$query, [])->assertRedirect(route('staff.login', ['lang' => $locale]));
        $this->httpRequest('/staff'.$query)->assertRedirect(route('staff.login', ['lang' => $locale]));
        foreach (glob($this->sessionDirectory.'/*') as $file) {
            $this->assertStringNotContainsString(self::PASSWORD, file_get_contents($file));
        }
    }

    public function test_owner_session_and_pending_staff_never_enter_staff_business_space(): void
    {
        $this->prepareStaff();
        $this->clock(1790800060);
        $this->enableHttp();
        $this->httpRequest('/login')->assertOk();
        $this->httpRequest('/login', ['account_code' => $this->credentials['account_code'], 'password' => $this->password])->assertRedirect();
        $this->httpRequest('/login/verify', ['code' => $this->code(1790800060)])->assertRedirect(route('owner.home', ['lang' => 'ar']));
        $this->httpRequest('/staff')->assertRedirect(route('staff.login', ['lang' => 'ar']));
        $this->httpRequest('/owner')->assertOk()->assertSee('class="agreed-owner"', false)->assertSee('ui-reference/owner-clean.css', false)->assertDontSee('owner-data.js', false);
        $this->httpRequest('/staff/login', ['account_code' => $this->staff['account_code'], 'password' => self::PASSWORD])->assertRedirect(route('staff.login', ['lang' => 'ar']));
        $this->httpRequest('/staff')->assertRedirect(route('staff.login', ['lang' => 'ar']));
    }

    public static function locales(): array
    {
        return [['ar'], ['en']];
    }
}
