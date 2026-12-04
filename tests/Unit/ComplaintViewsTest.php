<?php

namespace Tests\Unit;

use App\Complaints\ComplaintAccess;
use App\Complaints\EmployeeComplaints;
use App\Http\Controllers\OwnerController;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

/**
 * Employee complaints, synthetic Blade rendering: the menu links for each role; the short form (category, subject, details,
 * optional attachment, the hidden-name default and its privacy notes); the employee's own page with HR's questions, their
 * replies and the outcome; HR's pages with the four steps, a name only for an identified complaint and dates without time;
 * and the Owner's read-only pages (D-283), which carry no form. Authorization, data scope and redaction over real HTTP are
 * proven in ComplaintsHttpTest on MariaDB.
 */
class ComplaintViewsTest extends TestCase
{
    private function staff(string $role, string $code = 'VISA', string $locale = 'ar'): array
    {
        app()->setLocale($locale);

        return [
            'user' => (object) ['id' => 7, 'display_name_ar' => 'موظف', 'display_name_en' => 'Staff', 'account_code' => 'S-000500'],
            'department' => (object) ['code' => $code, 'status' => 'active', 'name_ar' => 'قسم', 'name_en' => 'Department'],
            'role' => $role, 'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'catalogLanguageUrl' => '/x', 'errors' => new ViewErrorBag,
        ];
    }

    private function owner(string $locale = 'ar'): array
    {
        app()->setLocale($locale);

        return OwnerController::presentation($locale, (object) ['id' => 1, 'display_name_ar' => 'المالك', 'display_name_en' => 'Owner', 'account_code' => 'O-000001'], 'hr')
            + ['languageUrl' => '/x', 'pageTitle' => 'x', 'errors' => new ViewErrorBag, 'hrTab' => 'complaints'];
    }

    private function page(array $items): LengthAwarePaginator
    {
        return new LengthAwarePaginator($items, count($items), 25, 1, ['path' => '/complaints']);
    }

    private function handled(array $overrides = []): object
    {
        return (object) array_replace(['reference' => 'CMP-ABCDEFGH23', 'category' => 'workload', 'subject' => 'شكوى <b>اصطناعية</b>', 'body' => "سطر أول\n<script>x</script>",
            'status' => 'submitted', 'identity_mode' => 'anonymous', 'submitted_on' => '2026-11-28', 'acknowledged_at' => null, 'hr_reply' => null,
            'responded_at' => null, 'closed_at' => null, 'outcome' => null, 'assigned_at' => null, 'assignee_user_id' => null, 'identified_name_ar' => null,
            'identified_name_en' => null, 'reviewer_ar' => null, 'reviewer_en' => null, 'acknowledged_by_ar' => null, 'acknowledged_by_en' => null,
            'responded_by_ar' => null, 'responded_by_en' => null, 'closed_by_ar' => null, 'closed_by_en' => null, 'messages' => [], 'attachment' => null], $overrides);
    }

    private function listed(array $overrides = []): object
    {
        return (object) array_replace(['reference' => 'CMP-ABCDEFGH23', 'category' => 'pay', 'subject' => 'شكوى', 'status' => 'acknowledged', 'identity_mode' => 'anonymous',
            'submitted_on' => '2026-11-28', 'reviewer_ar' => 'مراجع الموارد', 'reviewer_en' => 'HR reviewer', 'last_kind' => 'employee_reply'], $overrides);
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

    public function test_short_form_asks_for_a_category_an_optional_file_and_hides_the_name_by_default(): void
    {
        foreach (['ar', 'en'] as $locale) {
            $html = view('complaints.index', $this->staff('employee', 'VISA', $locale) + ['items' => $this->page([]), 'idempotencyKey' => str_repeat('a', 32)])->render();
            $this->assertSame(1, preg_match('/<form[^>]*action="'.preg_quote(route('staff.complaints.store'), '/').'"[^>]*enctype="multipart\/form-data"/', $html), $locale);
            $this->assertSame(1, preg_match('/<select[^>]*name="category"[^>]*required/', $html), $locale);
            foreach (EmployeeComplaints::CATEGORIES as $category) {
                $this->assertStringContainsString('value="'.$category.'"', $html, $locale);
                $this->assertStringContainsString(e(__('complaints.categories.'.$category)), $html, $locale);
            }
            $this->assertSame(1, preg_match('/<input[^>]*type="file"[^>]*name="attachment"[^>]*accept="[^"]*application\/pdf/', $html), $locale);
            $this->assertSame(0, preg_match('/<input[^>]*name="attachment"[^>]*required/', $html), 'The attachment is optional.');
            $this->assertSame(1, preg_match('/<input[^>]*value="anonymous"[^>]*checked/', $html), $locale);
            $this->assertSame(0, preg_match('/<input[^>]*value="identified"[^>]*checked/', $html), $locale);
            foreach (['privacy_note', 'attachment_privacy', 'identity_final', 'identity_anonymous_help', 'identity_identified_help'] as $copy) {
                $this->assertStringContainsString(e(__('complaints.'.$copy)), $html, $locale.' '.$copy);
            }
            $this->assertStringNotContainsString('name="name"', $html, $locale);
            $this->assertStringContainsString('data-complaints-empty', $html, $locale);
        }
    }

    public function test_employee_sees_questions_their_replies_and_the_outcome_but_never_internal_notes_or_hr_names(): void
    {
        $list = view('complaints.index', $this->staff('employee') + ['idempotencyKey' => str_repeat('a', 32), 'items' => $this->page([(object) [
            'reference' => 'CMP-ABCDEFGH23', 'category' => null, 'subject' => 'شكوى <b>اصطناعية</b>', 'status' => 'clarification', 'identity_mode' => 'anonymous',
            'submitted_at' => '2026-11-28 08:00:00.000000', 'responded_at' => null, 'closed_at' => null]])])->render();
        $this->assertStringContainsString(route('staff.complaints.show', ['reference' => 'CMP-ABCDEFGH23', 'lang' => 'ar']), $list);
        $this->assertStringNotContainsString('<b>اصطناعية</b>', $list);
        $this->assertStringContainsString(e(__('complaints.states_mine.clarification')), $list);
        $this->assertStringContainsString(e(__('complaints.category_legacy')), $list, 'An older complaint has no category.');

        $own = fn (array $overrides) => (object) array_replace(['reference' => 'CMP-ABCDEFGH23', 'category' => 'conduct', 'subject' => 'شكوى',
            'body' => "سطر أول\n<script>x</script>", 'status' => 'clarification', 'identity_mode' => 'anonymous', 'submitted_at' => '2026-11-28 08:00:00.000000',
            'acknowledged_at' => '2026-11-28 08:30:00.000000', 'hr_reply' => null, 'responded_at' => null, 'closed_at' => null, 'outcome' => null,
            'messages' => [(object) ['kind' => 'clarification', 'body' => 'متى حدث <i>ذلك</i>؟', 'created_at' => '2026-11-28 09:00:00.000000']],
            'attachment' => (object) ['mime_type' => 'application/pdf', 'size_bytes' => 2048]], $overrides);
        $asked = view('complaints.show', $this->staff('employee') + ['complaint' => $own([])])->render();
        $this->assertStringContainsString('سطر أول<br>', $asked);
        $this->assertStringNotContainsString('<script>x</script>', $asked);
        $this->assertStringContainsString(e('متى حدث <i>ذلك</i>؟'), $asked);
        $this->assertStringContainsString('action="'.route('staff.complaints.reply', ['reference' => 'CMP-ABCDEFGH23']).'"', $asked);
        $this->assertStringContainsString(route('staff.complaints.attachment', ['reference' => 'CMP-ABCDEFGH23', 'lang' => 'ar']), $asked);
        $this->assertStringContainsString('PDF · 2 KB', $asked);
        $this->assertStringNotContainsString(e(__('complaints.messages.internal_note')), $asked);

        $closed = view('complaints.show', $this->staff('employee') + ['complaint' => $own(['status' => 'closed', 'closed_at' => '2026-11-29 08:00:00.000000',
            'outcome' => 'تمت <b>معالجة</b> الجدول', 'messages' => [
                (object) ['kind' => 'clarification', 'body' => 'سؤال', 'created_at' => '2026-11-28 09:00:00.000000'],
                (object) ['kind' => 'employee_reply', 'body' => 'توضيحي', 'created_at' => '2026-11-28 10:00:00.000000'],
            ]])])->render();
        $this->assertStringContainsString('data-complaint-outcome-text', $closed);
        $this->assertStringContainsString(e('تمت <b>معالجة</b> الجدول'), $closed);
        $this->assertStringContainsString(e(__('complaints.messages.employee_reply_mine')), $closed);
        $this->assertStringNotContainsString('data-complaint-reply-form', $closed, 'A reply form only while HR asks.');
        $this->assertSame(0, preg_match('/<form method="post" action="[^"]*complaints/', $closed), 'No edit, identity change or forwarding.');
    }

    public function test_hr_pages_show_steps_a_name_only_for_an_identified_complaint_and_dates_without_time(): void
    {
        $list = view('complaints.hr-index', $this->staff('hr', 'HR') + ['status' => null, 'items' => $this->page([$this->listed(), $this->listed(['category' => null,
            'reference' => 'CMP-ZZZZZZZZ22', 'status' => 'submitted', 'reviewer_ar' => null, 'reviewer_en' => null, 'last_kind' => null])])])->render();
        $this->assertStringContainsString(route('staff.complaints.hr.show', ['reference' => 'CMP-ABCDEFGH23', 'lang' => 'ar']), $list);
        $this->assertStringContainsString('data-complaint-replied', $list);
        $this->assertStringContainsString('مراجع الموارد', $list);
        $this->assertStringContainsString(e(__('complaints.unassigned')), $list);
        $this->assertStringContainsString(e(__('complaints.category_legacy')), $list);
        $this->assertStringContainsString(e(route('staff.complaints.hr.index', ['lang' => 'ar', 'status' => 'clarification'])), $list);

        $anonymous = view('complaints.hr-show', $this->staff('hr', 'HR') + ['complaint' => $this->handled([
            'attachment' => (object) ['mime_type' => 'image/png', 'size_bytes' => 3 * 1048576],
            'messages' => [(object) ['kind' => 'employee_reply', 'body' => 'رد الموظف', 'created_on' => '2026-11-29', 'author_ar' => null, 'author_en' => null],
                (object) ['kind' => 'internal_note', 'body' => 'ملاحظة <b>داخلية</b>', 'created_on' => '2026-11-29', 'created_at' => '2026-11-29 10:00:00.000000',
                    'author_ar' => 'موظفة الموارد', 'author_en' => 'HR officer']],
        ])])->render();
        $this->assertStringContainsString('data-complaint-sender="anonymous"', $anonymous);
        $this->assertStringContainsString(e(__('complaints.anonymous_submitter')), $anonymous);
        $this->assertStringNotContainsString('<script>x</script>', $anonymous);
        foreach (['take', 'clarify', 'note', 'close'] as $command) {
            $this->assertStringContainsString('action="'.route('staff.complaints.hr.step', ['reference' => 'CMP-ABCDEFGH23', 'command' => $command]).'"', $anonymous, $command);
        }
        $this->assertStringContainsString(route('staff.complaints.hr.attachment', ['reference' => 'CMP-ABCDEFGH23', 'lang' => 'ar']), $anonymous);
        $this->assertStringContainsString('PNG · 3.0 MB', $anonymous);
        $this->assertStringContainsString(e(__('complaints.internal_note_hint')), $anonymous);
        $this->assertStringContainsString(e('ملاحظة <b>داخلية</b>'), $anonymous);
        // The employee's reply shows its date only.
        $this->assertStringContainsString('<span dir="ltr">2026-11-29</span></p>', $anonymous);
        $this->assertStringNotContainsString('forward', $anonymous);

        $identified = view('complaints.hr-show', $this->staff('hr', 'HR') + ['complaint' => $this->handled(['identity_mode' => 'identified',
            'identified_name_ar' => 'اسم الحساب', 'identified_name_en' => 'Account Name', 'status' => 'acknowledged', 'acknowledged_at' => '2026-11-28 09:00:00.000000',
            'acknowledged_by_ar' => 'الموارد', 'acknowledged_by_en' => 'HR', 'assignee_user_id' => 7, 'reviewer_ar' => 'موظف', 'reviewer_en' => 'Staff'])])->render();
        $this->assertStringContainsString('data-complaint-sender="identified"', $identified);
        $this->assertStringContainsString('اسم الحساب', $identified);
        $this->assertStringContainsString('data-complaint-mine', $identified, 'The current reviewer is told so instead of a take button.');
        $this->assertStringNotContainsString(route('staff.complaints.hr.step', ['reference' => 'CMP-ABCDEFGH23', 'command' => 'take']), $identified);

        $closed = view('complaints.hr-show', $this->staff('hr', 'HR') + ['complaint' => $this->handled(['status' => 'closed', 'closed_at' => '2026-11-28 10:00:00.000000',
            'closed_by_ar' => 'الموارد', 'closed_by_en' => 'HR', 'outcome' => 'النتيجة'])])->render();
        foreach (['take', 'clarify', 'close'] as $command) {
            $this->assertStringNotContainsString('action="'.route('staff.complaints.hr.step', ['reference' => 'CMP-ABCDEFGH23', 'command' => $command]).'"', $closed, $command);
        }
        $this->assertStringContainsString('action="'.route('staff.complaints.hr.step', ['reference' => 'CMP-ABCDEFGH23', 'command' => 'note']).'"', $closed);
        $this->assertStringContainsString('data-complaint-outcome-text', $closed);
    }

    public function test_owner_pages_are_read_only_and_anonymous_stays_anonymous(): void
    {
        $list = view('owner.hr-complaints', $this->owner() + ['status' => null, 'items' => $this->page([$this->listed()])])->render();
        $this->assertStringContainsString(route('owner.hr.complaints.show', ['reference' => 'CMP-ABCDEFGH23', 'lang' => 'ar']), $list);
        $this->assertStringNotContainsString(route('staff.complaints.hr.show', ['reference' => 'CMP-ABCDEFGH23', 'lang' => 'ar']), $list);
        $this->assertStringContainsString('data-owner-hr-tabs', $list);

        $detail = view('owner.hr-complaint', $this->owner() + ['complaint' => $this->handled(['status' => 'acknowledged', 'acknowledged_at' => '2026-11-28 09:00:00.000000',
            'reviewer_ar' => 'موظفة الموارد', 'reviewer_en' => 'HR officer', 'attachment' => (object) ['mime_type' => 'application/pdf', 'size_bytes' => 10]])])->render();
        $this->assertStringContainsString('data-complaint-read-only', $detail);
        $this->assertStringContainsString('data-complaint-sender="anonymous"', $detail);
        $this->assertStringContainsString('موظفة الموارد', $detail);
        $this->assertStringContainsString(route('owner.hr.complaints.attachment', ['reference' => 'CMP-ABCDEFGH23', 'lang' => 'ar']), $detail);
        // The only form on an Owner page is the shell's own sign-out.
        $this->assertSame(1, preg_match_all('/<form[^>]*method="post"/', $detail));
        $this->assertSame(0, preg_match('/<textarea|staff\/complaints|data-complaint-actions/', $detail));
    }

    public function test_hr_home_count_is_generic(): void
    {
        $html = view('staff.home', $this->staff('hr', 'HR') + ['complaintsWaiting' => 2, 'sessions' => []])->render();
        $this->assertStringContainsString('data-complaints-summary', $html);
        $this->assertStringContainsString(e(trans_choice('complaints.home_waiting', 2, ['count' => 2])), $html);
        $this->assertStringContainsString(e(route('staff.complaints.hr.index', ['lang' => 'ar', 'status' => 'submitted'])), $html);
        $this->assertStringNotContainsString('data-complaints-summary', view('staff.home', $this->staff('employee') + ['complaintsWaiting' => null, 'sessions' => []])->render());
        $awaiting = view('staff.home', $this->staff('employee') + ['complaintsAwaitingMe' => 1, 'sessions' => []])->render();
        $this->assertStringContainsString('data-complaints-awaiting-me', $awaiting);
        $this->assertStringContainsString(e(trans_choice('complaints.home_awaiting_me', 1, ['count' => 1])), $awaiting);
    }
}
