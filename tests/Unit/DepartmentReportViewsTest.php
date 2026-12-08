<?php

namespace Tests\Unit;

use App\Http\Controllers\OwnerController;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * DEPARTMENT-DAILY-REPORTS screens with synthetic data and no database, in Arabic and English: the writer's permanent
 * entry (menu and home) for heads and HR only, the form with its labels and three actions, the sent state with its files
 * and a retry only after a failure, the preview, and the Owner's day with sent and missing departments. Access, drafts,
 * sending and retries are proven over HTTP in DepartmentDailyReportsHttpTest on MariaDB.
 */
class DepartmentReportViewsTest extends TestCase
{
    public static function locales(): array
    {
        return ['ar' => ['ar'], 'en' => ['en']];
    }

    private function shell(string $role, string $code, string $locale): array
    {
        app()->setLocale($locale);

        return [
            'user' => (object) ['id' => 7, 'display_name_ar' => 'رئيسة الفيزا', 'display_name_en' => 'Visa head', 'account_code' => 'CR-000007'],
            'department' => (object) ['code' => $code, 'status' => 'active', 'name_ar' => 'قسم الفيزا', 'name_en' => 'Visa'],
            'role' => $role, 'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'catalogLanguageUrl' => '/x', 'errors' => new ViewErrorBag, 'sessions' => [],
        ];
    }

    private function writer(): object
    {
        return (object) ['id' => 7, 'role' => 'department_head', 'account_code' => 'CR-000007', 'name_ar' => 'رئيسة الفيزا', 'name_en' => 'Visa head',
            'department_id' => 2, 'department_code' => 'VISA', 'department_ar' => 'قسم الفيزا', 'department_en' => 'Visa'];
    }

    private function payload(): array
    {
        return ['version' => 1, 'report_date' => '2026-11-01', 'submitted_at' => '2026-11-01 12:00:00.000000', 'title' => 'تقرير الفيزا', 'summary' => 'أنجزنا الطلبات.',
            'obstacles' => null, 'department' => ['code' => 'VISA', 'name_ar' => 'قسم الفيزا', 'name_en' => 'Visa'],
            'submitter' => ['account_code' => 'CR-000007', 'name_ar' => 'رئيسة الفيزا', 'name_en' => 'Visa head', 'role' => 'department_head'],
            'facts' => ['provider' => 'visa', 'state' => 'ready', 'basis' => ['kind' => 'civil_day', 'date' => '2026-11-01'], 'counts' => ['visa_created' => 1, 'visa_issued' => 0],
                'tables' => [['key' => 'visa_created', 'rows' => [['reference' => 'VIS-000101', 'time' => '2026-11-01 06:00:00.000000', 'status' => 'submitted',
                    'destination_ar' => 'ألمانيا', 'destination_en' => 'Germany', 'employee_ar' => 'موظف', 'employee_en' => 'Employee']]], ['key' => 'visa_issued', 'rows' => []]],
                'truncated' => false]];
    }

    private function sent(string $state, ?string $error = null): object
    {
        return (object) ['id' => 9, 'status' => 'submitted', 'report_date' => '2026-11-01', 'submitted_at' => '2026-11-01 12:00:00.000000', 'state' => $state,
            'delivery_error' => $error, 'xlsx_key' => str_repeat('a', 32), 'payload' => $this->payload()];
    }

    #[DataProvider('locales')]
    public function test_heads_and_hr_get_the_menu_and_home_entry_and_employees_do_not(string $locale): void
    {
        foreach ([['department_head', 'VISA', true], ['department_head', 'FINANCE', true], ['hr', 'HR', true], ['employee', 'VISA', false]] as [$role, $code, $writes]) {
            $html = view('staff.home', $this->shell($role, $code, $locale) + ['dailyReport' => $writes ? ['date' => '2026-11-01', 'state' => 'draft'] : null])->render();
            $this->assertSame($writes, str_contains($html, 'data-daily-report-nav'), $role.' '.$code);
            $this->assertSame($writes, str_contains($html, 'data-daily-report-entry="draft"'), $role.' '.$code);
            if ($writes) {
                $this->assertStringContainsString(e(__('department_reports.menu')), $html);
                $this->assertStringContainsString(e(__('department_reports.entry.draft', ['date' => '2026-11-01'])), $html);
                $this->assertLessThan(strpos($html, 'staff/calendar'), strpos($html, 'data-daily-report-nav'), 'The entry leads the menu.');
            }
        }
    }

    #[DataProvider('locales')]
    public function test_the_form_has_the_approved_labels_three_actions_and_no_numeric_field(string $locale): void
    {
        $html = view('department-reports.writer', $this->shell('department_head', 'VISA', $locale) + ['writer' => $this->writer(), 'date' => '2026-11-01', 'report' => null,
            'provider' => 'visa', 'title' => 'التقرير اليومي — قسم الفيزا — 2026-11-01', 'recent' => []])->render();
        foreach (['fields.title', 'fields.summary', 'fields.obstacles', 'fields.facts', 'actions.save', 'actions.preview', 'actions.send', 'providers.visa'] as $key) {
            $this->assertStringContainsString(e(__('department_reports.'.$key)), $html, $key);
        }
        if ($locale === 'ar') {
            foreach (['عنوان التقرير', 'ملخّص أعمال اليوم', 'المشاكل والعقبات', 'أرقام اليوم من النظام', 'إرسال تقرير اليوم', 'تقريري اليومي'] as $label) {
                $this->assertStringContainsString($label, $html);
            }
        }
        $this->assertStringContainsString('value="'.e('التقرير اليومي — قسم الفيزا — 2026-11-01').'"', $html);
        $this->assertStringContainsString('name="lock_version" value="0"', $html);
        foreach (['name="department', 'name="created_by', 'name="visa_', 'type="number"'] as $absent) {
            $this->assertStringNotContainsString($absent, $html, 'The server decides who, where and how many.');
        }
        $this->assertStringContainsString(e(__('department_reports.recent_empty')), $html);
    }

    #[DataProvider('locales')]
    public function test_a_sent_report_offers_its_files_and_a_retry_only_after_a_failure(string $locale): void
    {
        foreach (['delivered' => false, 'unknown' => false, 'failed' => true] as $state => $retry) {
            $html = view('department-reports.writer', $this->shell('department_head', 'VISA', $locale) + ['writer' => $this->writer(), 'date' => '2026-11-01',
                'report' => $this->sent($state, $state === 'delivered' ? null : 'smtp_rejected'), 'provider' => 'visa', 'title' => '', 'recent' => []])->render();
            $this->assertStringNotContainsString('data-daily-report-form', $html);
            $this->assertStringContainsString('data-report-delivery="'.$state.'"', $html);
            $this->assertStringContainsString(route('staff.daily-report.file', ['id' => 9, 'kind' => 'docx', 'lang' => $locale]), $html);
            $this->assertStringContainsString(route('staff.daily-report.file', ['id' => 9, 'kind' => 'xlsx', 'lang' => $locale]), $html);
            $this->assertSame($retry, str_contains($html, 'data-report-retry'), $state);
        }
    }

    #[DataProvider('locales')]
    public function test_the_preview_shows_the_payload_and_sends_the_saved_version(string $locale): void
    {
        $html = view('department-reports.preview', $this->shell('department_head', 'VISA', $locale) + ['payload' => $this->payload(), 'lock_version' => 3, 'ready' => true])->render();
        $this->assertStringContainsString('تقرير الفيزا', $html);
        $this->assertStringContainsString('data-report-count="visa_created">1<', $html);
        $this->assertStringContainsString('VIS-000101', $html);
        $this->assertStringContainsString(e(__('department_reports.document.no_obstacles')), $html);
        $this->assertStringContainsString('name="lock_version" value="3"', $html);
        $this->assertStringContainsString('action="'.route('staff.daily-report.send').'"', $html);
        $notReady = view('department-reports.preview', $this->shell('department_head', 'VISA', $locale) + ['payload' => ['summary' => ''] + $this->payload(), 'lock_version' => 3, 'ready' => false])->render();
        $this->assertStringNotContainsString('data-daily-report-preview-send', $notReady);
        $this->assertStringContainsString(e(__('department_reports.validation.summary_required')), $notReady);
    }

    #[DataProvider('locales')]
    public function test_the_owner_day_shows_sent_and_missing_departments_with_files_and_filters(string $locale): void
    {
        app()->setLocale($locale);
        $owner = (object) ['display_name_ar' => 'مالك', 'display_name_en' => 'Owner', 'account_code' => 'OWN-TEST'];
        $visa = (object) ['id' => 2, 'code' => 'VISA', 'name_ar' => 'قسم الفيزا', 'name_en' => 'Visa', 'status' => 'active'];
        $hr = (object) ['id' => 3, 'code' => 'HR', 'name_ar' => 'الموارد البشرية', 'name_en' => 'Human Resources', 'status' => 'active'];
        $html = view('department-reports.owner-index', OwnerController::presentation($locale, $owner, 'department-reports') + ['errors' => new ViewErrorBag, 'languageUrl' => '/x',
            'invalid' => null, 'pageTitle' => __('department_reports.owner.title'),
            'day' => ['date' => '2026-11-01', 'today' => '2026-11-01', 'department' => null, 'departments' => [$visa, $hr], 'sent' => 1, 'missing' => 1,
                'rows' => [['department' => $visa, 'report' => $this->sent('failed', 'smtp_rejected')], ['department' => $hr, 'report' => null]]]])->render();
        $this->assertStringContainsString('data-owner-report-department="VISA" data-owner-report-state="sent"', $html);
        $this->assertStringContainsString('data-owner-report-department="HR" data-owner-report-state="missing"', $html);
        $this->assertStringContainsString(route('owner.department-reports.file', ['id' => 9, 'kind' => 'docx', 'lang' => $locale]), $html);
        $this->assertStringContainsString(route('owner.department-reports.show', ['id' => 9, 'lang' => $locale]), $html);
        $this->assertStringContainsString('data-report-delivery="failed"', $html);
        $this->assertStringNotContainsString('data-report-retry', $html, 'The Owner never commands.');
        $this->assertStringContainsString('name="date"', $html);
        $this->assertStringContainsString('name="department"', $html);
        $this->assertStringContainsString('aria-current="page"', $html);
        $this->assertStringContainsString(e(__('department_reports.owner.menu')), $html);
    }

    public function test_a_refusal_is_shown_on_the_form(): void
    {
        $errors = (new ViewErrorBag)->put('default', new MessageBag(['report' => [__('department_reports.refused.stale', [], 'ar')]]));
        $html = view('department-reports.writer', ['errors' => $errors] + $this->shell('department_head', 'VISA', 'ar') + ['writer' => $this->writer(), 'date' => '2026-11-01',
            'report' => null, 'provider' => null, 'title' => 'x', 'recent' => []])->render();
        $this->assertStringContainsString('data-report-refused', $html);
        $this->assertStringContainsString(e(__('department_reports.providers.none', [], 'ar')), $html);
    }
}
