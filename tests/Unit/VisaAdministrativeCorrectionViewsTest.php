<?php

namespace Tests\Unit;

use App\Visa\VisaAdministrativeCorrection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Synthetic direct-Blade rendering of the administrative correction screen: markup, escaping and view contracts only. It is
 * neither a browser check nor authorization evidence (see VisaAdministrativeCorrectionTest on MariaDB).
 */
class VisaAdministrativeCorrectionViewsTest extends TestCase
{
    private const XSS = '<script>alert("x")</script>';

    public static function locales(): array
    {
        return ['ar' => ['ar'], 'en' => ['en']];
    }

    private function item(array $overrides = []): object
    {
        return (object) ($overrides + [
            'public_id' => 'VIS-000001', 'status' => 'submitted', 'preparation_status' => 'ready', 'current_version' => 2, 'customer_name' => 'عميل',
            'creator_name_ar' => 'موظف', 'creator_name_en' => 'Employee', 'department_name_ar' => 'الفيزا', 'department_name_en' => 'Visa',
            'base' => [
                'request_mode' => 'visa', 'country_id' => 3, 'visa_type_id' => 4, 'service_id' => null, 'supplier_id' => 5, 'custom_supplier_name' => null,
                'transport_from' => null, 'transport_to' => null, 'payment_status' => 'cash_customer', 'cash_location' => 'syria', 'customer_type' => 'regular_customer',
                'customer_name' => 'عميل '.self::XSS, 'phone' => null, 'passports' => ['N1234567'], 'submission_date' => '2026-10-20', 'currency_code' => 'USD',
                'sale_amount' => '10.000', 'cost_amount' => '5.000', 'initial_notes' => null, 'status' => 'submitted',
            ],
            'base_names' => ['country_id' => ['الأردن', 'Jordan', false], 'visa_type_id' => ['سياحية', 'Tourist', false], 'service_id' => null, 'supplier_id' => ['مورد', 'Supplier', false]],
            'locked' => true, 'review_open' => false, 'ready' => true,
            'files' => [(object) ['id' => 9, 'original_name' => 'a.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 10, 'scan_status' => 'available',
                'removed_at' => null, 'context' => 'approved', 'usable' => true, 'downloadable' => false]],
            'finance' => 'delivered', 'notice' => (object) ['id' => 41, 'status' => 'delivered'], 'open' => true,
            'options' => [
                'country' => [(object) ['id' => 3, 'name_ar' => 'الأردن', 'name_en' => 'Jordan', 'status' => 'active']],
                'type' => [(object) ['id' => 4, 'country_id' => 3, 'name_ar' => 'سياحية', 'name_en' => 'Tourist', 'status' => 'active']],
                'service' => [],
                'supplier' => [(object) ['id' => 5, 'name_ar' => 'مورد', 'name_en' => 'Supplier', 'status' => 'inactive'],
                    (object) ['id' => 6, 'name_ar' => 'بديل', 'name_en' => 'Other', 'status' => 'active']],
            ],
        ]);
    }

    private function page(string $locale, object $item, array $page = [], array $errors = []): string
    {
        app()->setLocale($locale);

        return view('visa.admin.correction', [
            'user' => (object) ['display_name_ar' => 'رئيس', 'display_name_en' => 'Head', 'account_code' => 'S-000123'],
            'department' => (object) ['code' => 'VISA', 'status' => 'active', 'name_ar' => 'قسم الفيزا', 'name_en' => 'Visa department'],
            'role' => 'department_head', 'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'catalogLanguageUrl' => '/x', 'asOwner' => false,
            'item' => $item, 'key' => 'key-0123456789abcdef', 'expected_version' => '2', 'expected_notification_id' => '41',
            'change' => [], 'values' => [], 'reason' => null, 'currency_only_confirmed' => false, 'outcome' => null,
            'action' => '/save', 'reload' => '/reload', 'back' => '/back',
            'errors' => (new ViewErrorBag)->put('default', new MessageBag($errors)),
            ...$page,
        ])->render();
    }

    #[DataProvider('locales')]
    public function test_open_form_states_eligibility_files_limit_and_posts_only_protocol_fields(string $locale): void
    {
        $html = $this->page($locale, $this->item());

        $this->assertStringContainsString(e(__('visa_admin.title', ['id' => 'VIS-000001'])), $html);
        $this->assertStringContainsString(e(__('visa_admin.files_limit')), $html);
        $this->assertStringContainsString(e(__('visa_admin.allowed_delivered')), $html);
        $this->assertStringContainsString('name="expected_notification_id" value="41"', $html);
        $this->assertStringContainsString('name="reason"', $html);
        $this->assertStringContainsString('name="_token"', $html);
        foreach (VisaAdministrativeCorrection::FIELDS as $field) {
            $this->assertStringContainsString('name="change[]" value="'.$field.'"', $html);
        }
        // No file control and no profit input: this correction never changes files and profit is derived.
        $this->assertStringNotContainsString('type="file"', $html);
        $this->assertStringNotContainsString('values[attachments]', $html);
        $this->assertStringNotContainsString('values[profit_amount]', $html);
        // The recorded inactive supplier stays selectable as itself and is labelled; every value is escaped.
        $this->assertStringContainsString(e(__('visa_admin.inactive_kept')), $html);
        $this->assertStringNotContainsString(self::XSS, $html);
        // The Owner has no staff file route: the file is listed without a download link here.
        $this->assertStringNotContainsString('/files/9', $html);
    }

    public function test_failed_errors_redraw_the_posted_input_and_link_the_summary(): void
    {
        $html = $this->page('en', $this->item(), ['change' => ['customer_name'], 'values' => ['customer_name' => 'Typed '.self::XSS], 'reason' => 'My reason'],
            ['reason' => ['Enter the reason.'], 'expected_notification_id' => ['Changed.']]);

        $this->assertMatchesRegularExpression('/id="change-customer_name"\s+checked/', $html);
        $this->assertDoesNotMatchRegularExpression('/id="change-status"\s+checked/', $html);
        $this->assertStringContainsString(e('Typed '.self::XSS), $html);
        $this->assertStringContainsString('My reason</textarea>', $html);
        $this->assertStringContainsString('href="#request-reason"', $html);
        $this->assertStringContainsString('href="/reload"', $html);
    }

    /** S-11-V: the finance-delivery detail links a settled Visa notice to its correction page, for the head or the Owner only. */
    public function test_delivery_detail_links_settled_visa_notices_to_the_scoped_correction_page_only(): void
    {
        $render = function (string $listRoute, ?string $role, array $row): string {
            $notification = (object) ($row + ['id' => 7, 'visa_request_id' => 1, 'air_ticket_id' => null, 'ground_transport_order_id' => null, 'record_version' => 2,
                'event_type' => 'request', 'status' => 'delivered', 'created_at' => '2026-09-30 09:00:00', 'next_attempt_at' => null, 'delivered_at' => '2026-09-30 09:01:00',
                'previous_notification_id' => null, 'superseded_by_id' => null, 'public_id' => 'VIS-000101', 'department_name_ar' => 'قسم', 'department_name_en' => 'Dept']);
            $empty = fn (string $page): LengthAwarePaginator => new LengthAwarePaginator([], 0, 25, 1, ['path' => '/x', 'pageName' => $page]);

            return view('finance.delivery._detail', ['locale' => 'en', 'direction' => 'ltr', 'context' => [], 'withDepartment' => false, 'listRoute' => $listRoute,
                'notification' => $notification, 'previous' => null, 'supersededBy' => null, 'recipients' => $empty('recipient_page'), 'attempts' => $empty('attempt_page'),
                ...($role === null ? [] : ['role' => $role])])->render();
        };
        app()->setLocale('en');
        $head = $render('staff.finance-delivery.index', 'department_head', []);
        $this->assertStringContainsString(route('staff.visa-admin-corrections.edit', ['publicId' => 'VIS-000101', 'lang' => 'en']), $head);
        $owner = $render('owner.finance-delivery', null, ['status' => 'failed_attention', 'delivered_at' => null]);
        $this->assertStringContainsString(route('owner.visa-admin-corrections.edit', ['publicId' => 'VIS-000101', 'lang' => 'en']), $owner);
        foreach ([
            ['staff.finance-delivery.index', 'employee', []],
            ['staff.finance-delivery.index', 'department_head', ['visa_request_id' => null, 'air_ticket_id' => 3, 'public_id' => 'TKT-2026-000001']],
            ['owner.finance-delivery', null, ['visa_request_id' => null, 'ground_transport_order_id' => 4, 'public_id' => 'GRD-2026-000001']],
            ['owner.finance-delivery', null, ['status' => 'queued', 'delivered_at' => null]],
            ['owner.finance-delivery', null, ['status' => 'superseded_by_correction', 'delivered_at' => null, 'superseded_by_id' => 9]],
        ] as [$listRoute, $role, $row]) {
            $this->assertStringNotContainsString('data-finance-correction-link', $render($listRoute, $role, $row), json_encode($row));
        }
    }

    public function test_blocked_states_explain_honestly_without_a_form(): void
    {
        $cases = [
            [['finance' => 'busy', 'notice' => (object) ['id' => 41, 'status' => 'queued'], 'open' => false], 'visa_admin.finance.busy'],
            [['finance' => 'unknown', 'notice' => (object) ['id' => 41, 'status' => 'unknown'], 'open' => false], 'visa_admin.finance.unknown'],
            [['review_open' => true, 'open' => false], 'visa_admin.blocked.review_active'],
            [['locked' => false, 'open' => false], 'visa_admin.blocked.not_locked'],
            [['ready' => false, 'open' => false], 'visa_admin.blocked.not_ready'],
        ];
        foreach ($cases as [$overrides, $message]) {
            $html = $this->page('ar', $this->item($overrides));
            $this->assertStringContainsString(e(__($message)), $html);
            $this->assertStringNotContainsString('name="reason"', $html);
            $this->assertStringNotContainsString('name="change[]"', $html);
        }
    }
}
