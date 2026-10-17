<?php

namespace Tests\Feature;

use App\Organization\StaffAccountPolicy;
use DOMDocument;
use DOMXPath;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OwnerAccountsPresentationTest extends TestCase
{
    private function presentation(string $locale): array
    {
        app()->setLocale($locale);
        $this->get('/preview/owner?lang='.$locale)->assertOk();

        return ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'current' => 'employees',
            'pageTitle' => __('owner_accounts.title'), 'overviewUrl' => '/owner', 'departmentsUrl' => '/owner/departments',
            'sessionsUrl' => '/owner/sessions',
            'owner' => (object) ['display_name_ar' => 'حساب اختبار', 'display_name_en' => 'Test account', 'account_code' => 'OWN-TEST'],
            'languageUrl' => route('owner.accounts', ['lang' => $locale === 'ar' ? 'en' : 'ar']),
            'workspaceUrls' => array_fill_keys(array_merge(...array_values(config('owner_workspace'))), '/owner'),
            'errors' => new ViewErrorBag];
    }

    #[DataProvider('locales')]
    public function test_staff_creation_form_exposes_fixed_roles_and_escapes_account_names(string $locale): void
    {
        $html = view('owner.accounts', [
            'errors' => (new ViewErrorBag)->put('default', new MessageBag(['department_id' => 'Department error'])),
        ] + $this->presentation($locale) + [
            'accounts' => new LengthAwarePaginator([(object) [
                'display_name_ar' => '<b>name</b>', 'display_name_en' => '<b>name</b>', 'department_ar' => 'قسم', 'department_en' => 'Department',
                'account_code' => 'CR-0001', 'role' => 'department_head', 'status' => 'pending_first_login',
            ]], 1, 25),
            'departments' => collect([(object) ['id' => 1, 'name_ar' => 'قسم', 'name_en' => 'Department', 'code' => 'VISA', 'status' => 'inactive']]),
            'staffRoles' => StaffAccountPolicy::ROLES,
        ])->render();
        $this->assertStringContainsString('&lt;b&gt;name&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('value="owner"', $html);
        $this->assertStringNotContainsString('name="password"', $html);
        $this->assertStringContainsString('data-busy-label="'.__('owner_accounts.saving').'"', $html);
        $xpath = $this->xpath($html);
        foreach (['department-list', 'department-create'] as $section) {
            $this->assertSame(1, $xpath->query('//section['.$this->cls('card').']['.$this->cls($section).']/*['.$this->cls('card-header').']')->length, $section);
        }
        $this->assertSame(6, $xpath->query('//section['.$this->cls('department-create').']//form//*['.$this->cls('mb-5').'][label]')->length);
        foreach (['display_name_ar' => 'rtl', 'display_name_en' => 'ltr', 'recovery_email' => 'ltr'] as $field => $direction) {
            $this->assertSame(1, $xpath->query('//input[@id="account-'.$field.'"][@name="'.$field.'"][@dir="'.$direction.'"][@required]['.$this->cls('form-control').']')->length, $field);
        }
        foreach (['department' => 'department_id', 'role' => 'role', 'locale' => 'preferred_locale'] as $id => $field) {
            $this->assertSame(1, $xpath->query('//select[@id="account-'.$id.'"][@name="'.$field.'"][@required]['.$this->cls('form-select').']')->length, $field);
        }
        $this->assertSame(1, $xpath->query('//select[@name="role"]/option[@selected][@value="department_head"]')->length);
        $this->assertSame(1, $xpath->query('//select[@name="preferred_locale"]/option[@selected][@value="ar"]')->length);
        $this->assertSame(1, $xpath->query('//select[@name="department_id"][contains(@aria-describedby, "account-department-error")]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="account-department-error"]['.$this->cls('invalid-feedback').']['.$this->cls('d-block').']')->length);
        $this->assertSame(1, $xpath->query('//form[@method="post"][@data-busy-form][@action="'.route('owner.accounts.create', ['lang' => $locale]).'"][input[@name="_token"]]//button[@type="submit"]['.$this->cls('btn').'][@data-submit-button]')->length);
    }

    #[DataProvider('locales')]
    public function test_handoff_contains_credentials_but_language_link_points_to_safe_get_list(string $locale): void
    {
        $html = view('owner.account-handoff', $this->presentation($locale) + [
            'temporaryCredentials' => ['account_code' => 'CR-0001', 'temporary_password' => 'test-only-handoff-password'],
        ])->render();
        $this->assertStringContainsString('test-only-handoff-password', $html);
        $this->assertStringContainsString(e(route('owner.accounts', ['lang' => $locale === 'ar' ? 'en' : 'ar'])), $html);
        $this->assertStringNotContainsString('action="'.e(route('owner.accounts.create', ['lang' => $locale])).'"', $html);
        $this->assertSame(1, substr_count($html, 'test-only-handoff-password'));
        $xpath = $this->xpath($html);
        $this->assertSame(0, $xpath->query('//main[@id="content"]//form')->length);
        $this->assertSame(1, $xpath->query('//main[@id="content"]//a[@href="'.route('owner.accounts', ['lang' => $locale]).'"]')->length);
        foreach (['clipboard', 'localStorage', 'sessionStorage', 'data-copy'] as $leak) {
            $this->assertStringNotContainsString($leak, $html);
        }
    }

    private function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);

        return new DOMXPath($dom);
    }

    private function cls(string $class): string
    {
        return 'contains(concat(" ", normalize-space(@class), " "), " '.$class.' ")';
    }

    public function test_account_page_rejects_guest_without_database_access(): void
    {
        config()->set('onboarding.http_enabled', true);
        config()->set('app.debug', false);
        config()->set('session.http_only', true);
        config()->set('session.driver', 'file');
        $this->app->instance('env', 'local');
        $this->get('/owner/accounts?lang=en')->assertRedirect(route('login', ['lang' => 'en']));
    }

    public static function locales(): array
    {
        return [['ar'], ['en']];
    }
}
