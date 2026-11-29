<?php

namespace Tests\Unit;

use App\Complaints\ComplaintAccess;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

/**
 * EMP-COMPLAINTS synthetic Blade rendering: the menu links for each role, the submit form's hidden-name default and privacy
 * note, the employee's own read-only page with HR's reply, and HR's pages, which show a name only for an identified
 * complaint and a date without time. Authorization and data scope are proven in ComplaintsHttpTest on MariaDB.
 */
class ComplaintViewsTest extends TestCase
{
    private function staff(string $role, string $code = 'VISA', string $locale = 'ar'): array
    {
        app()->setLocale($locale);

        return [
            'user' => (object) ['display_name_ar' => 'موظف', 'display_name_en' => 'Staff', 'account_code' => 'S-000500'],
            'department' => (object) ['code' => $code, 'status' => 'active', 'name_ar' => 'قسم', 'name_en' => 'Department'],
            'role' => $role, 'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'catalogLanguageUrl' => '/x', 'errors' => new ViewErrorBag,
        ];
    }

    private function page(array $items): LengthAwarePaginator
    {
        return new LengthAwarePaginator($items, count($items), 25, 1, ['path' => '/complaints']);
    }

    private function handled(array $overrides = []): object
    {
        return (object) array_replace(['reference' => 'CMP-ABCDEFGH23', 'subject' => 'شكوى <b>اصطناعية</b>', 'body' => "سطر أول\n<script>x</script>",
            'status' => 'submitted', 'identity_mode' => 'anonymous', 'submitted_on' => '2026-11-28', 'acknowledged_at' => null, 'hr_reply' => null,
            'responded_at' => null, 'closed_at' => null, 'identified_name_ar' => null, 'identified_name_en' => null, 'acknowledged_by_ar' => null,
            'acknowledged_by_en' => null, 'responded_by_ar' => null, 'responded_by_en' => null, 'closed_by_ar' => null, 'closed_by_en' => null], $overrides);
    }

    public function test_menu_offers_submission_to_staff_and_handling_to_hr_only(): void
    {
        $this->assertTrue(ComplaintAccess::submits('employee', (object) ['code' => 'VISA', 'status' => 'active']));
        $this->assertTrue(ComplaintAccess::submits('department_head', (object) ['code' => 'VISA', 'status' => 'active']));
        $this->assertFalse(ComplaintAccess::submits('employee', (object) ['code' => 'VISA', 'status' => 'inactive']));
        $this->assertFalse(ComplaintAccess::submits('owner', null));
        $this->assertFalse(ComplaintAccess::handles('department_head', (object) ['code' => 'HR', 'status' => 'active']));
        $this->assertFalse(ComplaintAccess::handles('hr', (object) ['code' => 'VISA', 'status' => 'active']));
        $this->assertTrue(ComplaintAccess::handles('hr', (object) ['code' => 'HR', 'status' => 'active']));

        $employee = view('complaints.index', $this->staff('employee') + ['items' => $this->page([]), 'idempotencyKey' => str_repeat('a', 32)])->render();
        $this->assertStringContainsString(route('staff.complaints.index', ['lang' => 'ar']), $employee);
        $this->assertStringContainsString(e(__('complaints.menu')), $employee);
        $this->assertStringNotContainsString(route('staff.complaints.hr.index', ['lang' => 'ar']), $employee);

        $hr = view('complaints.index', $this->staff('hr', 'HR') + ['items' => $this->page([]), 'idempotencyKey' => str_repeat('a', 32)])->render();
        $this->assertStringContainsString(route('staff.complaints.hr.index', ['lang' => 'ar']), $hr);
        $this->assertStringContainsString(e(__('complaints.menu_hr')), $hr);
    }

    public function test_form_hides_the_name_by_default_explains_its_limits_and_accepts_no_typed_name(): void
    {
        foreach (['ar', 'en'] as $locale) {
            $html = view('complaints.index', $this->staff('employee', 'VISA', $locale) + ['items' => $this->page([]), 'idempotencyKey' => str_repeat('a', 32)])->render();
            $this->assertSame(1, preg_match('/<input[^>]*value="anonymous"[^>]*checked/', $html), $locale);
            $this->assertSame(0, preg_match('/<input[^>]*value="identified"[^>]*checked/', $html), $locale);
            $this->assertStringContainsString(e(__('complaints.privacy_note')), $html, $locale);
            $this->assertStringContainsString(e(__('complaints.identity_final')), $html, $locale);
            $this->assertStringContainsString('action="'.route('staff.complaints.store').'"', $html, $locale);
            $this->assertStringNotContainsString('name="name"', $html, $locale);
            $this->assertStringNotContainsString('type="file"', $html, 'No attachments in this slice.');
            $this->assertStringContainsString('data-complaints-empty', $html, $locale);
        }
    }

    public function test_employee_sees_their_own_complaint_and_the_reply_read_only_and_escaped(): void
    {
        $list = view('complaints.index', $this->staff('employee') + ['idempotencyKey' => str_repeat('a', 32), 'items' => $this->page([(object) [
            'reference' => 'CMP-ABCDEFGH23', 'subject' => 'شكوى <b>اصطناعية</b>', 'status' => 'responded', 'identity_mode' => 'anonymous',
            'submitted_at' => '2026-11-28 08:00:00.000000', 'responded_at' => '2026-11-28 09:00:00.000000']])])->render();
        $this->assertStringContainsString(route('staff.complaints.show', ['reference' => 'CMP-ABCDEFGH23', 'lang' => 'ar']), $list);
        $this->assertStringNotContainsString('<b>اصطناعية</b>', $list);
        $this->assertStringContainsString('data-complaint-status="responded"', $list);

        $show = view('complaints.show', $this->staff('employee') + ['complaint' => (object) ['reference' => 'CMP-ABCDEFGH23', 'subject' => 'شكوى',
            'body' => "سطر أول\n<script>x</script>", 'status' => 'responded', 'identity_mode' => 'anonymous', 'submitted_at' => '2026-11-28 08:00:00.000000',
            'acknowledged_at' => null, 'hr_reply' => "رد <i>الموارد</i>\nسطر", 'responded_at' => '2026-11-28 09:00:00.000000', 'closed_at' => null]])->render();
        $this->assertStringContainsString('سطر أول<br>', $show);
        $this->assertStringNotContainsString('<script>x</script>', $show);
        $this->assertStringContainsString('data-complaint-reply', $show);
        $this->assertStringContainsString(e('رد <i>الموارد</i>'), $show);
        $this->assertStringNotContainsString('<form method="post"', $show, 'No edit, identity change or forwarding.');
    }

    public function test_hr_pages_show_a_name_only_for_an_identified_complaint_and_the_date_without_time(): void
    {
        $list = view('complaints.hr-index', $this->staff('hr', 'HR') + ['status' => null, 'items' => $this->page([$this->handled()])])->render();
        $this->assertStringContainsString(route('staff.complaints.hr.show', ['reference' => 'CMP-ABCDEFGH23', 'lang' => 'ar']), $list);
        $this->assertStringContainsString('2026-11-28', $list);
        $this->assertStringContainsString(e(__('complaints.identities.anonymous')), $list);

        $anonymous = view('complaints.hr-show', $this->staff('hr', 'HR') + ['complaint' => $this->handled()])->render();
        $this->assertStringContainsString('data-complaint-sender="anonymous"', $anonymous);
        $this->assertStringContainsString(e(__('complaints.anonymous_submitter')), $anonymous);
        $this->assertStringNotContainsString('<script>x</script>', $anonymous);
        foreach (['acknowledge', 'respond', 'close'] as $command) {
            $this->assertStringContainsString('action="'.route('staff.complaints.hr.step', ['reference' => 'CMP-ABCDEFGH23', 'command' => $command]).'"', $anonymous, $command);
        }
        $this->assertStringNotContainsString('forward', $anonymous);

        $identified = view('complaints.hr-show', $this->staff('hr', 'HR') + ['complaint' => $this->handled(['identity_mode' => 'identified',
            'identified_name_ar' => 'اسم الحساب', 'identified_name_en' => 'Account Name', 'status' => 'responded', 'hr_reply' => 'رد',
            'responded_at' => '2026-11-28 09:00:00.000000', 'responded_by_ar' => 'الموارد', 'responded_by_en' => 'HR'])])->render();
        $this->assertStringContainsString('data-complaint-sender="identified"', $identified);
        $this->assertStringContainsString('اسم الحساب', $identified);
        $this->assertStringNotContainsString('name="reply"', $identified, 'One reply only.');
        $this->assertStringContainsString(route('staff.complaints.hr.step', ['reference' => 'CMP-ABCDEFGH23', 'command' => 'close']), $identified);

        $closed = view('complaints.hr-show', $this->staff('hr', 'HR') + ['complaint' => $this->handled(['status' => 'closed', 'closed_at' => '2026-11-28 10:00:00.000000',
            'closed_by_ar' => 'الموارد', 'closed_by_en' => 'HR'])])->render();
        $this->assertStringNotContainsString('<form method="post" action="'.route('staff.complaints.hr.step', ['reference' => 'CMP-ABCDEFGH23', 'command' => 'close']), $closed);
    }

    public function test_hr_home_count_is_generic(): void
    {
        $html = view('staff.home', $this->staff('hr', 'HR') + ['complaintsWaiting' => 2, 'sessions' => []])->render();
        $this->assertStringContainsString('data-complaints-summary', $html);
        $this->assertStringContainsString(e(trans_choice('complaints.home_waiting', 2, ['count' => 2])), $html);
        $this->assertStringContainsString(e(route('staff.complaints.hr.index', ['lang' => 'ar', 'status' => 'submitted'])), $html);
        $this->assertStringNotContainsString('data-complaints-summary', view('staff.home', $this->staff('employee') + ['complaintsWaiting' => null, 'sessions' => []])->render());
    }
}
