<?php

namespace Tests\Feature;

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
            'state' => ['mode' => 'visa', 'ids' => ['country' => 3, 'type' => 5, 'service' => null, 'supplier' => null], 'picker' => null, 'q' => null, 'stage' => null, 'lang' => $locale],
            'chosen' => ['country' => $this->row(3), 'type' => $this->row(5, ['country_id' => 3]), 'service' => null, 'supplier' => null],
            'key' => 'k'.str_repeat('a', 31), 'hidden' => ['request_mode' => 'visa', 'country_id' => '3', 'visa_type_id' => '5'], 'old' => [],
            'outcome' => null, 'keyProblem' => false, 'failed' => false, 'route' => false, 'changeUrl' => '/staff/visa/requests/create?mode=visa',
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
        $this->assertStringNotContainsString('name="service_id"', $html);
        $this->assertStringContainsString('id="request-error-summary"', $html);
        $this->assertStringContainsString('id="request-form-alert"', $html);
        $this->assertStringContainsString('data-error-list', $html);
        $this->assertStringContainsString('js/visa-request-form.js?v=', $html);
        $this->assertStringContainsString('css/visa-request.css?v=', $html);
        $this->assertStringContainsString(e(__('visa_request_ui.change_warning')), $html);
        $this->assertStringContainsString(e(__('visa_request_ui.attachments_help')), $html);
        // Without a route requirement or submitted route values, no route control is shown.
        $this->assertStringNotContainsString('name="transport_from"', $html);
        $this->assertStringNotContainsString('href="/storage', $html);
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
    public function test_selection_step_is_get_only_paginated_and_names_an_inactive_choice(string $locale): void
    {
        $options = new LengthAwarePaginator([$this->row(7, ['name_ar' => self::XSS])], 60, 25, 2, ['path' => '/staff/visa/requests/create']);
        $html = view('visa.requests.create', $this->shell($locale) + [
            'state' => ['mode' => 'visa', 'ids' => ['country' => 3, 'type' => null, 'service' => null, 'supplier' => 9], 'picker' => 'type', 'q' => 'x', 'stage' => null, 'lang' => $locale],
            'chosen' => ['country' => $this->row(3), 'type' => null, 'service' => null, 'supplier' => $this->row(9, ['status' => 'inactive'])],
            'notices' => [], 'ready' => false, 'options' => $options, 'searchError' => null,
            'link' => fn (array $changes = []): string => '/staff/visa/requests/create?'.http_build_query($changes),
        ])->render();
        $this->assertStringNotContainsString(self::XSS, $html);
        $this->assertDoesNotMatchRegularExpression('/<form method="post"[^>]*visa\/requests/', $html, 'Selection never POSTs.');
        $this->assertMatchesRegularExpression('/<form method="get" action="[^"]*\/staff\/visa\/requests\/create"/', $html);
        $this->assertStringContainsString(e(__('visa_request_ui.inactive_choice')), $html);
        $this->assertStringContainsString(e(__('visa_request_ui.page_of', ['current' => 2, 'last' => 3, 'total' => 60])), $html);
        $this->assertStringContainsString(e(__('visa_request_ui.missing_choice')), $html);
        foreach (['customer_name', 'passport', 'phone', 'attachments'] as $personal) {
            $this->assertStringNotContainsString('name="'.$personal, $html);
        }
    }

    #[DataProvider('locales')]
    public function test_detail_shows_only_recorded_transitions_and_metadata_without_file_links(string $locale): void
    {
        $item = (object) [
            'public_id' => 'VIS-000001', 'request_mode' => 'service', 'country_name_ar_snapshot' => 'الأردن', 'country_name_en_snapshot' => null,
            'visa_type_name_ar_snapshot' => null, 'visa_type_name_en_snapshot' => null, 'service_name_ar_snapshot' => 'نقل', 'service_name_en_snapshot' => 'Transport',
            'supplier_name_ar_snapshot' => null, 'supplier_name_en_snapshot' => null, 'custom_supplier_name' => self::XSS, 'requires_transport_route_snapshot' => 1,
            'transport_from' => 'عمان', 'transport_to' => 'دمشق', 'payment_status' => 'cash_customer', 'customer_type' => 'regular_customer',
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
    }

    #[DataProvider('locales')]
    public function test_own_list_has_d094_sizes_and_honest_empty_state(string $locale): void
    {
        $html = view('visa.requests.index', $this->shell($locale) + [
            'items' => new LengthAwarePaginator([], 0, 25, 1, ['path' => '/staff/visa/requests']), 'perPage' => 25,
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
    }

    public static function locales(): array
    {
        return [['ar'], ['en']];
    }
}
