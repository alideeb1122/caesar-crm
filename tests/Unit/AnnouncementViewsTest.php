<?php

namespace Tests\Unit;

use App\Http\Controllers\OwnerController;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

/**
 * ADMIN-ANNOUNCEMENTS synthetic Blade rendering: the recipient's read-only list and page (no reply, acknowledgement or
 * completion), each publisher's audience choice, the administrative record with or without a withdrawal, and announcement
 * notices in the shared inbox. Authorization and data scope are proven in AnnouncementsHttpTest on MariaDB.
 */
class AnnouncementViewsTest extends TestCase
{
    private function staff(string $role, string $locale = 'ar'): array
    {
        app()->setLocale($locale);

        return [
            'user' => (object) ['display_name_ar' => 'موظف', 'display_name_en' => 'Staff', 'account_code' => 'S-000500'],
            'department' => (object) ['code' => 'VISA', 'status' => 'active', 'name_ar' => 'الفيزا', 'name_en' => 'Visa'],
            'role' => $role, 'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'catalogLanguageUrl' => '/x', 'errors' => new ViewErrorBag,
            'viewer' => (object) ['id' => 7, 'role' => $role, 'role_id' => 2, 'department_id' => 9], 'shellLayout' => 'staff.layout', 'area' => 'staff',
        ];
    }

    private function owner(): array
    {
        app()->setLocale('ar');

        return OwnerController::presentation('ar', (object) ['id' => 1, 'display_name_ar' => 'المالك', 'display_name_en' => 'Owner', 'account_code' => 'O-000001'], 'announcements')
            + ['shellLayout' => 'owner.layout', 'area' => 'owner', 'languageUrl' => '/x', 'errors' => new ViewErrorBag,
                'viewer' => (object) ['id' => 1, 'role' => 'owner', 'role_id' => 1, 'department_id' => null]];
    }

    private function managed(array $overrides = []): object
    {
        return (object) array_replace(['id' => 31, 'title' => 'تعميم <b>الدوام</b>', 'body' => "سطر أول\n<script>x</script>", 'status' => 'active', 'audience' => 'department',
            'audience_department_id' => 9, 'creator_user_id' => 7, 'creator_role' => 'department_head', 'creator_department_id' => 9,
            'published_at' => '2026-11-26 08:00:00.000000', 'withdrawn_at' => null, 'creator_name_ar' => 'رئيس', 'creator_name_en' => 'Head',
            'department_name_ar' => 'الفيزا', 'department_name_en' => 'Visa', 'recipient_count' => 4, 'opened_count' => 1,
            'withdrawal_reason' => null, 'withdrawn_by_role' => null, 'withdrawn_by_name_ar' => null, 'withdrawn_by_name_en' => null], $overrides);
    }

    private function page(array $items): LengthAwarePaginator
    {
        return new LengthAwarePaginator($items, count($items), 25, 1, ['path' => '/announcements']);
    }

    public function test_recipient_list_and_page_are_read_only_and_escaped(): void
    {
        $list = view('announcements.index', $this->staff('employee') + ['view' => 'received', 'departments' => [], 'idempotencyKey' => str_repeat('a', 32),
            'items' => $this->page([(object) ['id' => 31, 'title' => 'تعميم <b>الدوام</b>', 'audience' => 'company', 'creator_role' => 'hr',
                'published_at' => '2026-11-26 08:00:00.000000', 'opened_at' => null, 'creator_name_ar' => 'الموارد', 'creator_name_en' => 'HR']])])->render();
        $this->assertStringContainsString(route('staff.announcements.show', ['id' => 31, 'lang' => 'ar']), $list);
        $this->assertStringContainsString('data-announcement-new', $list);
        // The title stays a link, and a labelled open action with the eye icon points at the same detail.
        $this->assertSame(2, substr_count($list, 'href="'.route('staff.announcements.show', ['id' => 31, 'lang' => 'ar']).'"'));
        $this->assertMatchesRegularExpression('/<a class="btn btn-outline-primary announcement-open" href="[^"]+" aria-describedby="announcement-31-title" data-announcement-open><i class="ti tabler-eye" aria-hidden="true"><\/i><span>'.preg_quote(e(__('announcements.open')), '/').'<\/span><\/a>/u', $list);
        $this->assertStringContainsString('id="announcement-31-title"', $list);
        // New is written out (with the not-opened meaning for screen readers), not shown by colour alone.
        $this->assertStringContainsString(e(__('announcements.new_label')).'<span class="visually-hidden"> — '.e(__('announcements.not_opened')).'</span>', $list);
        $this->assertStringNotContainsString('<b>الدوام</b>', $list);
        $this->assertStringNotContainsString('name="idempotency_key"', $list, 'An employee has no publishing form.');
        $this->assertStringNotContainsString('view=published', $list, 'An employee has no published view.');
        $this->assertStringContainsString(route('staff.announcements.index', ['lang' => 'ar']), $list, 'The staff menu links the page.');
        $opened = view('announcements.index', $this->staff('employee', 'en') + ['view' => 'received', 'departments' => [], 'idempotencyKey' => str_repeat('a', 32),
            'items' => $this->page([(object) ['id' => 32, 'title' => 'Read before', 'audience' => 'company', 'creator_role' => 'hr',
                'published_at' => '2026-11-26 08:00:00.000000', 'opened_at' => '2026-11-26 09:00:00.000000', 'creator_name_ar' => 'الموارد', 'creator_name_en' => 'HR']])])->render();
        $this->assertStringNotContainsString('data-announcement-new', $opened, 'An opened announcement is no longer new.');
        $this->assertStringContainsString('>Open announcement</span>', $opened, 'The open action stays available after opening.');

        $show = view('announcements.show', $this->staff('employee') + ['announcement' => (object) ['id' => 31, 'title' => 'تعميم', 'body' => "سطر أول\n<script>x</script>",
            'audience' => 'company', 'audience_department_id' => null, 'creator_user_id' => 3, 'creator_role' => 'hr', 'published_at' => '2026-11-26 08:00:00.000000',
            'opened_at' => '2026-11-26 09:00:00.000000', 'creator_name_ar' => 'الموارد', 'creator_name_en' => 'HR', 'department_name_ar' => null, 'department_name_en' => null]])->render();
        $this->assertStringContainsString('سطر أول<br>', $show);
        $this->assertStringNotContainsString('<script>x</script>', $show);
        $this->assertStringContainsString('data-announcement-opened', $show);
        $this->assertStringNotContainsString('<form method="post"', $show, 'No reply, acknowledgement or completion.');
    }

    public function test_each_publisher_sees_only_its_own_audience_choice(): void
    {
        $data = ['view' => 'published', 'idempotencyKey' => str_repeat('b', 32), 'items' => $this->page([$this->managed()])];
        $owner = view('announcements.index', $this->owner() + $data + ['departments' => [(object) ['id' => 9, 'name_ar' => 'الفيزا', 'name_en' => 'Visa']]])->render();
        $this->assertStringContainsString('action="'.route('owner.announcements.store').'"', $owner);
        $this->assertStringContainsString('name="department_id"', $owner);
        $this->assertStringContainsString('value="company"', $owner);
        $this->assertStringContainsString(route('owner.announcements.manage', ['id' => 31, 'lang' => 'ar']), $owner);
        $this->assertStringContainsString('1 / 4', $owner);

        foreach (['hr' => 'announcements.audience_company', 'department_head' => 'announcements.audience_own_department'] as $role => $label) {
            $html = view('announcements.index', $this->staff($role) + $data + ['departments' => []])->render();
            $this->assertStringContainsString('action="'.route('staff.announcements.store').'"', $html, $role);
            $this->assertStringNotContainsString('name="department_id"', $html, $role);
            $this->assertStringNotContainsString('name="audience"', $html, $role);
            $this->assertStringContainsString(e(__($label)), $html, $role);
            $this->assertStringContainsString(e(__('announcements.snapshot_note')), $html, $role);
        }
    }

    public function test_administrative_record_offers_withdrawal_only_while_active_and_keeps_the_reason(): void
    {
        $recipients = $this->page([(object) ['recipient_user_id' => 8, 'opened_at' => null, 'display_name_ar' => 'موظف', 'display_name_en' => 'Staff',
            'account_code' => 'S-000501', 'department_name_ar' => 'الفيزا', 'department_name_en' => 'Visa']]);
        $active = view('announcements.manage', $this->staff('department_head') + ['announcement' => $this->managed(), 'recipients' => $recipients, 'canWithdraw' => true])->render();
        $this->assertStringContainsString('action="'.route('staff.announcements.withdraw', ['id' => 31]).'"', $active);
        $this->assertStringContainsString('name="reason"', $active);
        $this->assertStringContainsString(e(__('announcements.not_opened')), $active);

        $withdrawn = view('announcements.manage', $this->owner() + ['recipients' => $recipients, 'canWithdraw' => false, 'announcement' => $this->managed([
            'status' => 'withdrawn', 'withdrawn_at' => '2026-11-26 10:00:00.000000', 'withdrawal_reason' => 'صدر <i>بالخطأ</i>', 'withdrawn_by_role' => 'owner',
            'withdrawn_by_name_ar' => 'المالك', 'withdrawn_by_name_en' => 'Owner'])])->render();
        $this->assertStringNotContainsString('name="reason"', $withdrawn);
        $this->assertStringContainsString('data-announcement-withdrawal', $withdrawn);
        $this->assertStringContainsString(e('صدر <i>بالخطأ</i>'), $withdrawn);
        $this->assertStringContainsString('data-announcement-status="withdrawn"', $withdrawn);
        $this->assertStringContainsString(e(__('announcements.withdrawn_note')), $withdrawn);
    }

    public function test_inbox_shows_an_active_announcement_link_and_a_withdrawal_notice_without_one(): void
    {
        $row = fn (int $id, string $key, ?array $details, ?array $open): object => (object) ['id' => $id, 'type' => 'announcement', 'title_key' => $key,
            'summary' => __($key.'_summary'), 'created_at' => '2026-11-26 08:00:00.000000', 'read_at' => null, 'state' => 'unread', 'followed_at' => null,
            'followable' => false, 'open_key' => 'announcements.open', 'details' => $details, 'open' => $open];
        $html = view('notifications.index', $this->staff('employee') + ['filters' => [], 'notificationScope' => 'staff', 'items' => new LengthAwarePaginator([
            $row(5, 'announcements.notice_published', ['title' => 'تعميم <b>نشط</b>'], ['staff.announcements.show', ['id' => 31]]),
            $row(6, 'announcements.notice_withdrawn', null, null),
        ], 2, 25, 1, ['path' => '/staff/notifications'])])->render();
        $this->assertStringContainsString(route('staff.announcements.show', ['id' => 31, 'lang' => 'ar']), $html);
        $this->assertStringContainsString(e('تعميم <b>نشط</b>'), $html);
        $this->assertStringContainsString(e(__('announcements.notice_withdrawn_summary')), $html);
        $this->assertSame(1, substr_count($html, e(__('announcements.open'))));
        $this->assertStringContainsString('<option value="announcement"', $html);
    }
}
