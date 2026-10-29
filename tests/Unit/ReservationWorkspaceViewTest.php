<?php

namespace Tests\Unit;

use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Synthetic direct-Blade rendering of the S-08-A reservations home: one New ticket action, no stale "not connected" alert,
 * honest unavailable and zero states. Not authorization or database evidence (see ReservationWorkspaceTest on MariaDB).
 */
class ReservationWorkspaceViewTest extends TestCase
{
    public static function cases(): array
    {
        return ['ar employee' => ['ar', 'employee'], 'en employee' => ['en', 'employee'], 'ar head' => ['ar', 'department_head'], 'en head' => ['en', 'department_head']];
    }

    private function home(string $locale, string $role, mixed $summary, string $code = 'RESERVATIONS', mixed $reminders = 0): string
    {
        app()->setLocale($locale);

        return view('staff.home', [
            'user' => (object) ['display_name_ar' => 'مستخدم', 'display_name_en' => 'User', 'account_code' => 'S-000123'],
            'department' => (object) ['code' => $code, 'status' => 'active', 'name_ar' => 'قسم الحجوزات', 'name_en' => 'Reservations department'],
            'role' => $role, 'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'reservationSummary' => $summary,
            'reminderSummary' => $reminders, 'visaSummary' => null, 'errors' => new ViewErrorBag, 'catalogLanguageUrl' => '/x',
        ])->render();
    }

    private function counts(string $html): array
    {
        preg_match_all('~data-reservation-count="([a-z.]+)">([0-9]+)<~', $html, $matches);

        return array_combine($matches[1], array_map('intval', $matches[2]));
    }

    #[DataProvider('cases')]
    public function test_summary_shows_real_counts_one_new_ticket_action_and_no_stale_alert(string $locale, string $role): void
    {
        $summary = ['tickets' => ['ordinary' => 3, 'refunds' => 1, 'upcoming' => 2], 'ground' => ['orders' => 4, 'upcoming' => 0], 'finance' => ['waiting' => 1, 'sent' => 5, 'failed' => 2]];
        $html = $this->home($locale, $role, $summary);

        $this->assertSame(['tickets.ordinary' => 3, 'tickets.refunds' => 1, 'tickets.upcoming' => 2, 'ground.orders' => 4, 'ground.upcoming' => 0,
            'finance.waiting' => 1, 'finance.sent' => 5, 'finance.failed' => 2], $this->counts($html));
        $this->assertStringContainsString(e(__($role === 'employee' ? 'reservation_workspace.counts_title' : 'reservation_workspace.head_counts_title')), $html);
        $this->assertStringNotContainsString(e(__('staff.ready_help')), $html);
        $this->assertStringNotContainsString(e(__('staff.ready_title')), $html);
        $this->assertStringNotContainsString(e(__('reservation_workspace.tickets_empty')), $html);

        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8">'.$html);
        $xpath = new \DOMXPath($dom);
        // One action in the page body: New ticket. The lists, ground, suppliers and finance stay in the sidebar.
        $create = route('staff.reservation-tickets.create', ['lang' => $locale]);
        $this->assertSame(1, $xpath->query('//a[@href="'.$create.'"]')->length);
        $this->assertSame(0, $xpath->query('//a[@href="'.route('staff.reservation-ground.create', ['lang' => $locale]).'"]')->length);
        $this->assertSame(0, $xpath->query('//a[contains(@class,"btn")][@href="'.route('staff.sessions', ['lang' => $locale]).'"]')->length);
        $this->assertSame(0, $xpath->query('//a[contains(@class,"btn")][@href="'.route('staff.reservation-suppliers.index', ['lang' => $locale]).'"]')->length);
        foreach (['staff.reservation-tickets.index', 'staff.reservation-ground.index', 'staff.sessions'] as $sidebar) {
            $this->assertSame(1, $xpath->query('//aside[@id="layout-menu"]//a[@href="'.route($sidebar, ['lang' => $locale]).'"]')->length, $sidebar);
        }
        $this->assertSame($role === 'department_head' ? 1 : 0, $xpath->query('//section[@data-reservation-summary]//a[@href="'.route('staff.finance-delivery.index', ['lang' => $locale]).'"]')->length);
        // Counts are labelled lists, never links pretending to filter; the ground reminders card still renders.
        $this->assertSame(0, $xpath->query('//section[@data-reservation-summary]//a[.//*[@data-reservation-count]]')->length);
        $this->assertSame(3, $xpath->query('//section[@data-reservation-summary]//ul[@aria-labelledby]')->length);
        $this->assertSame(1, $xpath->query('//section[@data-reminder-summary]')->length);
    }

    #[DataProvider('cases')]
    public function test_zero_states_are_shown_and_unavailable_is_never_a_zero(string $locale, string $role): void
    {
        $zero = $this->home($locale, $role, ['tickets' => ['ordinary' => 0, 'refunds' => 0, 'upcoming' => 0], 'ground' => ['orders' => 0, 'upcoming' => 0], 'finance' => ['waiting' => 0, 'sent' => 0, 'failed' => 0]]);
        foreach (['tickets_empty', 'ground_empty', 'finance_empty'] as $empty) {
            $this->assertStringContainsString(e(__('reservation_workspace.'.$empty)), $zero);
        }

        $unavailable = $this->home($locale, $role, 'unavailable');
        $this->assertStringContainsString(e(__('reservation_workspace.unavailable')), $unavailable);
        $this->assertStringNotContainsString('data-reservation-count', $unavailable);
        $this->assertStringNotContainsString(e(__('reservation_workspace.tickets_empty')), $unavailable);
        $this->assertSame(1, substr_count($unavailable, 'href="'.route('staff.reservation-tickets.create', ['lang' => $locale]).'"'));
    }

    public function test_other_departments_keep_their_alert_and_actions_without_a_reservations_summary(): void
    {
        $html = $this->home('en', 'department_head', null, 'HR', null);

        $this->assertStringContainsString(e(__('staff.ready_help')), $html);
        $this->assertStringContainsString('href="'.route('staff.sessions', ['lang' => 'en']).'"', $html);
        $this->assertStringNotContainsString('data-reservation-summary', $html);
        $this->assertStringNotContainsString(route('staff.reservation-tickets.create', ['lang' => 'en']), $html);
    }
}
