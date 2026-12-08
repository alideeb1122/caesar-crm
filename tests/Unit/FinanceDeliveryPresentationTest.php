<?php

namespace Tests\Unit;

use App\Finance\FinanceDeliveryReads;
use Illuminate\Pagination\LengthAwarePaginator;
use Tests\TestCase;

/** Database-free checks of the finance delivery query validation, the honest recipient state and the shared partials. */
class FinanceDeliveryPresentationTest extends TestCase
{
    public function test_filters_keep_only_whitelisted_values_and_flag_everything_else(): void
    {
        $this->assertSame(['q' => 'VIS-00_1%', 'status' => 'unknown', 'event' => 'void', 'per_page' => 50, 'invalid' => false, 'page' => 3],
            FinanceDeliveryReads::filters(['q' => ' vis-00_1% ', 'status' => 'unknown', 'event' => 'void', 'per_page' => '50', 'page' => '3']));
        foreach ([['status' => 'sent'], ['event' => 'refund'], ['per_page' => '7'], ['per_page' => '25abc'], ['q' => str_repeat('1', 25)],
            ['q' => 'فيزا'], ['q' => ['x']], ['status' => ['unknown']], ['q' => "VIS\n1"]] as $query) {
            $filters = FinanceDeliveryReads::filters($query);
            $this->assertTrue($filters['invalid'], json_encode($query));
            $this->assertSame(['q' => '', 'status' => '', 'event' => '', 'per_page' => 25], array_intersect_key($filters, array_flip(['q', 'status', 'event', 'per_page'])));
        }
        $this->assertSame(1, FinanceDeliveryReads::filters(['page' => '-2'])['page']);
        $this->assertSame(['per_page' => 25], FinanceDeliveryReads::context(FinanceDeliveryReads::filters([])));
        $this->assertSame(['status' => 'queued', 'per_page' => 10, 'page' => 2], FinanceDeliveryReads::context(FinanceDeliveryReads::filters(['status' => 'queued', 'per_page' => '10', 'page' => '2'])));
    }

    public function test_a_superseded_notification_never_shows_a_waiting_recipient_as_pending(): void
    {
        $this->assertSame('superseded', FinanceDeliveryReads::recipientState('superseded_by_correction', 'retry_wait'));
        $this->assertSame('superseded', FinanceDeliveryReads::recipientState('superseded_by_correction', 'queued'));
        foreach (['delivered', 'unknown', 'failed_attention', 'processing'] as $state) {
            $this->assertSame($state, FinanceDeliveryReads::recipientState('superseded_by_correction', $state));
        }
        $this->assertSame('retry_wait', FinanceDeliveryReads::recipientState('partial', 'retry_wait'));
    }

    /** Renders the shared partials from in-memory rows: escaped addresses, translated causes, no raw codes, both languages. */
    public function test_partials_render_honest_states_without_raw_codes(): void
    {
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $row = (object) ['id' => 7, 'visa_request_id' => 1, 'record_version' => 2, 'event_type' => 'administrative_correction', 'status' => 'unknown',
                'created_at' => '2026-09-30 09:00:00.000000', 'next_attempt_at' => null, 'delivered_at' => null, 'previous_notification_id' => 6, 'superseded_by_id' => null,
                'public_id' => 'VIS-000101', 'department_name_ar' => 'قسم', 'department_name_en' => 'Dept', 'recipients_total' => 2, 'recipients_delivered' => 0];
            $filters = FinanceDeliveryReads::filters(['status' => 'bogus']);
            $common = ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'filters' => $filters, 'context' => FinanceDeliveryReads::context($filters),
                'withDepartment' => true, 'listRoute' => 'owner.finance-delivery', 'showRoute' => 'owner.finance-delivery.show'];
            $list = view('finance.delivery._list', $common + ['list' => new LengthAwarePaginator([$row], 30, 10, 2, ['path' => '/x'])])->render();
            $this->assertStringContainsString(e(__('finance_delivery.invalid_filters')), $list);
            $this->assertStringContainsString('/owner/finance-delivery/7?lang='.$locale.'&amp;per_page=25', $list);
            $this->assertStringContainsString(e(__('finance_delivery.statuses.unknown')), $list);

            $recipients = new LengthAwarePaginator([(object) ['id' => 1, 'email_snapshot' => '<b>a@example.test', 'delivery_status' => 'retry_wait', 'delivered_at' => null, 'attempts_total' => 1]],
                1, 25, 1, ['path' => '/x', 'pageName' => 'recipient_page']);
            $attempt = ['scheduled_at' => '2026-09-30 08:00:00', 'started_at' => '2026-09-30 08:00:01', 'email_snapshot' => 'a@example.test', 'actor_name_ar' => 'رئيس', 'actor_name_en' => null];
            $attempts = new LengthAwarePaginator([
                (object) (['id' => 1, 'attempt_number' => 2, 'trigger_kind' => 'manual', 'finished_at' => '2026-09-30 08:00:02', 'result' => 'unknown', 'safe_error_code' => 'weird_code'] + $attempt),
                (object) (['id' => 2, 'attempt_number' => 1, 'trigger_kind' => 'automatic', 'finished_at' => null, 'result' => null, 'safe_error_code' => null] + $attempt),
            ], 2, 25, 1, ['path' => '/x', 'pageName' => 'attempt_page']);
            $row->status = 'superseded_by_correction';
            $detail = view('finance.delivery._detail', $common + ['notification' => $row, 'previous' => (object) ['record_version' => 1, 'event_type' => 'request'],
                'supersededBy' => null, 'recipients' => $recipients, 'attempts' => $attempts])->render();
            $this->assertStringContainsString(e(__('finance_delivery.statuses.superseded')), $detail);
            $this->assertStringContainsString('&lt;b&gt;a@example.test', $detail);
            $this->assertStringNotContainsString('<b>a@example.test', $detail);
            $this->assertStringContainsString(e(__('finance_delivery.causes.other')), $detail);
            $this->assertStringContainsString(e(__('finance_delivery.results.open')), $detail);
            $this->assertStringContainsString(e(__('finance_delivery.triggers.manual', ['name' => $locale === 'ar' ? 'أ. رئيس' : 'رئيس'])), $detail);
            $this->assertStringContainsString('datetime="2026-09-30T08:00:02Z"', $detail);
            $this->assertStringNotContainsString('weird_code', $detail);
        }
    }

    /** One accepted address beside an uncertain one must not read as "accepted for every recipient". */
    public function test_a_delivered_recipient_never_claims_delivery_to_all_recipients(): void
    {
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $notification = (object) ['id' => 7, 'visa_request_id' => 1, 'record_version' => 1, 'event_type' => 'request', 'status' => 'unknown',
                'created_at' => '2026-09-30 09:00:00', 'next_attempt_at' => null, 'delivered_at' => null, 'previous_notification_id' => null, 'superseded_by_id' => null,
                'public_id' => 'VIS-000101', 'department_name_ar' => 'قسم', 'department_name_en' => 'Dept'];
            $recipients = new LengthAwarePaginator([
                (object) ['id' => 1, 'email_snapshot' => 'ok@example.test', 'delivery_status' => 'delivered', 'delivered_at' => '2026-09-30 09:00:05', 'attempts_total' => 1],
                (object) ['id' => 2, 'email_snapshot' => 'maybe@example.test', 'delivery_status' => 'unknown', 'delivered_at' => null, 'attempts_total' => 1],
            ], 2, 25, 1, ['path' => '/x', 'pageName' => 'recipient_page']);
            $filters = FinanceDeliveryReads::filters([]);
            $detail = view('finance.delivery._detail', ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'filters' => $filters,
                'context' => FinanceDeliveryReads::context($filters), 'withDepartment' => false, 'listRoute' => 'staff.finance-delivery.index',
                'notification' => $notification, 'previous' => null, 'supersededBy' => null, 'recipients' => $recipients,
                'attempts' => new LengthAwarePaginator([], 0, 25, 1, ['path' => '/x', 'pageName' => 'attempt_page'])])->render();
            $this->assertStringNotContainsString(e(__('finance_delivery.status_help.delivered')), $detail);
            $this->assertStringContainsString(e(__('finance_delivery.recipient_help.delivered')), $detail);
            $this->assertStringContainsString(e(__('finance_delivery.status_help.unknown')), $detail);
            $this->assertStringContainsString(e(__('finance_delivery.accepted_note')), $detail);
        }
    }

    /** D-263: a held file, a verification wait, a scan wait and an unknown result each read differently; none claims a failure. */
    public function test_attention_hints_separate_held_files_scan_waits_and_unknown_results(): void
    {
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $filters = FinanceDeliveryReads::filters([]);
            $render = fn (?string $files, ?string $alert, int $unknown, string $status = 'queued'): string => view('finance.delivery._detail', [
                'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'filters' => $filters, 'context' => FinanceDeliveryReads::context($filters),
                'withDepartment' => false, 'listRoute' => 'staff.finance-delivery.index',
                'notification' => (object) ['id' => 9, 'air_ticket_id' => 3, 'ground_transport_order_id' => null, 'record_version' => 1, 'event_type' => 'request', 'status' => $status,
                    'created_at' => '2026-10-30 09:00:00', 'next_attempt_at' => null, 'delivered_at' => null, 'previous_notification_id' => null, 'superseded_by_id' => null,
                    'public_id' => 'TKT-000009', 'department_name_ar' => 'قسم', 'department_name_en' => 'Dept'],
                'previous' => null, 'supersededBy' => null, 'attention' => ['files' => $files, 'alert' => $alert],
                'retry' => ['phase' => 'none', 'requested_at' => null, 'counts' => ['total' => 2, 'delivered' => 0, 'failed' => 0, 'unknown' => $unknown, 'waiting' => 0, 'processing' => 0]],
                'recipients' => new LengthAwarePaginator([], 0, 25, 1, ['path' => '/x', 'pageName' => 'recipient_page']),
                'attempts' => new LengthAwarePaginator([], 0, 25, 1, ['path' => '/x', 'pageName' => 'attempt_page'])])->render();

            $held = $render('held', 'open', 0);
            $this->assertStringContainsString(e(__('finance_delivery.statuses.files_held')), $held);
            $this->assertStringContainsString(e(__('finance_delivery.status_help.files_held')), $held);
            $this->assertStringContainsString(e(__('finance_delivery.attention.alert_open')), $held);
            $this->assertStringNotContainsString(e(__('finance_delivery.status_help.waiting_files')), $held);

            $scan = $render('waiting', null, 0);
            $this->assertStringContainsString(e(__('finance_delivery.status_help.waiting_files')), $scan);
            foreach (['files_verifying', 'alert_open'] as $hint) {
                $this->assertStringNotContainsString('data-finance-attention="'.$hint.'"', $scan);
            }
            $this->assertStringNotContainsString(e(__('finance_delivery.statuses.files_held')), $scan);

            $verifying = $render('usable', null, 0);
            $this->assertStringNotContainsString(e(__('finance_delivery.status_help.waiting_files')), $verifying);
            $this->assertStringContainsString(e(__('finance_delivery.status_help.verifying_files')), $verifying);
            $this->assertStringContainsString('data-finance-attention="files_verifying"', $verifying);

            $unknown = $render(null, 'open', 2, 'unknown');
            $this->assertStringContainsString(e(trans_choice('finance_delivery.attention.unknown', 2, ['count' => 2])), $unknown);
            $this->assertStringContainsString(e(__('finance_delivery.statuses.unknown')), $unknown);
            $this->assertStringNotContainsString(e(__('finance_delivery.statuses.failed_attention')), $unknown);
        }
    }
}
