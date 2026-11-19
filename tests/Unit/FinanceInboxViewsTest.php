<?php

namespace Tests\Unit;

use App\Finance\FinanceInbox;
use App\Finance\FinanceMessage;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * FIN-WORKSPACE synthetic direct-Blade rendering of the Finance inbox and the filter contract. Markup, escaping and the
 * absence of any request mutation, resend or file link only; authorization is proven over MariaDB in FinanceInboxHttpTest.
 */
class FinanceInboxViewsTest extends TestCase
{
    public static function locales(): array
    {
        return ['ar' => ['ar'], 'en' => ['en']];
    }

    private function shell(string $locale, string $code = 'FINANCE', string $role = 'employee'): array
    {
        app()->setLocale($locale);

        return [
            'user' => (object) ['display_name_ar' => 'مالية', 'display_name_en' => 'Finance clerk', 'account_code' => 'S-000321'],
            'department' => (object) ['code' => $code, 'status' => 'active', 'name_ar' => 'المالية', 'name_en' => 'Finance'],
            'role' => $role, 'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'catalogLanguageUrl' => '/x', 'errors' => new ViewErrorBag,
        ];
    }

    private function row(int $id, array $overrides = []): object
    {
        return (object) array_replace(['id' => $id, 'visa_request_id' => null, 'air_ticket_id' => 7, 'record_version' => 1, 'event_type' => 'request',
            'status' => 'queued', 'created_at' => '2026-11-19 08:00:00.000000', 'next_attempt_at' => null, 'delivered_at' => null, 'public_id' => 'TKT-2026-000007',
            'read_at' => null, 'customer_name' => 'عميل <b>مهم</b>', 'currency_code' => 'USD', 'sale_amount' => '250.000', 'cost_amount' => '260.500',
            'pnr' => 'AB12CD', 'booking_reference' => 'BR-77'], $overrides);
    }

    private function ticketPayload(): array
    {
        return ['module' => 'air_ticket', 'public_id' => 'TKT-2026-000007', 'event_type' => 'request', 'record_version' => 1, 'department_id' => 4,
            'creator_user_id' => 9, 'created_at' => '2026-10-26 07:00:00.000000', 'files' => [['id' => 3, 'name' => 'ticket.pdf', 'sha256' => str_repeat('a', 64)]],
            'record' => ['operation_type' => 'issued', 'passenger_name' => 'مسافر <b>أول</b>', 'pnr' => 'AB12CD', 'booking_reference' => 'BR-77', 'customer_type' => 'cash_customer',
                'customer_name' => 'عميل', 'supplier_name_snapshot' => 'مورد', 'payment_status' => 'cash_payment', 'cash_location' => 'erbil',
                'flight_at_local' => '2026-11-01 13:00', 'currency_code' => 'USD', 'adult_count' => 1, 'child_count' => 0, 'infant_count' => 0, 'fare_mode' => 'total_only',
                'sale_amount' => '250.000', 'cost_amount' => '260.500', 'refund_from_supplier' => '0.000', 'refund_to_customer' => '0.000', 'result_amount' => '-10.500', 'notes' => null],
            'display' => ['creator' => ['ar' => 'موظف الحجز', 'en' => 'Booking Clerk'], 'department' => ['ar' => 'الحجوزات', 'en' => 'Reservations']], 'locale' => 'ar'];
    }

    public function test_filters_accept_unicode_search_and_known_values_and_flag_anything_else(): void
    {
        $filters = FinanceInbox::filters(['q' => '  عميل AB12  ', 'state' => 'attention', 'unread' => '1', 'page' => '3']);
        $this->assertSame(['q' => 'عميل AB12', 'state' => 'attention', 'unread' => true, 'page' => 3, 'invalid' => false], $filters);
        $this->assertSame(['q' => 'عميل AB12', 'state' => 'attention', 'unread' => '1'], FinanceInbox::context($filters));
        foreach ([['q' => str_repeat('x', 101)], ['q' => "a\u{0007}b"], ['q' => ['x']], ['state' => 'queued'], ['unread' => 'yes']] as $bad) {
            $this->assertTrue(FinanceInbox::filters($bad)['invalid'], json_encode($bad));
        }
        $this->assertSame('waiting_files', FinanceInbox::state($this->row(1)));
        $this->assertSame('queued', FinanceInbox::state($this->row(1, ['next_attempt_at' => '2026-11-19 08:02:00'])));
        $this->assertSame('queued', FinanceInbox::state($this->row(1, ['air_ticket_id' => null, 'visa_request_id' => 3])));
    }

    #[DataProvider('locales')]
    public function test_list_shows_module_reference_amounts_state_and_unread_without_any_mutation(string $locale): void
    {
        $rows = [$this->row(11), $this->row(12, ['air_ticket_id' => null, 'visa_request_id' => 3, 'public_id' => 'VIS-000101', 'status' => 'unknown',
            'event_type' => 'administrative_correction', 'read_at' => '2026-11-19 09:00:00', 'pnr' => null, 'booking_reference' => null])];
        $html = view('finance.inbox.index', $this->shell($locale) + [
            'list' => new LengthAwarePaginator($rows, 2, 25, 1, ['path' => '/staff/finance/inbox']), 'filters' => FinanceInbox::filters([]), 'context' => [],
            'module' => null, 'listRoute' => 'staff.finance-inbox.index', 'financeUnread' => ['visa' => 0, 'tickets' => 4],
        ])->render();
        foreach (['TKT-2026-000007', 'VIS-000101', 'AB12CD', 'BR-77', '250.000 USD', '260.500 USD', e(__('finance_delivery.statuses.waiting_files')),
            e(__('finance_delivery.statuses.unknown')), e(__('finance_inbox.events.visa.administrative_correction')), e(__('finance_inbox.unread'))] as $expected) {
            $this->assertStringContainsString($expected, $html);
        }
        $this->assertStringNotContainsString('<b>مهم</b>', $html);
        $this->assertSame(1, substr_count($html, 'badge bg-label-primary">'.e(__('finance_inbox.unread'))), 'Only the unread entry is marked new.');
        $this->assertStringContainsString('/staff/finance/inbox/11', $html);
        $this->assertStringContainsString('action="'.route('staff.finance-inbox.read-all').'"', $html);
        // The sidebar names the inbox and its two module views; the unread ticket count is shown.
        foreach (['staff.finance-inbox.index', 'staff.finance-inbox.visa', 'staff.finance-inbox.tickets'] as $route) {
            $this->assertStringContainsString('href="'.e(route($route, ['lang' => $locale])).'"', $html);
        }
        $this->assertMatchesRegularExpression('/'.preg_quote(e(__('finance_inbox.menu_tickets')), '/').'<\/div><span class="badge bg-label-primary ms-auto">4</', $html);
        $this->assertSame([], array_values(array_filter(['/retry', '/files/', '/correct', '/finance/delivery', '/finance/recipients', 'idempotency_key'], fn (string $absent): bool => str_contains($html, $absent))));
        $this->assertSame([route('staff.finance-inbox.read-all')], $this->postActions($html), 'Besides sign-out, the read mark is the only form that writes.');
    }

    #[DataProvider('locales')]
    public function test_detail_shows_the_mail_sections_in_the_reader_language_and_no_resend_or_download(string $locale): void
    {
        $sections = app(FinanceMessage::class)->render(['locale' => $locale] + $this->ticketPayload(), 1)['sections'];
        $html = view('finance.inbox.show', $this->shell($locale) + [
            'entry' => $this->row(11, ['status' => 'failed_attention', 'next_attempt_at' => null, 'air_ticket_id' => 7]), 'sections' => $sections,
            'recipients' => ['total' => 2, 'delivered' => 1], 'previous' => null, 'supersededBy' => null, 'module' => 'tickets', 'financeUnread' => ['visa' => 0, 'tickets' => 0],
        ])->render();
        $this->assertStringContainsString(e($sections['title']), $html);
        foreach ([trans('finance_mail.ticket.fields.pnr', [], $locale), trans('finance_mail.ticket.fields.booking_reference', [], $locale), 'BR-77', '250.000 USD',
            e(__('finance_delivery.statuses.failed_attention')), e(__('finance_inbox.no_resend')), e(__('finance_inbox.recipients', ['delivered' => 1, 'total' => 2]))] as $expected) {
            $this->assertStringContainsString($expected, $html);
        }
        $this->assertStringNotContainsString('<b>أول</b>', $html);
        $this->assertSame([], $this->postActions($html), 'Nothing but sign-out writes from the detail.');
        $this->assertSame([], array_values(array_filter(['/retry', '/files/', '@example', 'href="ticket.pdf', '/download', ' download='], fn (string $absent): bool => str_contains($html, $absent))));
    }

    /** POST form targets other than the shell's own sign-out. */
    private function postActions(string $html): array
    {
        preg_match_all('/<form\b[^>]*method="post"[^>]*action="([^"]+)"|<form\b[^>]*action="([^"]+)"[^>]*method="post"/', $html, $matches, PREG_SET_ORDER);

        return array_values(array_filter(array_map(fn (array $match): string => html_entity_decode($match[1] !== '' ? $match[1] : $match[2]), $matches),
            fn (string $action): bool => ! str_ends_with(parse_url($action, PHP_URL_PATH) ?? '', '/logout')));
    }

    public function test_other_departments_and_hr_see_no_finance_links(): void
    {
        foreach ([['VISA', 'employee'], ['RESERVATIONS', 'department_head'], ['HR', 'hr']] as [$code, $role]) {
            $html = view('finance.inbox.forbidden', $this->shell('ar', $code, $role))->render();
            $this->assertStringNotContainsString('/staff/finance/inbox', $html, $code);
            $this->assertStringContainsString(e(__('finance_inbox.forbidden')), $html);
        }
    }
}
