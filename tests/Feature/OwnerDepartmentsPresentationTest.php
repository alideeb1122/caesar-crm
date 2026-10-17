<?php

namespace Tests\Feature;

use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OwnerDepartmentsPresentationTest extends TestCase
{
    #[DataProvider('locales')]
    public function test_department_form_escapes_records_and_activation_requires_an_explicit_reason(string $locale): void
    {
        app()->setLocale($locale);
        $this->get('/preview/owner?lang='.$locale)->assertOk();
        $html = view('owner.departments', [
            'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'current' => 'departments',
            'overviewUrl' => '/owner', 'departmentsUrl' => '/owner/departments',
            'sessionsUrl' => '/owner/sessions',
            'owner' => (object) ['display_name_ar' => 'حساب اختبار', 'display_name_en' => 'Test account', 'account_code' => 'OWN-TEST'],
            'workspaceUrls' => array_fill_keys(array_merge(...array_values(config('owner_workspace'))), '/owner'),
            'errors' => (new ViewErrorBag)->put('default', new MessageBag(['name_ar' => '<b>Required</b>'])),
            'departments' => new LengthAwarePaginator([(object) ['id' => 12, 'name_ar' => '<script>bad</script>', 'name_en' => '<script>bad</script>', 'code' => 'VISA', 'status' => 'inactive']], 1, 25),
        ])->render();
        $this->assertStringContainsString(__('owner_departments.title'), $html);
        $this->assertStringContainsString('&lt;script&gt;bad&lt;/script&gt;', $html);
        foreach (['code', 'name_ar', 'name_en', 'display_order'] as $field) {
            $this->assertStringContainsString('name="'.$field.'"', $html);
        }
        $this->assertStringContainsString(__('owner_departments.inactive'), $html);
        $this->assertStringNotContainsString('name="status"', $html);
        $this->assertStringContainsString('/owner/departments/12/activate', $html);
        $this->assertStringContainsString('name="reason"', $html);
        $this->assertStringContainsString(__('owner_departments.leader_required'), $html);
        $this->assertStringContainsString('aria-describedby="department-name_ar-error"', $html);
        $this->assertStringContainsString('&lt;b&gt;Required&lt;/b&gt;', $html);
        $this->assertStringContainsString('class="panel-heading"', $html);
        $this->assertStringContainsString('data-busy-form', $html);
        $this->assertStringContainsString('data-busy-label="'.__('owner_departments.saving').'"', $html);
        $this->assertStringContainsString('data-submit-spinner', $html);
        $this->assertStringContainsString('role="status" aria-live="polite"', $html);
        $this->assertStringContainsString('js/owner-session.js?v='.substr(hash_file('sha256', public_path('js/owner-session.js')), 0, 12), $html);
        $this->assertStringContainsString('js/form-feedback.js?v='.substr(hash_file('sha256', public_path('js/form-feedback.js')), 0, 12), $html);
    }

    public function test_department_page_requires_owner_session_before_reading_database(): void
    {
        config()->set('onboarding.http_enabled', true);
        config()->set('app.debug', false);
        config()->set('session.http_only', true);
        config()->set('session.driver', 'file');
        $this->app->instance('env', 'local');
        $this->get('/owner/departments?lang=en')->assertRedirect(route('login', ['lang' => 'en']));
    }

    public static function locales(): array
    {
        return [['ar'], ['en']];
    }
}
