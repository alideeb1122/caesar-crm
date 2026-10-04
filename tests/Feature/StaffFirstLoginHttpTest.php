<?php

namespace Tests\Feature;

use App\Organization\Departments;
use App\Organization\StaffAccountCreation;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ActiveOwnerTestCase;

class StaffFirstLoginHttpTest extends ActiveOwnerTestCase
{
    #[DataProvider('locales')]
    public function test_real_restricted_http_password_flow_never_activates_or_flashes_secrets(string $locale): void
    {
        $this->login($this->session, 1790800030);
        $department = app(Departments::class)->createForOwner($this->session, [
            'code' => 'VISA', 'name_ar' => 'قسم', 'name_en' => 'Department', 'display_order' => 1,
        ]);
        $handoff = app(StaffAccountCreation::class)->createForOwner($this->session, [
            'display_name_ar' => 'موظف', 'display_name_en' => 'Staff', 'recovery_email' => 'staff@example.test',
            'department_id' => $department, 'role' => 'department_head', 'preferred_locale' => $locale,
        ]);
        $this->enableHttp();
        $query = '?lang='.$locale;
        $this->httpRequest('/staff/first-login'.$query)->assertOk();
        $this->httpRequest('/staff/first-login'.$query, ['account_code' => $handoff['account_code'], 'password' => $handoff['temporary_password']])
            ->assertRedirect(route('staff-first-login.step', ['lang' => $locale]));
        $this->httpRequest('/staff/first-login/step'.$query)->assertOk()->assertSee('name="temporary_password"', false);
        $this->httpRequest('/staff/first-login/password'.$query, ['temporary_password' => $handoff['temporary_password'], 'password' => 'short'])
            ->assertRedirect(route('staff-first-login.step', ['lang' => $locale]));
        $error = $this->httpRequest('/staff/first-login/step'.$query)->assertOk()->assertSee('role="alert"', false);
        $error->assertDontSee($handoff['temporary_password'])->assertDontSee('value="short"', false);
        $newPassword = 'New long staff password 2026!';
        $this->httpRequest('/staff/first-login/password'.$query, ['temporary_password' => $handoff['temporary_password'], 'password' => $newPassword])
            ->assertRedirect(route('staff-first-login.step', ['lang' => $locale]));
        $this->httpRequest('/staff/first-login/step'.$query)->assertOk()->assertSee(trans('staff_first_login.password_saved', [], $locale))
            ->assertDontSee('name="temporary_password"', false);
        $user = $this->database->table('users')->where('account_code', $handoff['account_code'])->first();
        $this->assertSame('pending_first_login', $user->status);
        $this->assertTrue(Hash::check($newPassword, $user->password_hash));
        $this->assertSame(0, $this->database->table('user_sessions')->where('user_id', $user->id)->count());
        $this->assertSame(0, $this->database->table('user_totp_credentials')->where('user_id', $user->id)->count());
        foreach (glob($this->sessionDirectory.'/*') as $file) {
            $saved = file_get_contents($file);
            $this->assertStringNotContainsString($newPassword, $saved);
            $this->assertStringNotContainsString($handoff['temporary_password'], $saved);
        }
        $this->httpRequest('/staff/first-login/logout'.$query, [])->assertRedirect(route('staff-first-login.login', ['lang' => $locale]));
        $this->httpRequest('/staff/first-login/step'.$query)->assertRedirect(route('staff-first-login.login', ['lang' => $locale]));
    }

    public static function locales(): array
    {
        return [['ar'], ['en']];
    }
}
