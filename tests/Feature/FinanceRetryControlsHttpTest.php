<?php

namespace Tests\Feature;

use App\Identity\StaffActivation;
use App\Identity\StaffFirstLogin;
use App\Organization\Departments;
use App\Organization\StaffAccountCreation;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\StaffSetupTestCase;

/**
 * Real HTTP manual resend controls over MariaDB: real staff/Owner login, session, CSRF, the rendered detail page, the real
 * JSON command and FinanceDeliveryReads. Delivery history is a persisted fixture; the worker's own claim/send is covered by
 * FinanceManualRetryTest, so a later worker step is written as the rows that worker leaves. No SMTP runs here.
 */
class FinanceRetryControlsHttpTest extends StaffSetupTestCase
{
    private const TABLES = ['finance_manual_retries', 'finance_delivery_attempts', 'finance_recipients', 'finance_notifications', 'visa_request_versions', 'visa_requests'];

    private array $ids = [];

    private array $employee;

    private ?string $signedIn = null;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([...self::TABLES, 'command_attempts'] as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->activeStaff('department_head');
        app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الفيزا']);
        $this->employee = $this->member('employee', 'employee@example.test', $this->staff['department']);
        $times = ['created_at' => '2026-09-29 08:00:00', 'updated_at' => '2026-09-29 08:00:00'];
        $this->ids['other_department'] = $this->database->table('departments')->insertGetId(['code' => 'TRAVEL', 'name_ar' => 'قسم السفر', 'name_en' => 'Travel department', 'status' => 'active', 'display_order' => 2] + $times);
        $this->ids['country'] = $this->database->table('visa_countries')->insertGetId(['name_ar' => 'دولة', 'name_en' => null, 'normalized_name' => 'دولة', 'status' => 'active', 'display_order' => 1] + $times);
        $this->ids['type'] = $this->database->table('visa_types')->insertGetId(['country_id' => $this->ids['country'], 'name_ar' => 'نوع', 'name_en' => null, 'normalized_name' => 'نوع', 'status' => 'active', 'display_order' => 1] + $times);
        $this->ids['n'] = $this->failed('VIS-000101', $this->staff['department'], 'failed@example.test');
        $this->ids['n_other'] = $this->failed('VIS-000202', $this->ids['other_department'], 'other-dept@example.test');
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            // The fixture links old -> correction and correction -> old. Break the previous link before ordered removal.
            $this->database->table('finance_notifications')->update(['previous_notification_id' => null]);
            foreach ([...self::TABLES, 'command_attempts', 'visa_types', 'visa_countries'] as $table) {
                // A superseded notification references its later correction, so rows go oldest first.
                $this->database->table($table)->orderBy('id')->delete();
            }
            // ActiveOwnerTestCase removes departments after their audit and identity references.
        }
        parent::tearDown();
    }

    private function member(string $role, string $email, int $department): array
    {
        $handoff = app(StaffAccountCreation::class)->createForOwner($this->session, [
            'display_name_ar' => 'عضو', 'display_name_en' => 'Member', 'recovery_email' => $email,
            'department_id' => $department, 'role' => $role, 'preferred_locale' => 'ar',
        ]);
        $id = (int) $this->database->table('users')->where('account_code', $handoff['account_code'])->value('id');
        $session = $this->store();
        app(StaffFirstLogin::class)->start($session, $handoff['account_code'], $handoff['temporary_password']);
        app(StaffFirstLogin::class)->changePassword($session, $handoff['temporary_password'], self::PASSWORD);
        $this->database->table('users')->where('id', $id)->update(['recovery_email_verified_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        app(StaffFirstLogin::class)->start($session, $handoff['account_code'], self::PASSWORD);
        app(StaffActivation::class)->activate($session);

        return ['id' => $id, 'account_code' => $handoff['account_code']];
    }

    /** A locked v1 approved_change notification whose only recipient failed after every automatic attempt. */
    private function failed(string $publicId, int $department, string $email): int
    {
        $request = $this->database->table('visa_requests')->insertGetId([
            'public_id' => $publicId, 'creator_user_id' => $this->employee['id'], 'department_id' => $department, 'request_mode' => 'visa',
            'country_id' => $this->ids['country'], 'visa_type_id' => $this->ids['type'], 'country_name_ar_snapshot' => 'دولة', 'visa_type_name_ar_snapshot' => 'نوع',
            'requires_transport_route_snapshot' => 0, 'payment_status' => 'cash_customer', 'cash_location' => null, 'customer_type' => 'regular_customer', 'customer_name' => 'عميل',
            'submission_date' => '2026-09-29', 'status' => 'submitted', 'preparation_status' => 'preparing', 'currency_code' => 'USD',
            'sale_amount' => '1.000', 'cost_amount' => '0.000', 'initial_notes' => 'ملاحظة', 'current_version' => 1,
            'created_at' => '2026-09-29 08:00:00', 'updated_at' => '2026-09-29 08:00:00',
        ]);
        $this->database->table('visa_request_versions')->insert([
            'visa_request_id' => $request, 'version_number' => 1, 'approved_snapshot' => '{"request_mode":"visa"}',
            'traveler_passports_snapshot' => '["N1234567"]', 'attachment_ids_snapshot' => '[]', 'source_kind' => 'create', 'source_id' => null,
            'approved_by_user_id' => $this->employee['id'], 'approved_at' => '2026-09-29 08:00:00', 'locked_at' => '2026-09-29 09:00:00',
        ]);
        $notification = $this->database->table('finance_notifications')->insertGetId([
            'visa_request_id' => $request, 'record_version' => 1, 'department_id' => $department, 'creator_user_id' => $this->employee['id'],
            'event_type' => 'approved_change', 'event_key' => "fin-controls-event-$request", 'payload_snapshot' => '{"secret_marker":"payload"}',
            'status' => 'failed_attention', 'created_at' => '2026-09-30 08:00:00', 'next_attempt_at' => null, 'delivered_at' => null,
        ]);
        $recipient = $this->database->table('finance_recipients')->insertGetId(['finance_notification_id' => $notification, 'email_snapshot' => $email, 'delivery_status' => 'failed_attention']);
        foreach ([1, 2, 3] as $number) {
            $this->database->table('finance_delivery_attempts')->insert([
                'finance_recipient_id' => $recipient, 'attempt_number' => $number, 'trigger_kind' => 'automatic', 'actor_user_id' => null,
                'scheduled_at' => "2026-09-30 08:0$number:00", 'started_at' => "2026-09-30 08:0$number:01", 'finished_at' => "2026-09-30 08:0$number:02",
                'result' => 'failed', 'safe_error_code' => 'smtp_rejected',
            ]);
        }

        return $notification;
    }

    private function signIn(string $accountCode): void
    {
        $this->enableHttp();
        $this->signOut();
        $this->signedIn = 'staff';
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $accountCode, 'password' => self::PASSWORD])->assertRedirect(route('staff.home', ['lang' => 'ar']));
    }

    private function signInOwner(): void
    {
        $this->enableHttp();
        $this->signOut();
        $this->signInHttp();
        $this->signedIn = 'owner';
    }

    private function signOut(): void
    {
        if ($this->signedIn !== null) {
            $this->httpRequest($this->signedIn === 'owner' ? '/owner/logout' : '/staff/logout', []);
            $this->signedIn = null;
        }
    }

    /** The rendered page: no-store, its resend phase and the card's own data, never the private payload. */
    private function page(string $path, string $phase): string
    {
        $response = $this->httpRequest($path)->assertOk();
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $html = $response->getContent();
        $this->assertStringContainsString('data-retry-phase="'.$phase.'"', $html);
        $this->assertSame($phase === 'eligible', str_contains($html, 'data-finance-retry'), $phase);
        $this->assertSame($phase === 'eligible', str_contains($html, 'js/finance-retry.js'), $phase);
        $this->assertStringNotContainsString('secret_marker', $html);
        $this->assertStringNotContainsString('smtp_rejected', $html);

        return $html;
    }

    /** Posts to the endpoint the rendered form names, as the script does: JSON accepted, form fields and the session CSRF token. */
    private function submit(string $html, array $data): TestResponse
    {
        $this->assertMatchesRegularExpression('/<input type="hidden" name="_token" value="[^"]+"/', $html);
        $this->assertSame(1, preg_match('/data-endpoint="([^"]+)"/', $html, $match));
        $endpoint = parse_url(html_entity_decode($match[1]));
        $this->withHeaders(['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest']);
        try {
            return $this->httpRequest($endpoint['path'].'?'.$endpoint['query'], $data);
        } finally {
            $this->flushHeaders();
        }
    }

    private function counts(int $total, int $delivered, int $failed, int $unknown, int $waiting, int $processing, string $locale): string
    {
        return e(trans('finance_retry.ui.counts', compact('total', 'delivered', 'failed', 'unknown', 'waiting', 'processing'), $locale));
    }

    public function test_head_resend_from_the_page_is_read_back_as_waiting_processing_and_outcome_across_reloads(): void
    {
        // 25 accepted recipients after the failed one: the second recipient page holds no failure, yet the card reads them all.
        $this->database->table('finance_notifications')->where('id', $this->ids['n'])->update(['status' => 'partial']);
        foreach (range(1, 25) as $number) {
            $this->database->table('finance_recipients')->insert(['finance_notification_id' => $this->ids['n'], 'email_snapshot' => sprintf('ok%02d@example.test', $number),
                'delivery_status' => 'delivered', 'delivered_at' => '2026-09-30 08:00:30']);
        }
        $this->signIn($this->staff['account_code']);
        $path = '/staff/finance/delivery/'.$this->ids['n'].'?lang=en';
        $html = $this->page($path.'&recipient_page=2', 'eligible');
        // Pagination hides it from the recipient table, not from the independently paginated attempt history.
        $document = new \DOMDocument;
        @$document->loadHTML($html, LIBXML_NONET);
        $recipientSection = (new \DOMXPath($document))->query('//section[@aria-labelledby="finance-delivery-recipients-title"]')->item(0);
        $this->assertNotNull($recipientSection);
        $this->assertStringNotContainsString('failed@example.test', $recipientSection->textContent);
        $this->assertStringContainsString($this->counts(26, 25, 1, 0, 0, 0, 'en'), $html);
        $this->assertStringContainsString('data-endpoint="'.e(route('staff.finance-delivery.retry', ['id' => $this->ids['n'], 'lang' => 'en'])).'"', $html);
        $this->assertStringNotContainsString('name="reason"', $html);
        $this->assertStringNotContainsString('other-dept@example.test', $html);

        $key = 'controls-head-key-0001';
        $form = $html;
        $accepted = $this->submit($form, ['idempotency_key' => $key])->assertOk()->json();
        $this->assertSame(['id' => $this->ids['n'], 'replayed' => false], array_intersect_key($accepted, ['id' => 0, 'replayed' => 0]));
        $retry = $this->database->table('finance_manual_retries')->sole();
        $this->assertSame([$this->staff['id'], null], [(int) $retry->actor_user_id, $retry->delivery_attempt_id]);

        // Reload: the durable request is waiting for the worker; nothing sent and no control offered.
        $html = $this->page($path, 'waiting');
        $this->assertStringContainsString(e(trans('finance_retry.ui.phases.waiting', [], 'en')), $html);
        $this->assertStringContainsString('datetime="'.str_replace(' ', 'T', substr($retry->requested_at, 0, 19)).'Z"', $html);
        $this->assertStringContainsString($this->counts(26, 25, 0, 0, 1, 0, 'en'), $html);
        // A lost reply sent again from the same form with the same key is a replay; still one real request.
        $this->assertTrue($this->submit($form, ['idempotency_key' => $key])->assertOk()->json('replayed'));
        $this->assertSame(1, $this->database->table('finance_manual_retries')->count());

        // The worker opened the manual attempt for that request.
        $recipient = (int) $retry->finance_recipient_id;
        $attempt = $this->database->table('finance_delivery_attempts')->insertGetId(['finance_recipient_id' => $recipient, 'attempt_number' => 4, 'trigger_kind' => 'manual',
            'actor_user_id' => $this->staff['id'], 'scheduled_at' => $retry->requested_at, 'started_at' => $retry->requested_at, 'finished_at' => null, 'result' => null, 'safe_error_code' => null]);
        $this->database->table('finance_manual_retries')->where('id', $retry->id)->update(['delivery_attempt_id' => $attempt]);
        $this->database->table('finance_recipients')->where('id', $recipient)->update(['delivery_status' => 'processing']);
        $this->database->table('finance_notifications')->where('id', $this->ids['n'])->update(['status' => 'processing']);
        $html = $this->page($path, 'processing');
        $this->assertStringContainsString($this->counts(26, 25, 0, 0, 0, 1, 'en'), $html);

        // ...and finished it: the mail server accepted the last recipient.
        $this->database->table('finance_delivery_attempts')->where('id', $attempt)->update(['finished_at' => $retry->requested_at, 'result' => 'delivered']);
        $this->database->table('finance_recipients')->where('id', $recipient)->update(['delivery_status' => 'delivered', 'delivered_at' => $retry->requested_at]);
        $this->database->table('finance_notifications')->where('id', $this->ids['n'])->update(['status' => 'delivered', 'delivered_at' => $retry->requested_at, 'next_attempt_at' => null]);
        $html = $this->page($path, 'delivered');
        $this->assertStringContainsString($this->counts(26, 26, 0, 0, 0, 0, 'en'), $html);
    }

    public function test_owner_needs_a_visible_reason_and_superseded_unknown_or_busy_notifications_offer_nothing(): void
    {
        $this->signInOwner();
        $path = '/owner/finance-delivery/'.$this->ids['n_other'].'?lang=ar';
        $html = $this->page($path, 'eligible');
        $this->assertMatchesRegularExpression('/<textarea id="finance-retry-reason" name="reason"[^>]*maxlength="1000" required/', $html);
        $this->assertStringContainsString('data-endpoint="'.e(route('owner.finance-delivery.retry', ['id' => $this->ids['n_other'], 'lang' => 'ar'])).'"', $html);
        $this->assertStringContainsString(e(trans('finance_retry.ui.reason_label', [], 'ar')), $html);

        $this->submit($html, ['idempotency_key' => 'controls-owner-key-0001'])->assertStatus(422)->assertJsonValidationErrors(['reason']);
        $this->assertSame(0, $this->database->table('finance_manual_retries')->count());
        $reason = '<b onclick="x">عنوان المستلم صُحّح</b>';
        $this->assertFalse($this->submit($html, ['idempotency_key' => 'controls-owner-key-0001', 'reason' => $reason])->assertOk()->json('replayed'));
        $html = $this->page($path, 'waiting');
        // The audited reason is not echoed on the tracking page.
        $this->assertStringNotContainsString('onclick', $html);
        $this->assertStringNotContainsString('عنوان المستلم صُحّح', $html);

        // A correction replaced it: the unconsumed historical request is never presented as pending.
        $visaRequest = (int) $this->database->table('finance_notifications')->where('id', $this->ids['n_other'])->value('visa_request_id');
        $correction = $this->database->table('finance_notifications')->insertGetId(['visa_request_id' => $visaRequest, 'record_version' => 1,
            'department_id' => $this->ids['other_department'], 'creator_user_id' => $this->employee['id'], 'event_type' => 'administrative_correction',
            'event_key' => 'fin-controls-correction', 'payload_snapshot' => '{"secret_marker":"payload"}', 'status' => 'queued', 'created_at' => '2026-09-30 09:00:00',
            'previous_notification_id' => $this->ids['n_other']]);
        $this->database->table('finance_notifications')->where('id', $this->ids['n_other'])->update(['status' => 'superseded_by_correction', 'superseded_by_id' => $correction, 'next_attempt_at' => null]);
        $html = $this->page($path, 'superseded');
        $this->assertStringNotContainsString(e(trans('finance_retry.ui.phases.waiting', [], 'ar')), $html);
        $this->assertSame(1, $this->database->table('finance_manual_retries')->whereNull('delivery_attempt_id')->count());

        // Unknown only: never resent. Automatic retry still scheduled: busy until its result is known.
        $other = '/owner/finance-delivery/'.$this->ids['n'].'?lang=en';
        $this->database->table('finance_recipients')->where('finance_notification_id', $this->ids['n'])->update(['delivery_status' => 'unknown']);
        $this->database->table('finance_notifications')->where('id', $this->ids['n'])->update(['status' => 'unknown']);
        $this->page($other, 'none');
        $this->database->table('finance_recipients')->where('finance_notification_id', $this->ids['n'])->update(['delivery_status' => 'retry_wait']);
        $this->database->table('finance_notifications')->where('id', $this->ids['n'])->update(['status' => 'retry_wait', 'next_attempt_at' => '2026-09-30 10:00:00']);
        $this->page($other, 'busy');
        // An unlocked version is not a supported event: hidden even with a confirmed failure.
        $this->database->table('finance_recipients')->where('finance_notification_id', $this->ids['n'])->update(['delivery_status' => 'failed_attention']);
        $this->database->table('finance_notifications')->where('id', $this->ids['n'])->update(['status' => 'failed_attention', 'next_attempt_at' => null]);
        $this->page($other, 'eligible');
        $this->database->table('visa_request_versions')->where('visa_request_id', $this->database->table('finance_notifications')->where('id', $this->ids['n'])->value('visa_request_id'))
            ->update(['locked_at' => null]);
        $this->page($other, 'unsupported');
    }

    public function test_employees_and_other_department_heads_get_no_control_and_no_private_detail(): void
    {
        $this->signIn($this->employee['account_code']);
        $denied = $this->httpRequest('/staff/finance/delivery/'.$this->ids['n'].'?lang=en')->assertStatus(403)->getContent();
        foreach (['data-finance-retry', 'data-retry-phase', 'failed@example.test', 'finance-retry.js'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $denied);
        }
        $this->signIn($this->staff['account_code']);
        $missing = $this->httpRequest('/staff/finance/delivery/'.$this->ids['n_other'].'?lang=en')->assertStatus(404)->getContent();
        foreach (['data-finance-retry', 'data-retry-phase', 'other-dept@example.test', 'VIS-000202'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $missing);
        }
        $this->assertSame(0, $this->database->table('finance_manual_retries')->count());
    }
}
