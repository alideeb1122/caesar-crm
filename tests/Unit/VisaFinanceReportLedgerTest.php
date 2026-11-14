<?php

namespace Tests\Unit;

use App\Http\Controllers\OwnerController;
use App\Visa\VisaFinanceReport;
use App\Visa\VisaFinanceReportLedger;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\ViewErrorBag;
use RuntimeException;
use Tests\TestCase;

/**
 * S15-VISA-FIN report arithmetic, filters and markup without a database: first rows, period deltas, currency reversal,
 * unknown refunds and per-currency totals. Database reads, scope and real notices are VisaFinanceReportTest on MariaDB.
 */
class VisaFinanceReportLedgerTest extends TestCase
{
    /** A row shaped like VisaFinanceReport::notices(); $previous holds the linked notice's frozen values. */
    private static function notice(int $id, array $record, ?array $previous = null, string $event = 'approved_change', string $at = '2026-11-10 09:00:00.000000'): object
    {
        $record += ['currency' => 'USD', 'payment_status' => 'cash_customer', 'sale' => '100.000', 'cost' => '60.000', 'status' => 'issued',
            'refund_to' => null, 'refund_from' => null];
        $row = ['id' => $id, 'event_type' => $event, 'created_at' => $at, 'public_id' => 'VIS-000001', 'previous_id' => $previous === null ? null : $id - 1,
            'previous_at' => $previous === null ? null : '2026-11-05 08:00:00.000000', 'first_id' => $previous === null ? null : 1, 'first_at' => $previous === null ? null : '2026-11-01 08:00:00.000000',
            'department_ar' => 'قسم', 'department_en' => 'Dept', 'request_mode' => 'visa', 'country_ar' => 'الأردن', 'country_en' => 'Jordan',
            'visa_type_ar' => 'سياحية', 'visa_type_en' => 'Tourist', 'service_ar' => null, 'service_en' => null, 'supplier_ar' => 'مورد', 'supplier_en' => 'Supplier', 'custom_supplier' => null] + $record;
        $previous = ($previous ?? []) + ['currency' => 'USD', 'payment_status' => 'cash_customer', 'sale' => '100.000', 'cost' => '60.000', 'status' => 'issued', 'refund_to' => null, 'refund_from' => null];
        foreach ($previous as $key => $value) {
            $row['p_'.$key] = $row['previous_id'] === null ? null : $value;
        }

        return (object) $row;
    }

    private static function money(array $line): array
    {
        return array_intersect_key($line, array_flip(['currency', 'payment', 'sale', 'cost', 'result', 'refund_to', 'refund_from', 'refund_result']));
    }

    public function test_first_row_carries_full_amounts_and_later_rows_only_the_difference(): void
    {
        $lines = VisaFinanceReportLedger::lines([
            self::notice(1, ['status' => 'submitted'], null, 'request'),
            self::notice(2, ['sale' => '120.500'], [], 'administrative_correction'),
        ]);
        $this->assertCount(2, $lines);
        $this->assertSame(['first', 'entry', null], [$lines[0]['kind'], $lines[0]['part'], $lines[0]['original']]);
        $this->assertSame(['currency' => 'USD', 'payment' => 'cash_customer', 'sale' => '100.000', 'cost' => '60.000', 'result' => '40.000',
            'refund_to' => null, 'refund_from' => null, 'refund_result' => null], self::money($lines[0]));
        $this->assertSame(['correction', 'delta', ['id' => 1, 'at' => '2026-11-01 08:00:00.000000']], [$lines[1]['kind'], $lines[1]['part'], $lines[1]['original']]);
        $this->assertSame(['20.500', '0.000', '20.500'], [$lines[1]['sale'], $lines[1]['cost'], $lines[1]['result']]);
        // A first approved change (no initial approval notice) is still the request's first row.
        $this->assertSame('first', VisaFinanceReportLedger::lines([self::notice(5, [])])[0]['kind']);
    }

    public function test_currency_change_reverses_the_old_currency_and_records_the_new_one_without_mixing(): void
    {
        $lines = VisaFinanceReportLedger::lines([self::notice(2, ['currency' => 'AED', 'sale' => '370.000', 'cost' => '220.000'], [])]);
        $this->assertSame(['reversal', 'moved'], array_column($lines, 'part'));
        $this->assertSame(['currency' => 'USD', 'payment' => 'cash_customer', 'sale' => '-100.000', 'cost' => '-60.000', 'result' => '-40.000',
            'refund_to' => null, 'refund_from' => null, 'refund_result' => null], self::money($lines[0]));
        $this->assertSame(['AED', '370.000', '150.000'], [$lines[1]['currency'], $lines[1]['sale'], $lines[1]['result']]);
        $totals = VisaFinanceReportLedger::totals(VisaFinanceReportLedger::sort($lines));
        $this->assertSame(['USD', 'AED'], array_keys($totals));
        $this->assertSame(['-100.000', '370.000'], [$totals['USD']['sale'], $totals['AED']['sale']]);

        // A payment kind change is split the same way, inside one currency, so a payment filter keeps exact totals.
        $moved = VisaFinanceReportLedger::lines([self::notice(2, ['payment_status' => 'on_account'], [])]);
        $this->assertSame([['cash_customer', '-100.000'], ['on_account', '100.000']], array_map(fn (array $line): array => [$line['payment'], $line['sale']], $moved));
    }

    public function test_refunds_are_recorded_separately_and_a_missing_refund_on_a_rejection_is_unknown_never_zero(): void
    {
        $recorded = VisaFinanceReportLedger::lines([self::notice(2, ['status' => 'rejected', 'refund_to' => '20.000', 'refund_from' => '25.125'], [])])[0];
        // The rejection keeps the original sale and cost (no sale difference) and records the refund pair beside them.
        $this->assertSame(['0.000', '0.000', '20.000', '25.125', '5.125'],
            [$recorded['sale'], $recorded['cost'], $recorded['refund_to'], $recorded['refund_from'], $recorded['refund_result']]);
        $later = VisaFinanceReportLedger::lines([self::notice(3, ['status' => 'rejected', 'refund_to' => '30.000', 'refund_from' => '25.125'],
            ['status' => 'rejected', 'refund_to' => '20.000', 'refund_from' => '25.125'])])[0];
        $this->assertSame(['10.000', '0.000', '-10.000'], [$later['refund_to'], $later['refund_from'], $later['refund_result']]);

        $legacy = VisaFinanceReportLedger::lines([self::notice(1, ['status' => 'rejected'], null, 'request')])[0];
        $this->assertSame([VisaFinanceReportLedger::UNKNOWN, VisaFinanceReportLedger::UNKNOWN, VisaFinanceReportLedger::UNKNOWN], [$legacy['refund_to'], $legacy['refund_from'], $legacy['refund_result']]);
        $this->assertSame('40.000', $legacy['result'], 'The original sale and cost stay as approved.');
        $fromUnknown = VisaFinanceReportLedger::lines([self::notice(2, ['status' => 'rejected', 'refund_to' => '5.000', 'refund_from' => '7.000'], ['status' => 'rejected'])])[0];
        $this->assertSame(VisaFinanceReportLedger::UNKNOWN, $fromUnknown['refund_to']);

        $totals = VisaFinanceReportLedger::totals([$legacy, $recorded]);
        $this->assertSame(['20.000', 1, '5.125', 1], [$totals['USD']['refund_to'], $totals['USD']['unknown']['refund_to'], $totals['USD']['refund_result'], $totals['USD']['unknown']['refund_result']]);
        $none = VisaFinanceReportLedger::totals(VisaFinanceReportLedger::lines([self::notice(1, [], null, 'request')]));
        $this->assertNull($none['USD']['refund_to']);
    }

    public function test_sort_groups_currency_sections_in_form_order_and_bad_amounts_are_refused(): void
    {
        $lines = VisaFinanceReportLedger::sort(VisaFinanceReportLedger::lines([
            self::notice(1, ['currency' => 'IQD'], null, 'request', '2026-11-01 00:00:00.000000'),
            self::notice(4, ['currency' => 'USD'], null, 'request', '2026-11-03 00:00:00.000000'),
            self::notice(3, ['currency' => 'USD'], null, 'request', '2026-11-02 00:00:00.000000'),
        ]));
        $this->assertSame([3, 4, 1], array_column($lines, 'notice_id'));
        $this->expectException(RuntimeException::class);
        VisaFinanceReportLedger::lines([self::notice(1, ['sale' => '1.5'], null, 'request')]);
    }

    public function test_filters_default_to_the_damascus_month_and_reject_unusable_values(): void
    {
        // 2026-11-30 22:30 UTC is already 1 December in Damascus (UTC+3).
        $now = new DateTimeImmutable('2026-11-30 22:30:00', new DateTimeZone('UTC'));
        $filters = VisaFinanceReport::filters([], 'head', $now);
        $this->assertSame(['2026-12', false], [$filters['month'], $filters['invalid']]);
        $this->assertSame(['from' => '2026-12-01', 'to' => '2026-12-31', 'utc_from' => '2026-11-30 21:00:00', 'utc_until' => '2026-12-31 21:00:00'], VisaFinanceReport::period($filters));
        $this->assertSame('2026-12-01 00:30', VisaFinanceReport::local('2026-11-30 21:30:00.000000'));

        $range = VisaFinanceReport::filters(['from' => '2026-10-01', 'to' => '2026-11-15', 'currency' => 'AED', 'kind' => 'correction'], 'owner', $now);
        $this->assertSame(['2026-10-01', '2026-11-15', 'AED', 'correction', false], [$range['from'], $range['to'], $range['currency'], $range['kind'], $range['invalid']]);
        $this->assertSame(['from' => '2026-10-01', 'to' => '2026-11-15', 'currency' => 'AED', 'kind' => 'correction', 'per_page' => 25], VisaFinanceReport::context($range));

        foreach ([['month' => '2026-13'], ['from' => '2026-10-01'], ['from' => '2026-11-02', 'to' => '2026-11-01'], ['from' => '2025-01-01', 'to' => '2026-01-02'],
            ['currency' => 'EUR'], ['payment' => 'agent'], ['kind' => 'void'], ['per_page' => '7'], ['q' => ['x']], ['department' => '3']] as $query) {
            $this->assertTrue(VisaFinanceReport::filters($query, 'head', $now)['invalid'], json_encode($query));
        }
        $this->assertSame('3', VisaFinanceReport::filters(['department' => '3'], 'owner', $now)['department'], 'Only the Owner filters by department.');
    }

    public function test_staff_page_renders_currency_sections_unknown_refunds_and_original_link_without_export(): void
    {
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $lines = VisaFinanceReportLedger::sort(VisaFinanceReportLedger::lines([
                self::notice(1, ['status' => 'rejected'], null, 'request'),
                self::notice(2, ['currency' => 'AED', 'status' => 'rejected'], ['status' => 'rejected'], 'administrative_correction'),
            ]));
            $filters = VisaFinanceReport::filters([], 'head');
            $html = view('visa.finance-report.staff', [
                'user' => (object) ['display_name_ar' => 'رئيس', 'display_name_en' => 'Head', 'account_code' => 'S-000001'],
                'department' => (object) ['code' => 'VISA', 'status' => 'active', 'name_ar' => 'قسم الفيزا', 'name_en' => 'Visa'],
                'role' => 'department_head', 'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'errors' => new ViewErrorBag,
                'catalogLanguageUrl' => '/x', 'lines' => new LengthAwarePaginator($lines, count($lines), 25, 1), 'totals' => VisaFinanceReportLedger::totals($lines),
                'period' => VisaFinanceReport::period($filters), 'filters' => $filters, 'context' => [], 'listRoute' => 'staff.visa-finance-report.index',
                'deliveryRoute' => 'staff.finance-delivery.show', 'departments' => collect(),
            ])->render();
            $this->assertSame(1, substr_count($html, 'data-currency-section="USD"'));
            $this->assertSame(1, substr_count($html, 'data-currency-section="AED"'));
            $this->assertSame(2, substr_count($html, 'data-currency-total='));
            $this->assertStringContainsString(e(__('visa_finance_report.unknown')), $html);
            $this->assertStringContainsString(e(__('visa_finance_report.unknown_count', ['count' => 2])), $html);
            $this->assertStringContainsString(route('staff.finance-delivery.show', ['id' => 1, 'lang' => $locale]), $html);
            $this->assertMatchesRegularExpression('~<details class="mt-4" data-visa-finance-advanced\s*>~', $html, 'Advanced filters start collapsed.');
            $this->assertStringContainsString('name="month" type="month"', $html);
            $this->assertStringContainsString(route('staff.visa-finance-report.index', ['lang' => $locale]), $html, 'The head menu links the report.');
            $this->assertDoesNotMatchRegularExpression('~xlsx|visa-finance-report/export|<form[^>]*method="post"[^>]*visa-finance~i', $html);
        }
    }

    public function test_owner_page_shows_the_department_filter_and_column_and_its_menu_link(): void
    {
        app()->setLocale('en');
        $owner = (object) ['id' => 1, 'display_name_ar' => 'مالك', 'display_name_en' => 'Owner', 'account_code' => 'OWN-1'];
        $filters = VisaFinanceReport::filters([], 'owner');
        $lines = VisaFinanceReportLedger::lines([self::notice(1, [], null, 'request')]);
        $html = view('visa.finance-report.owner', OwnerController::presentation('en', $owner, 'visa-finance-report') + [
            'errors' => new ViewErrorBag, 'pageTitle' => __('visa_finance_report.title'), 'languageUrl' => '/x',
            'lines' => new LengthAwarePaginator($lines, 1, 25, 1), 'totals' => VisaFinanceReportLedger::totals($lines), 'period' => VisaFinanceReport::period($filters),
            'filters' => $filters, 'context' => [], 'listRoute' => 'owner.visa-finance-report.index', 'deliveryRoute' => 'owner.finance-delivery.show',
            'departments' => collect([(object) ['id' => 1, 'name_ar' => 'أ', 'name_en' => 'A'], (object) ['id' => 2, 'name_ar' => 'ب', 'name_en' => 'B']]),
        ])->render();
        $this->assertStringContainsString('name="department"', $html);
        $this->assertStringContainsString('>Dept</td>', $html);
        $this->assertMatchesRegularExpression('~<a class="menu-link" href="'.preg_quote(e(route('owner.visa-finance-report.index', ['lang' => 'en'])), '~').'"[^>]*aria-current="page"~', $html);
    }
}
