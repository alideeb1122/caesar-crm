<?php

namespace Tests\Unit;

use App\Visa\VisaRequestInput;
use App\Visa\VisaRequestSearch;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Synthetic direct-Blade rendering of the review screens: markup, escaping and view contracts only. It is neither a
 * browser check nor authorization evidence (see VisaReviewHttpTest and VisaEntryResubmitHttpTest on MariaDB).
 */
class VisaReviewViewsTest extends TestCase
{
    private const XSS = '<script>alert("x")</script>';

    public static function locales(): array
    {
        return ['ar' => ['ar'], 'en' => ['en']];
    }

    private function shell(string $locale, string $role): array
    {
        app()->setLocale($locale);

        return [
            'user' => (object) ['display_name_ar' => 'رئيس', 'display_name_en' => 'Head', 'account_code' => 'S-000123'],
            'department' => (object) ['code' => 'VISA', 'status' => 'active', 'name_ar' => 'قسم الفيزا', 'name_en' => 'Visa department'],
            'role' => $role, 'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'catalogLanguageUrl' => '/x',
        ];
    }

    private function round(array $overrides = []): object
    {
        return (object) ($overrides + [
            'id' => 7, 'round_number' => 1, 'state' => 'awaiting_head', 'base_version' => 1, 'return_reason' => 'سبب '.self::XSS,
            'returned_at' => '2026-10-21 10:00:00.000000', 'resubmitted_at' => '2026-10-21 11:00:00.000000', 'claimed_at' => null,
            'claimed_by_me' => false, 'decided_at' => null, 'decision_reason' => null,
            'returned_name_ar' => 'رئيس', 'returned_name_en' => 'Head', 'claimed_name_ar' => null, 'claimed_name_en' => null,
            'decided_name_ar' => null, 'decided_name_en' => null,
            'fields' => [
                (object) ['key' => 'customer_name', 'note' => "ملاحظة\n".self::XSS, 'before' => 'قديم', 'proposed_given' => true, 'proposed' => 'جديد '.self::XSS],
                (object) ['key' => 'country_id', 'note' => null, 'before' => 3, 'proposed_given' => true, 'proposed' => 4,
                    'before_names' => ['الأردن', 'Jordan', false], 'proposed_names' => ['مصر', null, true]],
            ],
        ]);
    }

    private function item(array $overrides = []): object
    {
        return (object) ($overrides + [
            'public_id' => 'VIS-000001', 'request_mode' => 'visa', 'country_name_ar_snapshot' => 'الأردن', 'country_name_en_snapshot' => 'Jordan',
            'visa_type_name_ar_snapshot' => null, 'visa_type_name_en_snapshot' => null, 'service_name_ar_snapshot' => null, 'service_name_en_snapshot' => null,
            'supplier_name_ar_snapshot' => null, 'supplier_name_en_snapshot' => null, 'custom_supplier_name' => null, 'requires_transport_route_snapshot' => 0,
            'transport_from' => null, 'transport_to' => null, 'payment_status' => 'on_account', 'cash_location' => null, 'customer_type' => 'agency',
            'customer_name' => self::XSS, 'phone' => null, 'submission_date' => '2026-10-20', 'currency_code' => 'USD', 'sale_amount' => '10.000',
            'cost_amount' => '5.000', 'initial_notes' => 'notes', 'status' => 'submitted', 'preparation_status' => 'ready', 'current_version' => 1,
            'created_at' => '2026-10-20 00:00:00', 'creator_name_ar' => 'موظف', 'creator_name_en' => 'Employee', 'locked' => false, 'ready' => true,
            'travelers' => ['N1'], 'attachments' => [(object) ['original_name' => 'a.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 10, 'scan_status' => 'available']],
            'change_request_open' => false, 'rounds' => [], 'active_round' => null, 'request_notice' => null,
        ]);
    }

    private function headPage(string $locale, object $item, array $old = [], array $errors = [], ?string $outcome = null): string
    {
        return view('visa.reviews.show', $this->shell($locale, 'department_head') + [
            'item' => $item, 'keys' => ['return' => str_repeat('a', 32), 'claim' => str_repeat('b', 32), 'accept' => str_repeat('c', 32), 'reject' => str_repeat('d', 32), 'approve' => str_repeat('e', 32)],
            'old' => $old, 'outcome' => $outcome, 'errors' => (new ViewErrorBag)->put('default', new MessageBag($errors)),
        ])->render();
    }

    #[DataProvider('locales')]
    public function test_ready_request_without_round_explains_the_update_flow_and_offers_only_return_not_initial_approval_or_decisions(string $locale): void
    {
        $html = $this->headPage($locale, $this->item());
        $this->assertStringContainsString('/staff/visa/reviews/VIS-000001/return', $html);
        // S14 contract change: the retired initial approval has no form, so its key is never rendered; the flow is explained instead.
        $this->assertStringNotContainsString('/approve', $html);
        $this->assertStringNotContainsString('name="idempotency_key" value="'.str_repeat('e', 32).'"', $html);
        $this->assertStringContainsString(e(trans('visa_review_ui.flow_help', [], $locale)), $html);
        $this->assertMatchesRegularExpression('~/return\?lang='.$locale.'">\s*<input type="hidden" name="_token"~', $html, 'the return form keeps its CSRF field');
        $this->assertStringNotContainsString('/claim', $html);
        $this->assertStringNotContainsString('/accept', $html);
        $this->assertStringContainsString('name="expected_version" value="1"', $html);
        $this->assertStringContainsString('name="idempotency_key" value="'.str_repeat('a', 32).'"', $html);
        // V-BASIC2 contract change: the file set can now be returned as a whole (keep/replace); metadata-only rows get no link.
        $this->assertStringContainsString('value="attachments"', $html);
        $this->assertStringNotContainsString('keep_files', $html);
        $this->assertStringNotContainsString(self::XSS, $html);
        $this->assertDoesNotMatchRegularExpression('/<a [^>]*href="[^"]*(storage|download)/i', $html);
    }

    #[DataProvider('locales')]
    public function test_not_ready_change_request_and_other_claim_render_honest_states_without_forms(string $locale): void
    {
        foreach ([
            [['ready' => false], 'visa_review_ui.not_ready'],
            [['change_request_open' => true], 'visa_review_ui.change_request_open'],
            [['locked' => true], 'visa_review_ui.locked'],
        ] as [$state, $text]) {
            $html = $this->headPage($locale, $this->item($state));
            $this->assertStringContainsString(e(__($text)), $html);
            $this->assertStringNotContainsString('/staff/visa/reviews/VIS-000001/', $html);
        }
        $round = $this->round(['claimed_at' => '2026-10-21 12:00:00', 'claimed_name_ar' => 'آخر', 'claimed_name_en' => 'Other']);
        $html = $this->headPage($locale, $this->item(['active_round' => $round, 'rounds' => [$round]]));
        $this->assertStringNotContainsString('/accept', $html);
        $this->assertStringContainsString($locale === 'ar' ? 'آخر' : 'Other', $html);
    }

    /** S14-U1: a locked request offers the head an obvious full-page link to the existing correction page; other states do not. */
    #[DataProvider('locales')]
    public function test_locked_request_links_the_head_to_the_correction_page_only_when_locked(string $locale): void
    {
        $url = route('staff.visa-admin-corrections.edit', ['publicId' => 'VIS-000001', 'lang' => $locale]);
        // Submitted locked, and issued locked with no historical D-255 notice (an S14 approved change): both are navigable.
        foreach ([['locked' => true], ['locked' => true, 'status' => 'issued', 'request_notice' => null]] as $state) {
            $html = $this->headPage($locale, $this->item($state));
            $this->assertMatchesRegularExpression('~<a class="btn btn-outline-primary" href="'.preg_quote(e($url), '~').'"><i class="ti tabler-edit" aria-hidden="true"></i>'
                .preg_quote(e(__('visa_admin.open_link')), '~').'</a>~u', $html, json_encode($state));
            $this->assertStringContainsString(e(__('visa_admin.open_help')), $html);
            $this->assertStringNotContainsString('target="_blank"', $html);
            $this->assertStringNotContainsString('tabler-settings', $html);
            $this->assertStringNotContainsString('owner/visa/admin-corrections', $html);
            $this->assertStringNotContainsString('/staff/visa/reviews/VIS-000001/', $html, 'no review POST such as approve');
        }
        $this->assertSame($locale === 'ar' ? 'تصحيح بيانات الطلب' : 'Correct request details', __('visa_admin.open_link'));
        foreach ([['locked' => false], ['locked' => false, 'status' => 'issued'], ['locked' => true, 'change_request_open' => true]] as $state) {
            $this->assertStringNotContainsString('data-review-correction-link', $this->headPage($locale, $this->item($state)), json_encode($state));
        }
    }

    #[DataProvider('locales')]
    public function test_claimed_round_offers_explicit_accept_correction_and_reject_and_escaped_history(string $locale): void
    {
        $round = $this->round(['claimed_at' => '2026-10-21 12:00:00', 'claimed_by_me' => true]);
        $html = $this->headPage($locale, $this->item(['active_round' => $round, 'rounds' => [$round]]));
        $this->assertStringContainsString(e(__('visa_review_ui.accept')), $html);
        $this->assertStringContainsString(e(__('visa_review_ui.accept_help')), $html);
        $this->assertStringContainsString('/staff/visa/reviews/VIS-000001/reject', $html);
        $this->assertStringContainsString('name="expected_round" value="1"', $html);
        $this->assertStringNotContainsString(self::XSS, $html);
        $this->assertStringContainsString(e('جديد '.self::XSS), $html);
        $this->assertStringContainsString(e(__('visa_review_ui.current_catalog_name')), $html, 'A name not recorded in any version is marked as current.');
        $this->assertSame(1, substr_count($html, e(__('visa_review_ui.current_catalog_name'))));
        $this->assertStringContainsString('data-label="'.e(__('visa_review_ui.proposed')).'"', $html);
    }

    #[DataProvider('locales')]
    public function test_failed_post_keeps_its_own_key_expected_values_reason_and_selection(string $locale): void
    {
        $old = ['command' => 'return', 'key' => str_repeat('a', 32), 'expected_version' => '9', 'reason' => self::XSS, 'select' => ['phone'], 'notes' => ['phone' => 'n'.self::XSS]];
        $html = $this->headPage($locale, $this->item(), $old, ['expected_version' => ['stale']], 'uncertain');
        $this->assertStringContainsString('name="expected_version" value="9"', $html, 'Stale values are never silently refreshed.');
        $this->assertMatchesRegularExpression('/value="phone" id="return-select-phone"\s+checked/', $html);
        $this->assertStringContainsString(e(self::XSS).'</textarea>', $html);
        $this->assertStringContainsString(e(__('visa_review_ui.uncertain')), $html);
        $this->assertStringContainsString(e(__('visa_review_ui.reload')), $html);
    }

    #[DataProvider('locales')]
    public function test_queue_renders_stage_and_pagination(string $locale): void
    {
        $row = (object) ['public_id' => 'VIS-000002', 'request_mode' => 'other', 'country_name_ar_snapshot' => null, 'country_name_en_snapshot' => null,
            'visa_type_name_ar_snapshot' => null, 'visa_type_name_en_snapshot' => null, 'service_name_ar_snapshot' => null, 'service_name_en_snapshot' => null,
            'customer_name' => self::XSS, 'creator_name_ar' => 'موظف', 'creator_name_en' => 'Employee', 'change_request_id' => null,
            'round_number' => 2, 'round_state' => 'awaiting_head', 'claimed_at' => null, 'claimed_by_me' => null,
            // V-UX3b list fields (VisaRequestSearch rows).
            'stage' => 'awaiting_head', 'files_ready' => 1, 'status' => 'submitted', 'submission_date' => '2026-10-20', 'return_reason' => null,
            'returned_at' => '2026-10-21 10:00:00', 'resubmitted_at' => '2026-10-21 11:00:00'];
        $html = view('visa.reviews.index', $this->shell($locale, 'department_head') + ['errors' => new ViewErrorBag,
            'items' => new LengthAwarePaginator([$row], 30, 25, 1, ['path' => '/staff/visa/reviews']), 'perPage' => 25,
            'filters' => app(VisaRequestSearch::class)->filters([], 'head')['filters'], 'invalid' => [], 'options' => ['countries' => [], 'suppliers' => [], 'employees' => []]])->render();
        $this->assertStringContainsString(e(__('visa_review_ui.stages.awaiting_head', ['round' => 2])), $html);
        $this->assertStringContainsString('/staff/visa/reviews/VIS-000002', $html);
        $this->assertStringContainsString('rel="next"', $html);
        $this->assertStringNotContainsString(self::XSS, $html);
    }

    #[DataProvider('locales')]
    public function test_correction_form_names_only_selected_fields_keeps_nullable_clear_and_shows_context_read_only(string $locale): void
    {
        $round = $this->round(['state' => 'awaiting_employee', 'resubmitted_at' => null, 'fields' => [
            (object) ['key' => 'supplier_id', 'note' => self::XSS, 'before' => 8, 'proposed_given' => false, 'proposed' => null],
            (object) ['key' => 'passports', 'note' => null, 'before' => ['N1'], 'proposed_given' => false, 'proposed' => null],
        ]]);
        $base = array_fill_keys(VisaRequestInput::FIELDS, null);
        $base = array_replace($base, ['request_mode' => 'visa', 'country_id' => 3, 'visa_type_id' => 5, 'supplier_id' => 8, 'customer_name' => self::XSS,
            'payment_status' => 'on_account', 'customer_type' => 'agency', 'passports' => ['N1', 'P2']]);
        $item = (object) ['public_id' => 'VIS-000001', 'status' => 'submitted', 'current_version' => 1, 'rounds' => [$round], 'round' => $round, 'base' => $base,
            'unsupported' => false, 'base_names' => ['country_id' => ['الأردن', 'Jordan', false], 'visa_type_id' => ['سياحية', null, false], 'service_id' => null, 'supplier_id' => ['مورد', null, false]],
            'route_snapshot' => false];
        $html = view('visa.requests.correction', $this->shell($locale, 'employee') + [
            'item' => $item, 'values' => ['supplier_id' => '', 'passports' => "N1\nP2"], 'picker' => null, 'outcome' => null, 'key' => str_repeat('k', 32),
            'expected_round' => '1', 'expected_version' => '1', 'chosen' => ['country' => null, 'type' => null, 'service' => null, 'supplier' => null],
            'errors' => (new ViewErrorBag)->put('default', new MessageBag(['customer_name' => ['bad']])),
        ])->render();
        $this->assertMatchesRegularExpression('/id="request-supplier_id" value=""\s+name="values\[supplier_id\]" data-keep-empty/', $html);
        $this->assertMatchesRegularExpression('/<input type="hidden" id="request-country_id" value="3"\s*>/', $html, 'Unselected context has no name.');
        $this->assertStringContainsString('name="values[passports]"', $html);
        $this->assertSame(2, preg_match_all('/name="values\[/', $html), 'Only the two selected fields are posted.');
        $this->assertStringContainsString('data-combo="supplier"', $html);
        $this->assertStringNotContainsString('data-combo="country"', $html);
        $this->assertStringContainsString(e(__('visa_review_ui.unselected_error')), $html);
        $this->assertStringContainsString('name="intent" value="search:supplier"', $html, 'The no-JavaScript picker posts the whole form.');
        $this->assertStringContainsString('<noscript>', $html);
        $this->assertStringNotContainsString(self::XSS, $html);
        $this->assertStringContainsString('js/visa-request-choices.js?v=', $html);
        $this->assertStringNotContainsString('visa-request-form.js', $html);
    }

    /** S13 keeps scoped download links, honest scan labels and escaped names without a manual release form. */
    public function test_file_rows_link_the_scoped_download_and_label_unscanned_files(): void
    {
        app()->setLocale('ar');
        $file = (object) ['id' => 11, 'original_name' => self::XSS.'.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 2048, 'scan_status' => 'pending_scan',
            'removed_at' => null, 'context' => 'proposed', 'usable' => true, 'downloadable' => true];
        $rows = view('visa.requests._file_items', ['files' => [$file], 'publicId' => 'VIS-000042', 'keep' => ['11']])->render();
        $this->assertStringContainsString('href="'.route('staff.visa-requests.file', ['publicId' => 'VIS-000042', 'id' => 11]).'"', $rows);
        $this->assertStringContainsString(e(__('visa_files.unscanned')), $rows);
        $this->assertMatchesRegularExpression('/name="keep_files\[\]" value="11"[^>]*checked/', $rows);
        $this->assertStringNotContainsString(self::XSS, $rows);

        $this->assertStringNotContainsString('name="attachment_ids[]"', $rows);
    }
}
