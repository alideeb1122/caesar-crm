<?php

namespace Tests\Feature;

use App\Visa\VisaRequestSearch;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Synthetic direct-Blade rendering of the employee request screens. This proves markup, escaping and view contracts only;
 * it is neither a real browser check nor authorization evidence (see VisaRequestHttpTest on MariaDB).
 */
class VisaRequestPresentationTest extends TestCase
{
    private const XSS = '<script>alert("x")</script>';

    private function shell(string $locale): array
    {
        app()->setLocale($locale);

        return [
            'user' => (object) ['display_name_ar' => 'موظف', 'display_name_en' => 'Employee', 'account_code' => 'S-000123'],
            'department' => (object) ['code' => 'VISA', 'status' => 'active', 'name_ar' => 'قسم الفيزا', 'name_en' => 'Visa department'],
            'role' => 'employee', 'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'errors' => new ViewErrorBag,
            'catalogLanguageUrl' => '/x',
        ];
    }

    private function row(int $id, array $overrides = []): object
    {
        return (object) ($overrides + ['id' => $id, 'name_ar' => 'الأردن '.$id, 'name_en' => 'Jordan '.$id, 'status' => 'active']);
    }

    private function form(string $locale, array $data = []): string
    {
        $errors = $data['errors'] ?? [];
        unset($data['errors']);

        return view('visa.requests.form', array_replace($this->shell($locale), [
            'state' => ['mode' => 'visa', 'ids' => ['country' => 3, 'type' => 5, 'service' => null, 'supplier' => null], 'picker' => null, 'q' => null, 'lang' => $locale],
            'chosen' => ['country' => $this->row(3), 'type' => $this->row(5, ['country_id' => 3]), 'service' => null, 'supplier' => null],
            'key' => 'k'.str_repeat('a', 31), 'hidden' => ['request_mode' => 'visa', 'country_id' => '3', 'visa_type_id' => '5'], 'old' => [],
            'outcome' => null, 'keyProblem' => false, 'failed' => false, 'route' => false, 'notices' => [], 'options' => null, 'searchError' => null,
            'link' => fn (array $changes = []): string => '/staff/visa/requests/create?'.http_build_query($changes),
            'newUrl' => '/staff/visa/requests/create', 'errors' => (new ViewErrorBag)->put('default', new MessageBag($errors)),
        ], $data))->render();
    }

    #[DataProvider('locales')]
    public function test_final_form_is_native_multipart_with_own_progress_and_no_shared_busy_handler(string $locale): void
    {
        $html = $this->form($locale);
        $this->assertStringContainsString('enctype="multipart/form-data"', $html);
        $this->assertStringContainsString('data-visa-request-form', $html);
        // The shell's own forms may use the shared busy script; the request form itself must not.
        $this->assertMatchesRegularExpression('/<form method="post" enctype="multipart\/form-data"[^>]*data-visa-request-form[^>]*>/', $html);
        $this->assertDoesNotMatchRegularExpression('/<form[^>]*data-visa-request-form[^>]*data-busy-form/', $html);
        $this->assertStringContainsString('name="attachments[]" type="file" multiple required', $html);
        $this->assertStringContainsString('name="idempotency_key" value="k'.str_repeat('a', 31).'"', $html);
        foreach (['request_mode' => 'visa', 'country_id' => '3', 'visa_type_id' => '5'] as $field => $value) {
            $this->assertStringContainsString('name="'.$field.'" value="'.$value.'"', $html);
        }
        // Inapplicable or empty choices are disabled, so they are never posted.
        $this->assertMatchesRegularExpression('/name="service_id" value="" id="request-service_id"\s+disabled/', $html);
        $this->assertMatchesRegularExpression('/name="supplier_id" value="" id="request-supplier_id"\s+disabled/', $html);
        $this->assertStringContainsString('id="request-error-summary"', $html);
        $this->assertStringContainsString('id="request-form-alert"', $html);
        $this->assertStringContainsString('data-error-list', $html);
        $this->assertStringContainsString('js/visa-request-form.js?v=', $html);
        $this->assertStringContainsString('js/visa-request-choices.js?v=', $html);
        $this->assertStringContainsString('js/visa-request-travelers.js?v=', $html);
        $this->assertStringContainsString('id="request-traveler-count" data-traveler-count', $html);
        $this->assertStringContainsString('data-passport-native', $html);
        $this->assertStringNotContainsString('name="traveler_count"', $html, 'Only the existing passport_lines field is posted.');
        $this->assertStringContainsString('css/visa-request.css?v=', $html);
        $this->assertStringContainsString(e(__('visa_request_ui.fallback_warning')), $html);
        $this->assertStringContainsString(e(__('visa_request_ui.attachments_help')), $html);
        // Without a route requirement or submitted route values, the route controls are hidden and disabled.
        $this->assertMatchesRegularExpression('/name="transport_from" value="" maxlength="120"\s+disabled/', $html);
        $this->assertStringNotContainsString('href="/storage', $html);
        // The four grouped sections in order: request first, then customer/travelers, amounts, attachments/notes.
        $positions = array_map(fn (string $section): int|false => strpos($html, e(__('visa_request_ui.sections.'.$section))), ['request', 'customer', 'payment', 'files_notes']);
        $this->assertNotContains(false, $positions);
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions);
        // The in-place controls name nothing that would be posted; the fallback lives outside the POST form.
        $this->assertMatchesRegularExpression('/<input class="form-control" type="text" id="choice-country" value="الأردن 3 — Jordan 3"/u', $html);
        $this->assertDoesNotMatchRegularExpression('/id="choice-[a-z]+"[^>]*\sname=/', $html);
        $this->assertLessThan(strpos($html, 'data-visa-request-form'), strpos($html, 'data-choices-fallback'));
        $this->assertStringContainsString('data-profit>—</output>', $html);
        $this->assertDoesNotMatchRegularExpression('/name="profit/', $html);
    }

    #[DataProvider('locales')]
    public function test_service_route_and_inactive_supplier_choice_render_on_the_one_page_form(string $locale): void
    {
        $html = $this->form($locale, [
            'state' => ['mode' => 'service', 'ids' => ['country' => 3, 'type' => null, 'service' => 6, 'supplier' => 9], 'picker' => null, 'q' => null, 'lang' => $locale],
            'chosen' => ['country' => $this->row(3), 'type' => null, 'service' => $this->row(6, ['country_id' => 3, 'requires_transport_route' => 1]),
                'supplier' => $this->row(9, ['status' => 'inactive', 'name_ar' => self::XSS])],
            'hidden' => ['request_mode' => 'service', 'country_id' => '3', 'service_id' => '6', 'supplier_id' => '9'], 'route' => true,
        ]);
        $this->assertStringNotContainsString(self::XSS, $html);
        $this->assertStringContainsString('data-combo="service" data-field="service_id" data-min="0"  data-route="1"', $html);
        $this->assertStringContainsString('data-combo="supplier" data-field="supplier_id" data-min="2"', $html);
        $this->assertStringContainsString('data-combo-inactive', $html);
        $this->assertMatchesRegularExpression('/data-combo-cell="type"\s+hidden/', $html);
        $this->assertMatchesRegularExpression('/name="custom_supplier_name" value="" maxlength="120"\s+disabled/', $html);
        $this->assertMatchesRegularExpression('/name="transport_to" value="" maxlength="120"\s+required/', $html);
    }

    #[DataProvider('locales')]
    public function test_failed_native_redraw_keeps_escaped_input_inline_errors_linked_summary_and_reselect_notice(string $locale): void
    {
        $html = $this->form($locale, [
            'failed' => true, 'keyProblem' => true,
            'old' => ['customer_name' => self::XSS, 'passport_lines' => "N1\n".self::XSS, 'transport_from' => 'دمشق', 'phone' => '+963'],
            'hidden' => ['request_mode' => 'nonsense', 'country_id' => '3', 'visa_type_id' => '5'],
            'errors' => ['customer_name' => ['bad '.self::XSS], 'request_mode' => ['invalid mode'], 'transport_from' => ['not allowed'], 'form' => ['unknown field']],
        ]);
        $this->assertStringNotContainsString(self::XSS, $html);
        $this->assertStringContainsString(e(self::XSS), $html);
        $this->assertStringContainsString('name="request_mode" value="nonsense"', $html, 'The submitted mode is echoed, never silently replaced.');
        $this->assertSame(1, substr_count($html, 'data-error-summary'), 'Only the local linked summary; the shell skips its generic one.');
        $this->assertStringContainsString('href="#request-customer_name"', $html);
        $this->assertStringContainsString('href="#request-choices"', $html);
        $this->assertStringContainsString('aria-invalid="true" aria-describedby="request-customer_name-error"', $html);
        $this->assertMatchesRegularExpression('/id="request-error-summary"[^>]*data-error-summary\s*>/', $html, 'Summary visible after errors.');
        $this->assertStringContainsString(e(__('visa_request_ui.reselect_files')), $html);
        $this->assertStringContainsString('href="/staff/visa/requests/create">'.e(__('visa_request_ui.new_request')), $html);
        // The submitted route value stays editable even though the live service no longer needs a route, and it is not required.
        $this->assertMatchesRegularExpression('/name="transport_from" value="دمشق" maxlength="120"\s+dir="auto"/u', $html);
        $this->assertStringContainsString('value="+963"', $html);
    }

    #[DataProvider('locales')]
    public function test_uncertain_outcome_and_route_requirement(string $locale): void
    {
        $html = $this->form($locale, ['outcome' => 'uncertain', 'failed' => true, 'route' => true]);
        $this->assertStringContainsString(e(__('visa_request_ui.uncertain')), $html);
        $this->assertStringContainsString(e(__('visa_request_ui.uncertain_files')), $html);
        $this->assertMatchesRegularExpression('/name="transport_to" value="" maxlength="120"\s+required/', $html);
    }

    #[DataProvider('locales')]
    public function test_no_javascript_fallback_picker_is_get_only_outside_the_post_form_paginated_and_names_an_inactive_choice(string $locale): void
    {
        $options = new LengthAwarePaginator([$this->row(7, ['name_ar' => self::XSS])], 60, 25, 2, ['path' => '/staff/visa/requests/create']);
        $html = $this->form($locale, [
            'state' => ['mode' => 'visa', 'ids' => ['country' => 3, 'type' => null, 'service' => null, 'supplier' => 9], 'picker' => 'type', 'q' => 'x', 'lang' => $locale],
            'chosen' => ['country' => $this->row(3), 'type' => null, 'service' => null, 'supplier' => $this->row(9, ['status' => 'inactive'])],
            'hidden' => ['request_mode' => 'visa', 'country_id' => '3', 'supplier_id' => '9'], 'options' => $options,
        ]);
        $this->assertStringNotContainsString(self::XSS, $html);
        // The GET picker form closes before the POST form opens, so forms never nest and nothing personal travels by GET.
        $this->assertSame(1, preg_match('/<form method="get" action="[^"]*\/staff\/visa\/requests\/create"/', $html, $match, PREG_OFFSET_CAPTURE));
        $get = $match[0][1];
        $this->assertLessThan(strpos($html, 'data-visa-request-form'), strpos($html, '</form>', $get));
        $fallback = substr($html, $get, strpos($html, '</form>', $get) - $get);
        foreach (['customer_name', 'passport', 'phone', 'attachments', 'idempotency_key'] as $personal) {
            $this->assertStringNotContainsString('name="'.$personal, $fallback);
        }
        $this->assertStringContainsString(e(__('visa_request_ui.inactive_choice')), $html);
        $this->assertStringContainsString(e(__('visa_request_ui.page_of', ['current' => 2, 'last' => 3, 'total' => 60])), $html);
        $this->assertSame(1, substr_count($html, 'class="visa-request-option"'));
        // Usable page links are buttons; an unavailable one is visibly disabled, and the position is plain text.
        $this->assertStringContainsString('rel="prev"', $html);
        $this->assertStringContainsString('rel="next"', $html);
        $this->assertStringNotContainsString('page-item active', $html);
    }

    #[DataProvider('locales')]
    public function test_detail_shows_only_recorded_transitions_and_metadata_without_file_links(string $locale): void
    {
        $item = (object) [
            'public_id' => 'VIS-000001', 'request_mode' => 'service', 'country_name_ar_snapshot' => 'الأردن', 'country_name_en_snapshot' => null,
            'visa_type_name_ar_snapshot' => null, 'visa_type_name_en_snapshot' => null, 'service_name_ar_snapshot' => 'نقل', 'service_name_en_snapshot' => 'Transport',
            'supplier_name_ar_snapshot' => null, 'supplier_name_en_snapshot' => null, 'custom_supplier_name' => self::XSS, 'requires_transport_route_snapshot' => 1,
            'transport_from' => 'عمان', 'transport_to' => 'دمشق', 'payment_status' => 'cash_customer', 'cash_location' => 'erbil', 'cash_method' => 'transfer', 'cash_channel' => 'fib', 'customer_type' => 'regular_customer',
            'customer_name' => self::XSS, 'phone' => null, 'submission_date' => '2026-10-18', 'currency_code' => 'USD', 'sale_amount' => '10.000',
            'cost_amount' => '0.000', 'initial_notes' => "a\nb", 'status' => 'submitted', 'preparation_status' => 'preparing', 'created_at' => '2026-10-18 08:00:00',
            'travelers' => ['N1234567'],
            'attachments' => [(object) ['original_name' => self::XSS.'.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 2048, 'scan_status' => 'pending_scan']],
            'transitions' => [(object) ['from_status' => null, 'to_status' => 'submitted', 'event_type' => 'created', 'actor_role_snapshot' => 'employee',
                'reason' => null, 'occurred_at' => '2026-10-18 08:00:00.000000', 'actor_name_ar' => 'موظف', 'actor_name_en' => 'Employee']],
        ];
        $html = view('visa.requests.show', $this->shell($locale) + ['item' => $item])->render();
        $this->assertStringNotContainsString(self::XSS, $html);
        $this->assertSame(1, substr_count($html, 'class="timeline-item'));
        $this->assertStringContainsString(e(__('visa_request_ui.events.created')), $html);
        foreach (['under_review', 'issued'] as $future) {
            $this->assertStringNotContainsString(e(__('visa_request_ui.statuses.'.$future)), $html);
        }
        $this->assertStringContainsString(e(__('visa_request_ui.scan_statuses.pending_scan')), $html);
        $this->assertStringContainsString('2 KB', $html);
        $this->assertDoesNotMatchRegularExpression('/<a [^>]*href="[^"]*(storage|download|attachments)/i', $html);
        $this->assertStringContainsString('عمان', $html);
        $this->assertStringContainsString(e(__('visa_request_ui.cash_locations.erbil')), $html);
    }

    #[DataProvider('locales')]
    public function test_form_offers_only_new_payment_and_customer_values_with_a_native_cash_location(string $locale): void
    {
        $html = $this->form($locale);
        foreach (['cash_customer', 'on_account', 'regular_customer', 'agency', 'syria', 'erbil', 'uae'] as $option) {
            $this->assertStringContainsString('<option value="'.$option.'"', $html);
        }
        foreach (['installment', 'agent_representative'] as $legacy) {
            $this->assertStringNotContainsString('value="'.$legacy.'"', $html);
        }
        // Without JavaScript the location is a visible, enabled and optional control with cash-only help; the server enforces it.
        $this->assertMatchesRegularExpression('/<div class="col-sm-6" data-cash-location>/', $html);
        $this->assertMatchesRegularExpression('/<select class="form-select " id="request-cash_location" name="cash_location" aria-invalid="false" aria-describedby="request-cash_location-help request-cash_location-error">/', $html);
        $this->assertStringContainsString(e(__('visa_request_ui.cash_location_help')), $html);
        $this->assertStringContainsString('>'.e(__('visa_request_ui.customer_name_any')).'</label>', $html);
        $this->assertStringContainsString('data-label-agency="'.e(__('visa_request_ui.customer_name_labels.agency')).'"', $html);
        $this->assertStringContainsString('data-label-regular-customer="'.e(__('visa_request_ui.customer_name_labels.regular_customer')).'"', $html);
        $this->assertStringContainsString('js/visa-request-payment.js?v=', $html);
        $this->assertStringContainsString('name="customer_name"', $html);
        $this->assertStringNotContainsString('name="agency_name"', $html);
    }

    #[DataProvider('locales')]
    public function test_failed_form_keeps_cash_location_and_links_its_error(string $locale): void
    {
        $html = $this->form($locale, [
            'old' => ['payment_status' => 'on_account', 'cash_location' => 'uae', 'customer_type' => 'agency', 'customer_name' => 'وكالة'],
            'errors' => ['cash_location' => [__('visa_request.not_allowed')]], 'failed' => true,
        ]);
        $this->assertStringContainsString('<option value="uae" selected', $html);
        $this->assertStringContainsString('<option value="on_account" selected', $html);
        $this->assertStringContainsString('<option value="agency" selected', $html);
        $this->assertStringContainsString('value="وكالة"', $html);
        $this->assertStringContainsString('aria-invalid="true" aria-describedby="request-cash_location-help request-cash_location-error"', $html);
        $this->assertStringContainsString('href="#request-cash_location">'.e(__('visa_request_ui.fields.cash_location')), $html);
        $this->assertStringContainsString('id="request-cash_location-error"', $html);
    }

    #[DataProvider('locales')]
    public function test_s14b_failed_form_keeps_native_labelled_cash_detail_and_links_its_error(string $locale): void
    {
        $html = $this->form($locale, [
            'old' => ['payment_status' => 'cash_customer', 'cash_location' => 'erbil', 'cash_method' => 'transfer', 'cash_channel' => 'sham_cash'],
            'errors' => ['cash_channel' => [__('visa_request.invalid')]], 'failed' => true,
        ]);
        // Native selects with visible labels and help; without JavaScript every option is present and the server judges the branch.
        foreach (['cash_method', 'cash_channel'] as $field) {
            $this->assertStringContainsString('<label class="form-label" for="request-'.$field.'">'.e(__('visa_request_ui.fields.'.$field)).'</label>', $html);
            $this->assertStringContainsString('id="request-'.$field.'" name="'.$field.'"', $html);
            $this->assertStringContainsString('id="request-'.$field.'-help"', $html);
        }
        // S19: one group per location with that location's own labels; the posted method is reselected in Erbil, and the refused
        // Sham Cash (not an Erbil channel) stays visible and selected in its own Syria group rather than being dropped.
        $option = fn (string $value, string $label, bool $selected = false): string => '<option value="'.$value.'" '.($selected ? 'selected' : '').'>'.preg_quote(e(__($label)), '~').'</option>';
        $group = fn (string $place, array $options): string => '~<optgroup label="'.preg_quote(e(__('visa_request_ui.cash_locations.'.$place)), '~').'" data-location="'.$place.'">\s*'.implode('', $options).'\s*</optgroup>~u';
        $this->assertMatchesRegularExpression($group('syria', [$option('cash', 'visa_request_ui.cash_methods.syria.cash'), $option('transfer', 'visa_request_ui.cash_methods.syria.transfer')]), $html);
        $this->assertMatchesRegularExpression($group('erbil', [$option('cash', 'visa_request_ui.cash_methods.erbil.cash'), $option('transfer', 'visa_request_ui.cash_methods.erbil.transfer', true)]), $html);
        $this->assertMatchesRegularExpression($group('uae', [$option('cash', 'visa_request_ui.cash_methods.uae.cash'), $option('bank', 'visa_request_ui.cash_methods.uae.bank')]), $html);
        $this->assertMatchesRegularExpression($group('syria', [$option('sham_cash', 'visa_request_ui.cash_channels.sham_cash', true), $option('hawala', 'visa_request_ui.cash_channels.hawala')]), $html);
        $this->assertMatchesRegularExpression($group('erbil', [$option('fib', 'visa_request_ui.cash_channels.fib'), $option('super_qi', 'visa_request_ui.cash_channels.super_qi'), $option('hawala', 'visa_request_ui.cash_channels.hawala')]), $html);
        $this->assertStringNotContainsString('data-location="uae"><option value="sham_cash"', $html);
        $this->assertSame(1, substr_count($html, ' selected>'.e(__('visa_request_ui.cash_methods.erbil.transfer'))), 'Only one method is selected.');
        $this->assertStringNotContainsString(e(__('visa_request_ui.cash_method_options.cash')), $html, 'No mixed "cash / UAE cash" label.');
        $this->assertStringContainsString('aria-invalid="true" aria-describedby="request-cash_channel-help request-cash_channel-error"', $html);
        $this->assertStringContainsString('href="#request-cash_channel">'.e(__('visa_request_ui.fields.cash_channel')), $html);
        $this->assertStringContainsString('id="request-cash_channel-error"', $html);
    }

    public static function paymentDetails(): array
    {
        return [
            'new cash with location' => ['ar', 'cash_customer', 'syria', 'regular_customer', ['سوريا', 'نقدي (كاش)', '<dt>اسم العميل</dt>', '<dt>طريقة الاستلام</dt><dd>نقدي</dd>'], ['قيمة سابقة', 'قناة التحويل'], 'cash'],
            'new erbil transfer by fib' => ['en', 'cash_customer', 'erbil', 'regular_customer', ['<dd>Erbil</dd>', '<dt>Cash received by</dt><dd>Transfer/hawala</dd>', '<dt>Transfer channel</dt><dd>FIB</dd>'], ['Not recorded'], 'transfer', 'fib'],
            'new uae bank' => ['ar', 'cash_customer', 'uae', 'agency', ['<dt>طريقة الاستلام</dt><dd>بنك الإمارات</dd>'], ['قناة التحويل', 'غير مسجل'], 'bank'],
            'historical cash with location and no method' => ['en', 'cash_customer', 'syria', 'regular_customer', ['<dt>Cash received by</dt><dd>Not recorded</dd>'], ['Transfer channel'], null],
            'historical cash without location' => ['en', 'cash_customer', null, 'regular_customer', ['Not recorded (request predates cash location)'], ['earlier value']],
            'new on account agency' => ['en', 'on_account', null, 'agency', ['On account', '<dt>Agency name</dt>', '>Agency<'], ['Cash location', 'earlier value', 'Cash received by', 'Transfer channel']],
            'legacy installment agent' => ['ar', 'installment', null, 'agent_representative', ['تقسيط (قيمة سابقة)', 'وكيل / مندوب (قيمة سابقة)'], ['مكان الدفع النقدي']],
            'legacy installment agent english' => ['en', 'installment', null, 'agent_representative', ['Installment (earlier value)', 'Agent / representative (earlier value)'], ['Cash location']],
        ];
    }

    #[DataProvider('paymentDetails')]
    public function test_detail_labels_new_and_historical_payment_values_honestly(string $locale, string $payment, ?string $location, string $type, array $present, array $absent, ?string $method = null, ?string $channel = null): void
    {
        $item = (object) [
            'public_id' => 'VIS-000002', 'request_mode' => 'other', 'country_name_ar_snapshot' => null, 'country_name_en_snapshot' => null,
            'visa_type_name_ar_snapshot' => null, 'visa_type_name_en_snapshot' => null, 'service_name_ar_snapshot' => null, 'service_name_en_snapshot' => null,
            'supplier_name_ar_snapshot' => null, 'supplier_name_en_snapshot' => null, 'custom_supplier_name' => null, 'requires_transport_route_snapshot' => 0,
            'transport_from' => null, 'transport_to' => null, 'payment_status' => $payment, 'cash_location' => $location, 'cash_method' => $method, 'cash_channel' => $channel, 'customer_type' => $type,
            'customer_name' => 'اسم', 'phone' => null, 'submission_date' => '2026-10-18', 'currency_code' => 'USD', 'sale_amount' => '10.000',
            'cost_amount' => '0.000', 'initial_notes' => 'n', 'status' => 'submitted', 'preparation_status' => 'preparing', 'created_at' => '2026-10-18 08:00:00',
            'travelers' => ['N1'], 'attachments' => [], 'transitions' => [],
        ];
        $html = view('visa.requests.show', $this->shell($locale) + ['item' => $item])->render();
        foreach ($present as $text) {
            $this->assertStringContainsString($text, $html);
        }
        foreach ($absent as $text) {
            $this->assertStringNotContainsString($text, $html);
        }
    }

    #[DataProvider('locales')]
    public function test_own_list_has_d094_sizes_and_honest_empty_state(string $locale): void
    {
        $html = view('visa.requests.index', $this->shell($locale) + [
            'items' => new LengthAwarePaginator([], 0, 25, 1, ['path' => '/staff/visa/requests']), 'perPage' => 25,
            'filters' => app(VisaRequestSearch::class)->filters([], 'employee')['filters'], 'invalid' => [], 'options' => ['countries' => [], 'suppliers' => [], 'employees' => []],
        ])->render();
        $this->assertStringContainsString(e(__('visa_request_ui.empty')), $html);
        foreach ([10, 25, 50, 100] as $size) {
            $this->assertStringContainsString('<option value="'.$size.'"', $html);
        }
        $this->assertStringContainsString('<option value="25" selected', $html);
        $this->assertStringContainsString('/staff/visa/requests/create?lang='.$locale, $html);
    }

    #[DataProvider('locales')]
    public function test_denied_and_unavailable_pages_and_employee_only_navigation(string $locale): void
    {
        $html = view('visa.requests.forbidden', $this->shell($locale))->render();
        $this->assertStringContainsString(e(__('visa_request.forbidden')), $html);
        $unavailable = view('visa.requests.unavailable', ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr'])->render();
        $this->assertStringContainsString(e(__('visa_request_ui.unavailable')), $unavailable);
        $home = fn (string $role): string => view('staff.home', array_replace($this->shell($locale), ['role' => $role]))->render();
        $this->assertStringContainsString('/staff/visa/requests?lang='.$locale, $home('employee'));
        $this->assertStringNotContainsString('/staff/visa/requests', $home('department_head'));
    }

    public function test_routes_require_session_csrf_and_a_valid_request_number(): void
    {
        config()->set('onboarding.http_enabled', true);
        config()->set('app.debug', false);
        config()->set('session.driver', 'array');
        $this->app->instance('env', 'local');
        foreach (['/staff/visa/requests/VIS-1', '/staff/visa/requests/abc', '/staff/visa/requests/VIS-000001/edit'] as $path) {
            $this->get($path)->assertNotFound();
        }
        foreach (['/staff/visa/requests', '/staff/visa/requests/create?lang=en', '/staff/visa/requests/VIS-000001'] as $path) {
            $this->get($path)->assertRedirect(route('login', ['lang' => str_contains($path, 'lang=en') ? 'en' : 'ar']));
        }
        $this->post('/staff/visa/requests', ['customer_name' => 'عميل'])->assertStatus(419);
        $this->getJson('/staff/visa/requests')->assertStatus(401);
        $this->getJson('/staff/visa/requests/options?kind=supplier&q=a')->assertStatus(401)->assertJsonMissingPath('items');
    }

    public static function locales(): array
    {
        return [['ar'], ['en']];
    }
}
