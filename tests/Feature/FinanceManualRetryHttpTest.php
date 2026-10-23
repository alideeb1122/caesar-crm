<?php

namespace Tests\Feature;

use App\Identity\StaffActivation;
use App\Identity\StaffFirstLogin;
use App\Organization\Departments;
use App\Organization\StaffAccountCreation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Support\StaffSetupTestCase;

/**
 * Real HTTP manual retry bridge over MariaDB: real staff/Owner login, session, CSRF, middleware and the real
 * FinanceManualRetry/FinanceDelivery. The failed delivery is a persisted fixture (locked approved_change, one confirmed
 * failure after three automatic attempts); the producer and worker are covered by FinanceManualRetryTest. No SMTP runs here.
 */
class FinanceManualRetryHttpTest extends StaffSetupTestCase
{
    private const TABLES = ['finance_manual_retries', 'finance_delivery_attempts', 'finance_recipients', 'finance_notifications', 'visa_request_versions', 'visa_requests'];

    private const TYPE = 'finance_notification.manual_retry';

    private const AUDIT = 'finance_notification.manual_retry_requested';

    private const HIDDEN = ['failed@example.test', 'other-dept@example.test', 'VIS-000', 'secret_marker', 'fin-retry-event', 'smtp'];

    private array $ids = [];

    private array $employee;

    private ?string $signedIn = null;

    private int $keys = 0;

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
            foreach ([...self::TABLES, 'command_attempts', 'visa_types', 'visa_countries'] as $table) {
                $this->database->table($table)->delete();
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

    /** A request with a locked v1 and its approved_change notification whose only recipient failed after every automatic attempt. */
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
            'event_type' => 'approved_change', 'event_key' => "fin-retry-event-$request", 'payload_snapshot' => '{"secret_marker":"payload"}',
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

    private function key(): string
    {
        return 'retry-http-key-'.str_pad((string) ++$this->keys, 8, '0', STR_PAD_LEFT);
    }

    private function signOut(): void
    {
        if ($this->signedIn !== null) {
            $this->httpRequest($this->signedIn === 'owner' ? '/owner/logout' : '/staff/logout', []);
            $this->signedIn = null;
        }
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

    private function asHead(int|string $id, array $data, string $lang = 'en'): TestResponse
    {
        return $this->browserJson('/staff/finance/delivery/'.$id.'/retry?lang='.$lang, $data);
    }

    private function asOwner(int|string $id, array $data, string $lang = 'en'): TestResponse
    {
        return $this->browserJson('/owner/finance-delivery/'.$id.'/retry?lang='.$lang, $data);
    }

    /** A real browser POST (session cookie and CSRF field) that asks for JSON, like the future controls. */
    private function browserJson(string $path, array $data): TestResponse
    {
        $this->withHeaders(['Accept' => 'application/json']);
        try {
            return $this->httpRequest($path, $data);
        } finally {
            $this->flushHeaders();
        }
    }

    private function snapshot(): array
    {
        $rows = [];
        foreach (['finance_notifications', 'finance_recipients', 'finance_delivery_attempts', 'finance_manual_retries', 'command_attempts', 'audit_events', 'outbox_events'] as $table) {
            $rows[$table] = $this->database->table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
        }

        return $rows;
    }

    /** No-store, only the documented keys, and nothing private: no address, request number, payload or transport detail. */
    private function safe(TestResponse $response, int $status, array $keys): array
    {
        $response->assertStatus($status);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringStartsWith('application/json', (string) $response->headers->get('Content-Type'));
        $body = $response->json();
        $this->assertEqualsCanonicalizing($keys, array_keys($body));
        $this->assertNotSame('', $body['message']);
        foreach (self::HIDDEN as $hidden) {
            $this->assertStringNotContainsStringIgnoringCase($hidden, $response->getContent());
        }

        return $body;
    }

    /** Refused with this status and nothing changed; returns the body. */
    private function unchanged(callable $request, int $status, array $keys = ['message']): array
    {
        $before = $this->snapshot();
        $body = $this->safe($request(), $status, $keys);
        $this->assertSame($before, $this->snapshot());

        return $body;
    }

    private function written(): array
    {
        return [
            $this->database->table('finance_manual_retries')->count(), $this->database->table('command_attempts')->where('command_type', self::TYPE)->count(),
            $this->database->table('audit_events')->where('event_type', self::AUDIT)->count(), $this->database->table('finance_delivery_attempts')->count(),
            $this->database->table('outbox_events')->count(),
        ];
    }

    public function test_head_command_is_accepted_once_then_replayed_and_a_new_key_is_refused_by_the_service(): void
    {
        $this->signIn($this->staff['account_code']);
        $outbox = $this->database->table('outbox_events')->count();
        $key = $this->key();
        // Browser extras never reach the service: same key, same canonical payload.
        $extras = ['recipients' => ['attacker@example.test'], 'state' => 'delivered', 'actor_user_id' => 1, 'department_id' => $this->ids['other_department'], 'payload' => '{}'];
        $response = $this->asHead($this->ids['n'], ['idempotency_key' => $key] + $extras);
        $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));
        $accepted = $this->safe($response, 200, ['id', 'replayed', 'message']);
        $this->assertSame(['id' => $this->ids['n'], 'replayed' => false, 'message' => trans('finance_retry.accepted', [], 'en')], $accepted);
        // One durable request by the head for the confirmed failure only; no attempt opened, nothing sent.
        $this->assertSame([1, 1, 1, 6, $outbox], $this->written());
        $retry = $this->database->table('finance_manual_retries')->first();
        $this->assertSame([$this->staff['id'], null], [(int) $retry->actor_user_id, $retry->delivery_attempt_id]);
        $this->assertSame('queued', $this->database->table('finance_recipients')->where('finance_notification_id', $this->ids['n'])->value('delivery_status'));
        $this->assertNull($this->database->table('audit_events')->where('event_type', self::AUDIT)->value('reason'));

        $replay = $this->safe($this->asHead($this->ids['n'], ['idempotency_key' => $key] + $extras, 'ar'), 200, ['id', 'replayed', 'message']);
        $this->assertSame(['id' => $this->ids['n'], 'replayed' => true, 'message' => trans('finance_retry.replayed', [], 'ar')], $replay);
        $busy = $this->unchanged(fn () => $this->asHead($this->ids['n'], ['idempotency_key' => $this->key()]), 422, ['message', 'errors']);
        $this->assertSame(['notification' => [trans('finance_retry.busy', [], 'en')]], $busy['errors']);
        $this->assertSame([1, 1, 1, 6, $outbox], $this->written());

        // Later the recipient is delivered: the same key still replays without a new command, and no state is claimed.
        $this->database->table('finance_recipients')->where('finance_notification_id', $this->ids['n'])->update(['delivery_status' => 'delivered', 'delivered_at' => '2026-09-30 09:00:00']);
        $this->database->table('finance_notifications')->where('id', $this->ids['n'])->update(['status' => 'delivered', 'delivered_at' => '2026-09-30 09:00:00', 'next_attempt_at' => null]);
        $after = $this->unchanged(fn () => $this->asHead($this->ids['n'], ['idempotency_key' => $key]), 200, ['id', 'replayed', 'message']);
        $this->assertTrue($after['replayed']);
        $done = $this->unchanged(fn () => $this->asHead($this->ids['n'], ['idempotency_key' => $this->key()]), 422, ['message', 'errors']);
        $this->assertSame(['notification' => [trans('finance_retry.nothing_to_retry', [], 'en')]], $done['errors']);
    }

    public function test_owner_exception_needs_a_reason_is_audited_and_a_replay_with_another_reason_conflicts(): void
    {
        $this->signInOwner();
        $key = $this->key();
        foreach ([[], ['reason' => '   '], ['reason' => ['array']], ['reason' => str_repeat('س', 1001)]] as $reason) {
            $body = $this->unchanged(fn () => $this->asOwner($this->ids['n_other'], ['idempotency_key' => $key] + $reason), 422, ['message', 'errors']);
            $this->assertSame(['reason'], array_keys($body['errors']));
        }
        $accepted = $this->safe($this->asOwner($this->ids['n_other'], ['idempotency_key' => $key, 'reason' => ' مستلم صحح عنوانه ', 'actor_user_id' => $this->staff['id']], 'ar'), 200, ['id', 'replayed', 'message']);
        $this->assertSame(['id' => $this->ids['n_other'], 'replayed' => false, 'message' => trans('finance_retry.accepted', [], 'ar')], $accepted);
        $ownerId = (int) $this->database->table('users')->where('account_code', $this->credentials['account_code'])->value('id');
        $audit = $this->database->table('audit_events')->where('event_type', self::AUDIT)->sole();
        $this->assertSame([$ownerId, 'مستلم صحح عنوانه', $this->ids['n_other']], [(int) $audit->actor_user_id, $audit->reason, (int) $audit->subject_id]);
        $this->assertSame($ownerId, (int) $this->database->table('finance_manual_retries')->value('actor_user_id'));

        $this->assertTrue($this->unchanged(fn () => $this->asOwner($this->ids['n_other'], ['idempotency_key' => $key, 'reason' => 'مستلم صحح عنوانه']), 200, ['id', 'replayed', 'message'])['replayed']);
        $conflict = $this->unchanged(fn () => $this->asOwner($this->ids['n_other'], ['idempotency_key' => $key, 'reason' => 'سبب آخر']), 422, ['message', 'errors']);
        $this->assertSame(['idempotency_key' => [trans('finance_retry.idempotency_conflict', [], 'en')]], $conflict['errors']);
        $this->unchanged(fn () => $this->asOwner(999999999, ['idempotency_key' => $this->key(), 'reason' => 'سبب']), 404);
        // The Owner session is not a staff session.
        $this->unchanged(fn () => $this->asHead($this->ids['n'], ['idempotency_key' => $this->key()]), 401);
        $this->assertSame([1, 1, 1, 6], array_slice($this->written(), 0, 4));
        $this->assertSame('failed_attention', $this->database->table('finance_recipients')->where('finance_notification_id', $this->ids['n'])->value('delivery_status'));
    }

    public function test_employee_hr_other_department_and_unknown_notifications_are_refused_without_effects(): void
    {
        $hrDepartment = app(Departments::class)->createForOwner($this->session, ['code' => 'HR', 'name_ar' => 'الموارد البشرية', 'name_en' => 'HR', 'display_order' => 3]);
        // Activation requires an active HR leader, so the account is prepared in the inactive department first.
        $hr = $this->member('hr', 'hr@example.test', $hrDepartment);
        app(Departments::class)->activateForOwner($this->session, $hrDepartment, ['reason' => 'تفعيل الموارد البشرية']);
        foreach ([$this->employee['account_code'], $hr['account_code']] as $account) {
            $this->signIn($account);
            foreach ([$this->ids['n'], $this->ids['n_other']] as $id) {
                $body = $this->unchanged(fn () => $this->asHead($id, ['idempotency_key' => $this->key()]), 403);
                $this->assertSame(trans('finance_retry.forbidden', [], 'en'), $body['message']);
            }
            $this->unchanged(fn () => $this->asOwner($this->ids['n'], ['idempotency_key' => $this->key(), 'reason' => 'سبب']), 401);
        }
        $this->signIn($this->staff['account_code']);
        // Another department's notification and an unknown one are the same 404.
        $other = $this->unchanged(fn () => $this->asHead($this->ids['n_other'], ['idempotency_key' => $this->key()]), 404);
        $unknown = $this->unchanged(fn () => $this->asHead(999999999999999999, ['idempotency_key' => $this->key()]), 404);
        $this->assertSame([trans('finance_retry.not_found', [], 'en')], array_unique([$other['message'], $unknown['message']]));
        $this->assertSame([0, 0, 0, 6], array_slice($this->written(), 0, 4));
    }

    public function test_signed_out_stale_suspended_and_inactive_sessions_are_refused_by_the_fresh_checks(): void
    {
        $this->signIn($this->staff['account_code']);
        $this->signOut();
        $this->unchanged(fn () => $this->asHead($this->ids['n'], ['idempotency_key' => $this->key()]), 401);

        $this->signIn($this->staff['account_code']);
        // The session fingerprint ignores department status; the service's fresh head check refuses the command.
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['status' => 'inactive']);
        $this->assertSame(trans('finance_retry.forbidden', [], 'en'), $this->unchanged(fn () => $this->asHead($this->ids['n'], ['idempotency_key' => $this->key()]), 403)['message']);
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['status' => 'active']);
        $this->database->table('users')->where('id', $this->staff['id'])
            ->update(['current_role_id' => $this->database->table('roles')->where('key', 'employee')->value('id')]);
        $this->unchanged(fn () => $this->asHead($this->ids['n'], ['idempotency_key' => $this->key()]), 401);

        $this->database->table('users')->where('id', $this->staff['id'])
            ->update(['current_role_id' => $this->database->table('roles')->where('key', 'department_head')->value('id')]);
        $this->signIn($this->staff['account_code']);
        $this->database->table('users')->where('id', $this->staff['id'])->update(['status' => 'suspended']);
        $this->unchanged(fn () => $this->asHead($this->ids['n'], ['idempotency_key' => $this->key()]), 401);
        $this->assertSame([0, 0, 0, 6], array_slice($this->written(), 0, 4));
    }

    public function test_missing_or_malformed_keys_csrf_get_and_unsafe_ids_change_nothing(): void
    {
        $this->signIn($this->staff['account_code']);
        foreach ([[], ['idempotency_key' => ''], ['idempotency_key' => ['retry-http-key-00000001']], ['idempotency_key' => 'short'], ['idempotency_key' => str_repeat('k', 65)], ['idempotency_key' => 'retry http key with spaces']] as $data) {
            $body = $this->unchanged(fn () => $this->asHead($this->ids['n'], $data), 422, ['message', 'errors']);
            $this->assertSame(['idempotency_key' => [trans('finance_retry.idempotency_key', [], 'en')]], $body['errors']);
        }
        // A missing or wrong CSRF token is stopped before the controller, by the unchanged web middleware.
        foreach (['', 'wrong-token'] as $token) {
            $before = $this->snapshot();
            $response = $this->browserJson('/staff/finance/delivery/'.$this->ids['n'].'/retry?lang=en', ['idempotency_key' => $this->key(), '_token' => $token])->assertStatus(419);
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $this->assertSame($before, $this->snapshot());
        }
        $before = $this->snapshot();
        $this->httpRequest('/staff/finance/delivery/'.$this->ids['n'].'/retry?lang=en')->assertStatus(405);
        foreach (['0', '01', 'abc', '-1', str_repeat('9', 19)] as $id) {
            $response = $this->asHead($id, ['idempotency_key' => $this->key()])->assertNotFound();
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        }
        $this->assertSame($before, $this->snapshot());
        // Unmatched routes do not load web session middleware. Restore the browser cookie's
        // session/token before the shared helper builds the authenticated logout POST.
        $this->httpRequest('/staff/sessions?lang=ar')->assertOk();
        $this->signInOwner();
        $before = $this->snapshot();
        $this->httpRequest('/owner/finance-delivery/'.$this->ids['n'].'/retry')->assertStatus(405);
        $this->asOwner(str_repeat('9', 19), ['idempotency_key' => $this->key(), 'reason' => 'سبب'])->assertNotFound();
        $this->assertSame($before, $this->snapshot());
        $this->assertSame([0, 0, 0, 6], array_slice($this->written(), 0, 4));
    }

    public function test_an_unexpected_failure_is_an_uncertain_503_and_the_same_key_can_be_sent_again(): void
    {
        $this->signIn($this->staff['account_code']);
        $key = $this->key();
        Log::spy();
        $armed = true;
        $this->database->beforeExecuting(function (string $query) use (&$armed, $key): void {
            if ($armed && str_starts_with($query, 'insert into `audit_events`')) {
                throw new RuntimeException('Injected failure for failed@example.test with '.$key);
            }
        });
        $before = $this->snapshot();
        $body = $this->safe($this->asHead($this->ids['n'], ['idempotency_key' => $key]), 503, ['message', 'outcome']);
        $this->assertSame(['message' => trans('finance_retry.uncertain', [], 'en'), 'outcome' => 'uncertain'], $body);
        $this->assertStringNotContainsString($key, json_encode($body));
        Log::shouldHaveReceived('warning')->once()->with('finance_manual_retry_uncertain', ['exception' => RuntimeException::class]);
        $this->assertSame($before, $this->snapshot());
        $armed = false;

        // Nothing committed here, so the caller's unchanged key now performs the command exactly once.
        $this->assertFalse($this->safe($this->asHead($this->ids['n'], ['idempotency_key' => $key]), 200, ['id', 'replayed', 'message'])['replayed']);
        $this->assertSame([1, 1, 1, 6], array_slice($this->written(), 0, 4));
    }
}
