<?php

namespace Tests\Unit;

use App\Finance\FinanceDeliveryReads;
use Illuminate\Pagination\LengthAwarePaginator;
use Tests\TestCase;

/**
 * Database-free rendering of the manual resend card from in-memory read rows. The states themselves come from
 * FinanceDeliveryReads over MariaDB (FinanceRetryControlsHttpTest); this only checks what each given state shows.
 */
class FinanceRetryPresentationTest extends TestCase
{
    private const PHASES = ['eligible', 'waiting', 'processing', 'busy', 'delivered', 'none', 'superseded', 'unsupported'];

    private function render(string $locale, ?string $phase, bool $owner): string
    {
        app()->setLocale($locale);
        $notification = (object) ['id' => 7, 'visa_request_id' => 1, 'record_version' => 1, 'event_type' => 'approved_change', 'status' => 'failed_attention',
            'created_at' => '2026-09-30 09:00:00', 'next_attempt_at' => null, 'delivered_at' => null, 'previous_notification_id' => null, 'superseded_by_id' => null,
            'public_id' => 'VIS-000101', 'department_name_ar' => 'قسم', 'department_name_en' => 'Dept'];
        $recipients = new LengthAwarePaginator([(object) ['id' => 1, 'email_snapshot' => '"><script>alert(1)</script>@example.test', 'delivery_status' => 'failed_attention',
            'delivered_at' => null, 'attempts_total' => 3]], 1, 25, 1, ['path' => '/x', 'pageName' => 'recipient_page']);
        $filters = FinanceDeliveryReads::filters([]);
        $retry = $phase === null ? [] : ['retryRoute' => $owner ? 'owner.finance-delivery.retry' : 'staff.finance-delivery.retry', 'retryReason' => $owner, 'retry' => [
            'phase' => $phase, 'requested_at' => in_array($phase, ['waiting', 'processing'], true) ? '2026-09-30 10:00:00.000000' : null,
            'counts' => ['total' => 30, 'delivered' => 20, 'failed' => 4, 'unknown' => 3, 'waiting' => 2, 'processing' => 1],
        ]];

        return view('finance.delivery._detail', $retry + ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'filters' => $filters,
            'context' => FinanceDeliveryReads::context($filters), 'withDepartment' => $owner, 'listRoute' => $owner ? 'owner.finance-delivery' : 'staff.finance-delivery.index',
            'notification' => $notification, 'previous' => null, 'supersededBy' => null, 'recipients' => $recipients,
            'attempts' => new LengthAwarePaginator([], 0, 25, 1, ['path' => '/x', 'pageName' => 'attempt_page'])])->render();
    }

    public function test_only_an_eligible_state_offers_a_disabled_until_ready_control_with_csrf_and_the_scoped_endpoint(): void
    {
        foreach (['ar', 'en'] as $locale) {
            foreach ([false, true] as $owner) {
                $html = $this->render($locale, 'eligible', $owner);
                $this->assertSame(1, substr_count($html, 'data-finance-retry '));
                $this->assertMatchesRegularExpression('/<button type="button" class="btn btn-primary" data-retry-start disabled>/', $html);
                $this->assertStringNotContainsString('type="submit"', $html);
                $this->assertDoesNotMatchRegularExpression('/<form[^>]*\saction=/', $html, 'never navigates to the raw JSON endpoint');
                $this->assertStringContainsString('name="_token"', $html);
                $this->assertStringContainsString('<noscript>', $html);
                $this->assertStringContainsString('js/finance-retry.js', $html);
                $endpoint = route($owner ? 'owner.finance-delivery.retry' : 'staff.finance-delivery.retry', ['id' => 7, 'lang' => $locale]);
                $this->assertStringContainsString('data-endpoint="'.e($endpoint).'"', $html);
                $this->assertSame($owner, str_contains($html, 'name="reason"'));
                if ($owner) {
                    $this->assertStringContainsString('maxlength="1000" required', $html);
                    $this->assertStringContainsString(e(__('finance_retry.ui.reason_label')), $html);
                }
                // Messages travel as escaped data and are set as text by the script.
                $this->assertStringContainsString(e(json_encode(__('finance_retry.ui.accepted'), JSON_UNESCAPED_UNICODE)), $html);
                $this->assertStringContainsString(e(__('finance_retry.ui.phases.eligible')), $html);
                $this->assertStringContainsString(e(__('finance_retry.ui.counts', ['total' => 30, 'delivered' => 20, 'failed' => 4, 'unknown' => 3, 'waiting' => 2, 'processing' => 1])), $html);
                $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
                $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
            }
        }
    }

    public function test_every_other_state_is_honest_text_without_any_control(): void
    {
        foreach (['ar', 'en'] as $locale) {
            foreach (array_diff(self::PHASES, ['eligible']) as $phase) {
                $html = $this->render($locale, $phase, true);
                // Only the purchased icons included in the shipped subset may be referenced by this page.
                preg_match_all('/\btabler-([a-z-]+)\b/', $html, $icons);
                $shippedIcons = file_get_contents(public_path('ui/vuexy/icons.css'));
                foreach (array_unique($icons[1]) as $icon) {
                    $this->assertStringContainsString('.tabler-'.$icon.' {', $shippedIcons);
                }
                $this->assertStringContainsString('data-retry-phase="'.$phase.'"', $html);
                $this->assertStringContainsString(e(__('finance_retry.ui.phases.'.$phase)), $html, $phase);
                foreach (['data-finance-retry', 'data-retry-start', 'name="reason"', 'finance-retry.js'] as $control) {
                    $this->assertStringNotContainsString($control, $html, $phase);
                }
                $this->assertSame(in_array($phase, ['waiting', 'processing'], true), str_contains($html, 'datetime="2026-09-30T10:00:00Z"'), $phase);
                // A manual refresh only: the page never claims to update itself.
                $this->assertStringContainsString(e(__('finance_retry.ui.checked')), $html);
                $this->assertStringContainsString(e(__('finance_retry.ui.refresh')), $html);
            }
        }
    }

    public function test_waiting_and_accepted_wording_never_claims_delivery(): void
    {
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $this->assertNotSame(__('finance_retry.ui.phases.waiting', [], 'ar'), __('finance_retry.ui.phases.waiting', [], 'en'));
            foreach (['phases.waiting', 'phases.processing', 'accepted', 'replayed', 'uncertain'] as $key) {
                $this->assertStringNotContainsString(__('finance_delivery.statuses.delivered'), __('finance_retry.ui.'.$key), $key);
            }
        }
        // A caller that passes no resend route (the existing read fixtures) renders the read-only detail without the card.
        $this->assertStringNotContainsString('finance-retry-title', $this->render('en', null, false));
    }
}
