<?php

namespace Tests\Feature;

use App\Identity\StaffActivation;
use App\Identity\StaffFirstLogin;
use App\Organization\Departments;
use App\Organization\StaffAccountCreation;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\StaffSetupTestCase;

/**
 * Real HTTP finance delivery tracking over MariaDB: real staff/Owner login, session and the real FinanceDeliveryReads and
 * FinanceRouteAccess. Persisted notification/recipient/attempt rows are fixtures with fixed past times; the DB clock and
 * session clock are never reset mid-fixture.
 */
class FinanceDeliveryHttpTest extends StaffSetupTestCase
{
    private const LONG_EMAIL = 'very.long.finance.address.for.wrapping.check@example-finance-department.test';

    private const FIXTURE_ADDRESSES = ['stale-retry@example.test', 'accepted@example.test', self::LONG_EMAIL, 'tag@example.test', 'other-dept@example.test'];

    private array $ids = [];

    private array $employee;

    private ?string $signedIn = null;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['finance_delivery_attempts', 'finance_recipients', 'finance_notifications', 'visa_request_versions', 'visa_requests'] as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->activeStaff('department_head');
        app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الفيزا']);
        $this->employee = $this->member('employee', 'employee@example.test', $this->staff['department']);
        $this->seedDelivery();
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $this->database->table('finance_delivery_attempts')->delete();
            $this->database->table('finance_recipients')->delete();
            $this->database->table('finance_notifications')->update(['previous_notification_id' => null, 'superseded_by_id' => null, 'status' => 'queued', 'next_attempt_at' => null, 'delivered_at' => null]);
            foreach (['finance_notifications', 'visa_request_versions', 'visa_requests', 'visa_types', 'visa_countries'] as $table) {
                $this->database->table($table)->delete();
            }
            if (isset($this->ids['other_department'])) {
                $this->database->table('departments')->where('id', $this->ids['other_department'])->delete();
            }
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

    /** Signs the current browser out over HTTP, so the next request starts without a session. */
    private function signOut(): void
    {
        if ($this->signedIn !== null) {
            $this->httpRequest($this->signedIn === 'owner' ? '/owner/logout' : '/staff/logout', []);
            $this->signedIn = null;
        }
    }

    /** A fresh browser session signed in over HTTP. */
    private function signIn(string $accountCode): void
    {
        $this->enableHttp();
        $this->signOut();
        $this->signedIn = 'staff';
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $accountCode, 'password' => self::PASSWORD])->assertRedirect(route('staff.home', ['lang' => 'ar']));
    }

    private function request(string $publicId, int $department, int $versions): int
    {
        $times = ['created_at' => '2026-09-29 08:00:00', 'updated_at' => '2026-09-29 08:00:00'];
        $id = $this->database->table('visa_requests')->insertGetId([
            'public_id' => $publicId, 'creator_user_id' => $this->employee['id'], 'department_id' => $department, 'request_mode' => 'visa',
            'country_id' => $this->ids['country'], 'visa_type_id' => $this->ids['type'], 'country_name_ar_snapshot' => 'دولة', 'visa_type_name_ar_snapshot' => 'نوع',
            'requires_transport_route_snapshot' => 0, 'payment_status' => 'cash_customer', 'cash_location' => null, 'customer_type' => 'regular_customer', 'customer_name' => 'عميل',
            'submission_date' => '2026-09-29', 'status' => 'submitted', 'preparation_status' => 'preparing', 'currency_code' => 'USD',
            'sale_amount' => '1.000', 'cost_amount' => '0.000', 'initial_notes' => 'ملاحظة', 'current_version' => $versions,
        ] + $times);
        for ($version = 1; $version <= $versions; $version++) {
            $this->database->table('visa_request_versions')->insert([
                'visa_request_id' => $id, 'version_number' => $version, 'approved_snapshot' => '{"request_mode":"visa"}',
                'traveler_passports_snapshot' => '["N1234567"]', 'attachment_ids_snapshot' => '[]', 'source_kind' => 'create', 'source_id' => null,
                'approved_by_user_id' => $this->employee['id'], 'approved_at' => '2026-09-29 08:00:00', 'locked_at' => null,
            ]);
        }

        return $id;
    }

    private function notification(int $request, int $department, int $version, string $event, string $status, string $created, array $extra = []): int
    {
        // array_replace, not +: the base already holds every key, so a union would silently drop the overrides.
        return $this->database->table('finance_notifications')->insertGetId(array_replace([
            'visa_request_id' => $request, 'record_version' => $version, 'department_id' => $department, 'creator_user_id' => $this->employee['id'],
            'event_type' => $event, 'event_key' => "fin-http-secret-key-$request-$version", 'payload_snapshot' => '{"secret_marker":"payload-should-not-render"}',
            'status' => $status, 'created_at' => $created, 'next_attempt_at' => null, 'delivered_at' => null, 'previous_notification_id' => null, 'superseded_by_id' => null,
        ], $extra));
    }

    private function recipient(int $notification, string $email, string $status, ?string $delivered = null): int
    {
        return $this->database->table('finance_recipients')->insertGetId(['finance_notification_id' => $notification, 'email_snapshot' => $email, 'delivery_status' => $status, 'delivered_at' => $delivered]);
    }

    private function attempt(int $recipient, int $number, string $result, ?string $code, ?int $actor = null): void
    {
        $this->database->table('finance_delivery_attempts')->insert([
            'finance_recipient_id' => $recipient, 'attempt_number' => $number, 'trigger_kind' => $actor === null ? 'automatic' : 'manual', 'actor_user_id' => $actor,
            'scheduled_at' => '2026-09-30 08:0'.$number.':00', 'started_at' => '2026-09-30 08:0'.$number.':01', 'finished_at' => '2026-09-30 08:0'.$number.':02',
            'result' => $result, 'safe_error_code' => $code,
        ]);
    }

    /**
     * VISA: VIS-000101 v1 replaced by the v2 correction (stale retry_wait child), v2 uncertain, v3..v12 queued changes.
     * Another department: VIS-000202 v1 accepted for its only recipient.
     */
    private function seedDelivery(): void
    {
        $times = ['created_at' => '2026-09-29 08:00:00', 'updated_at' => '2026-09-29 08:00:00'];
        $this->ids['other_department'] = $this->database->table('departments')->insertGetId(['code' => 'TRAVEL', 'name_ar' => 'قسم السفر', 'name_en' => 'Travel department', 'status' => 'active', 'display_order' => 2] + $times);
        $this->ids['country'] = $this->database->table('visa_countries')->insertGetId(['name_ar' => 'دولة', 'name_en' => null, 'normalized_name' => 'دولة', 'status' => 'active', 'display_order' => 1] + $times);
        $this->ids['type'] = $this->database->table('visa_types')->insertGetId(['country_id' => $this->ids['country'], 'name_ar' => 'نوع', 'name_en' => null, 'normalized_name' => 'نوع', 'status' => 'active', 'display_order' => 1] + $times);
        $visa = $this->request('VIS-000101', $this->staff['department'], 12);
        $other = $this->request('VIS-000202', $this->ids['other_department'], 1);

        $this->ids['n1'] = $this->notification($visa, $this->staff['department'], 1, 'request', 'retry_wait', '2026-09-30 08:00:00', ['next_attempt_at' => '2026-09-30 09:30:00']);
        $this->ids['n2'] = $this->notification($visa, $this->staff['department'], 2, 'administrative_correction', 'unknown', '2026-09-30 09:00:00', ['previous_notification_id' => $this->ids['n1']]);
        $this->database->table('finance_notifications')->where('id', $this->ids['n1'])
            ->update(['status' => 'superseded_by_correction', 'superseded_by_id' => $this->ids['n2'], 'next_attempt_at' => null]);
        for ($version = 3; $version <= 12; $version++) {
            $this->ids['n'.$version] = $this->notification($visa, $this->staff['department'], $version, 'approved_change', 'queued', sprintf('2026-09-30 10:%02d:00', $version));
        }
        $this->ids['n_other'] = $this->notification($other, $this->ids['other_department'], 1, 'request', 'delivered', '2026-09-30 11:00:00', ['delivered_at' => '2026-09-30 11:00:05']);

        $stale = $this->recipient($this->ids['n1'], 'stale-retry@example.test', 'retry_wait');
        $this->attempt($stale, 1, 'failed', 'smtp_rejected');
        $accepted = $this->recipient($this->ids['n1'], 'accepted@example.test', 'delivered', '2026-09-30 08:01:02');
        $this->attempt($accepted, 1, 'delivered', null);
        $long = $this->recipient($this->ids['n2'], self::LONG_EMAIL, 'unknown');
        $this->attempt($long, 1, 'failed', 'smtp_unavailable');
        $this->attempt($long, 2, 'unknown', 'smtp_outcome_unknown', $this->staff['id']);
        $this->recipient($this->ids['n2'], '<b>tag@example.test', 'failed_attention');
        $otherRecipient = $this->recipient($this->ids['n_other'], 'other-dept@example.test', 'delivered', '2026-09-30 11:00:05');
        $this->attempt($otherRecipient, 1, 'delivered', null);
    }

    private function ok(string $path): string
    {
        $response = $this->httpRequest($path)->assertOk();
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));

        return $response->getContent();
    }

    private function detailLinks(string $html): array
    {
        preg_match_all('~/(?:staff/finance/delivery|owner/finance-delivery)/([0-9]+)\?~', $html, $matches);

        return array_map('intval', array_values(array_unique($matches[1])));
    }

    private function assertNoFixtureAddress(string $content): void
    {
        foreach (self::FIXTURE_ADDRESSES as $address) {
            $this->assertStringNotContainsString($address, $content);
        }
    }

    private function snapshot(): array
    {
        $rows = [];
        foreach (['finance_notifications', 'finance_recipients', 'finance_delivery_attempts', 'audit_events', 'outbox_events', 'command_attempts'] as $table) {
            $rows[$table] = $this->database->table($table)->get()->map(fn (object $row): array => (array) $row)->all();
        }

        return $rows;
    }

    public function test_head_list_is_scoped_newest_first_with_menu_pagination_and_page_size(): void
    {
        $this->signIn($this->staff['account_code']);
        $this->assertStringContainsString('/staff/finance/delivery?lang=ar', $this->httpRequest('/staff?lang=ar')->getContent());
        $html = $this->ok('/staff/finance/delivery?lang=ar&per_page=10');
        $this->assertSame(range($this->ids['n12'], $this->ids['n3'], -1), $this->detailLinks($html));
        $this->assertStringNotContainsString('VIS-000202', $html);
        $this->assertStringContainsString(e(trans('finance_delivery.accepted_note', [], 'ar')), $html);
        $page2 = $this->ok('/staff/finance/delivery?lang=ar&per_page=10&page=2');
        $this->assertSame([$this->ids['n2'], $this->ids['n1']], $this->detailLinks($page2));
        $this->assertStringContainsString(e(trans('finance_delivery.statuses.superseded_by_correction', [], 'ar')), $page2);
        $this->assertStringContainsString(e(trans('finance_delivery.statuses.unknown', [], 'ar')), $page2);
        // Detail links carry the validated list context, so Back returns to the same page.
        $this->assertStringContainsString('/staff/finance/delivery/'.$this->ids['n2'].'?lang=ar&amp;per_page=10&amp;page=2', $page2);
        $this->assertCount(12, $this->detailLinks($this->ok('/staff/finance/delivery?lang=ar')));
        $this->assertStringContainsString(e(trans('finance_delivery.empty_filtered', [], 'ar')), $this->ok('/staff/finance/delivery?lang=ar&page=99'));
    }

    public function test_search_status_and_event_filters_are_whitelisted_and_wildcards_are_literal(): void
    {
        $this->signIn($this->staff['account_code']);
        $this->assertSame([$this->ids['n2']], $this->detailLinks($this->ok('/staff/finance/delivery?lang=ar&status=unknown')));
        $this->assertSame([$this->ids['n2']], $this->detailLinks($this->ok('/staff/finance/delivery?lang=ar&event=administrative_correction')));
        $this->assertCount(12, $this->detailLinks($this->ok('/staff/finance/delivery?lang=ar&q=vis-000101')));
        $this->assertSame([], $this->detailLinks($this->ok('/staff/finance/delivery?lang=ar&q=VIS-000202')));
        foreach (['%', '_', 'VIS-0001_1', '\\'] as $literal) {
            $html = $this->ok('/staff/finance/delivery?lang=ar&q='.rawurlencode($literal));
            $this->assertSame([], $this->detailLinks($html), $literal);
            $this->assertStringContainsString(e(trans('finance_delivery.empty_filtered', [], 'ar')), $html);
        }
        foreach (['status=sent', 'event=refund', 'per_page=7', 'q='.str_repeat('9', 25), 'q='.rawurlencode('فيزا'), 'status[]=unknown'] as $bad) {
            $html = $this->ok('/staff/finance/delivery?lang=ar&'.$bad);
            $this->assertStringContainsString(e(trans('finance_delivery.invalid_filters', [], 'ar')), $html, $bad);
            $this->assertCount(12, $this->detailLinks($html), $bad);
        }
    }

    public function test_detail_shows_recipients_attempts_and_safe_causes_and_supersession_overrides_stale_retry(): void
    {
        $this->signIn($this->staff['account_code']);
        $html = $this->ok('/staff/finance/delivery/'.$this->ids['n1'].'?lang=ar&status=superseded_by_correction');
        $this->assertStringContainsString(e(trans('finance_delivery.statuses.superseded', [], 'ar')), $html);
        $this->assertStringNotContainsString(e(trans('finance_delivery.statuses.retry_wait', [], 'ar')).'</span>', $html);
        $this->assertStringContainsString('stale-retry@example.test', $html);
        $this->assertStringContainsString(e(trans('finance_delivery.causes.smtp_rejected', [], 'ar')), $html);
        $this->assertStringContainsString(e(trans('finance_delivery.event_ref', ['version' => 2, 'event' => trans('finance_delivery.events.administrative_correction', [], 'ar')], 'ar')), $html);
        $this->assertStringContainsString('/staff/finance/delivery?lang=ar&amp;status=superseded_by_correction&amp;per_page=25', $html);

        $html = $this->ok('/staff/finance/delivery/'.$this->ids['n2'].'?lang=ar');
        $this->assertStringContainsString(self::LONG_EMAIL, $html);
        $this->assertStringContainsString('&lt;b&gt;tag@example.test', $html);
        $this->assertStringNotContainsString('<b>tag@example.test', $html);
        $this->assertStringContainsString(e(trans('finance_delivery.status_help.unknown', [], 'ar')), $html);
        $this->assertStringContainsString(e(trans('finance_delivery.causes.smtp_outcome_unknown', [], 'ar')), $html);
        $this->assertStringContainsString(e(trans('finance_delivery.causes.smtp_unavailable', [], 'ar')), $html);
        $this->assertStringContainsString(e(trans('finance_delivery.triggers.manual', ['name' => 'أ. موظف'], 'ar')), $html);
        $this->assertStringContainsString(e(trans('finance_delivery.event_ref', ['version' => 1, 'event' => trans('finance_delivery.events.request', [], 'ar')], 'ar')), $html);
        foreach (['smtp_outcome_unknown', 'smtp_unavailable', 'smtp_rejected', 'fin-http-secret-key', 'secret_marker', 'payload-should-not-render', 'method="post" action="'.url('/staff/finance')] as $hidden) {
            $this->assertStringNotContainsString($hidden, $html);
        }
        $en = $this->ok('/staff/finance/delivery/'.$this->ids['n2'].'?lang=en');
        $this->assertStringContainsString(e(trans('finance_delivery.status_help.unknown', [], 'en')), $en);
        $this->assertStringContainsString('dir="ltr"', $en);
    }

    public function test_other_department_unknown_and_malformed_ids_are_the_same_404(): void
    {
        $this->signIn($this->staff['account_code']);
        foreach ([(string) $this->ids['n_other'], '999999999', '0', '01', 'abc', '-1', str_repeat('9', 19)] as $id) {
            $response = $this->httpRequest('/staff/finance/delivery/'.$id.'?lang=ar')->assertNotFound();
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $this->assertStringNotContainsString('other-dept@example.test', $response->getContent());
        }
    }

    public function test_employee_and_hr_are_refused_without_any_address(): void
    {
        $hrDepartment = app(Departments::class)->createForOwner($this->session, ['code' => 'HR', 'name_ar' => 'الموارد البشرية', 'name_en' => 'HR', 'display_order' => 3]);
        // Activation requires an active HR leader, so the account is prepared in the inactive department first.
        $hr = $this->member('hr', 'hr@example.test', $hrDepartment);
        app(Departments::class)->activateForOwner($this->session, $hrDepartment, ['reason' => 'تفعيل الموارد البشرية']);
        foreach ([$this->employee['account_code'], $hr['account_code']] as $account) {
            $this->signIn($account);
            $this->assertStringNotContainsString('/staff/finance/delivery', $this->httpRequest('/staff?lang=ar')->getContent());
            foreach (['/staff/finance/delivery?lang=ar', '/staff/finance/delivery/'.$this->ids['n2'].'?lang=ar', '/staff/finance/delivery/'.$this->ids['n_other'].'?lang=ar'] as $path) {
                $response = $this->httpRequest($path)->assertForbidden()->assertSee(trans('finance_delivery.forbidden', [], 'ar'));
                $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
                foreach ([...self::FIXTURE_ADDRESSES, 'VIS-000101', 'VIS-000202'] as $hidden) {
                    $this->assertStringNotContainsString($hidden, $response->getContent());
                }
            }
        }
    }

    public function test_inactive_department_role_change_and_signed_out_requests_never_show_delivery(): void
    {
        $this->signIn($this->staff['account_code']);
        $this->ok('/staff/finance/delivery/'.$this->ids['n2'].'?lang=ar');
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['status' => 'inactive']);
        $response = $this->httpRequest('/staff/finance/delivery/'.$this->ids['n2'].'?lang=ar');
        // The session stays valid (its fingerprint ignores department status); the fresh access check refuses the read.
        $response->assertForbidden()->assertSee(trans('finance_delivery.forbidden', [], 'ar'));
        $this->assertStringNotContainsString('VIS-000101', $response->getContent());
        $this->assertNoFixtureAddress($response->getContent());
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['status' => 'active']);

        $this->signIn($this->staff['account_code']);
        $this->ok('/staff/finance/delivery?lang=ar');
        $this->database->table('users')->where('id', $this->staff['id'])
            ->update(['current_role_id' => $this->database->table('roles')->where('key', 'employee')->value('id')]);
        $this->httpRequest('/staff/finance/delivery/'.$this->ids['n2'].'?lang=ar')->assertRedirect(route('login', ['lang' => 'ar']));

        $this->signOut();
        $this->httpRequest('/staff/finance/delivery?lang=en')->assertRedirect();
        $this->assertNoFixtureAddress($this->httpRequest('/owner/finance-delivery/'.$this->ids['n2'])->getContent());
    }

    public function test_owner_reads_every_department_read_only_in_both_languages(): void
    {
        $this->signOut();
        $this->signInHttp();
        $this->signedIn = 'owner';
        $html = $this->ok('/owner/finance-delivery?lang=ar');
        $this->assertStringContainsString('href="'.e(route('owner.finance-delivery', ['lang' => 'ar'])).'"', $html);
        $this->assertStringContainsString('VIS-000202', $html);
        $this->assertStringContainsString('قسم السفر', $html);
        $this->assertContains($this->ids['n_other'], $this->detailLinks($html));
        $detail = $this->ok('/owner/finance-delivery/'.$this->ids['n_other'].'?lang=en');
        $this->assertStringContainsString('other-dept@example.test', $detail);
        $this->assertStringContainsString('Travel department', $detail);
        $this->assertStringContainsString(e(trans('finance_delivery.status_help.delivered', [], 'en')), $detail);
        $this->assertStringContainsString('/owner/finance-delivery?lang=en&amp;per_page=25', $detail);
        $this->assertStringNotContainsString('/staff/finance', $detail);
        $this->assertStringNotContainsString('/retry', $detail);
        $this->assertSame([$this->ids['n2']], $this->detailLinks($this->ok('/owner/finance-delivery?lang=en&status=unknown')));
        $this->httpRequest('/owner/finance-delivery/999999999?lang=ar')->assertNotFound();
        $this->httpRequest('/staff/finance/delivery?lang=ar')->assertRedirect();
    }

    public function test_recipient_and_attempt_pages_are_independent_and_keep_each_other_in_links(): void
    {
        $id = $this->ids['n3'];
        $this->database->table('finance_notifications')->where('id', $id)->update(['status' => 'retry_wait', 'next_attempt_at' => '2026-09-30 12:00:00']);
        for ($number = 1; $number <= 26; $number++) {
            $this->attempt($this->recipient($id, sprintf('page-%02d@example.test', $number), 'retry_wait'), 1, 'failed', 'smtp_unavailable');
        }
        $this->signIn($this->staff['account_code']);
        $this->assertStringContainsString(e(trans('finance_delivery.accepted_count', ['delivered' => 0, 'total' => 26], 'ar')), $this->ok('/staff/finance/delivery?lang=ar&event=approved_change'));
        $sections = fn (string $html): array => explode('id="finance-delivery-attempts-title"', $html, 2);
        $total = e(trans('visa_request_ui.page_of', ['current' => 1, 'last' => 2, 'total' => 26], 'ar'));

        [$recipients, $attempts] = $sections($this->ok('/staff/finance/delivery/'.$id.'?lang=ar'));
        $this->assertStringContainsString('page-01@example.test', $recipients);
        $this->assertStringContainsString('page-25@example.test', $recipients);
        $this->assertStringNotContainsString('page-26@example.test', $recipients);
        $this->assertStringContainsString($total, $recipients);
        // Attempts are newest first: the 26th recipient's attempt opens page 1 and the first one moves to page 2.
        $this->assertStringContainsString('page-26@example.test', $attempts);
        $this->assertStringNotContainsString('page-01@example.test', $attempts);
        $this->assertStringContainsString($total, $attempts);

        [$recipients, $attempts] = $sections($this->ok('/staff/finance/delivery/'.$id.'?lang=ar&recipient_page=2'));
        $this->assertStringContainsString('page-26@example.test', $recipients);
        $this->assertStringNotContainsString('page-01@example.test', $recipients);
        $this->assertStringContainsString('page-26@example.test', $attempts);
        $this->assertStringContainsString('/staff/finance/delivery/'.$id.'?lang=ar&amp;per_page=25&amp;recipient_page=2&amp;attempt_page=2', $attempts);
        // The paginator appends its own page after the preserved other-page context; parameter order has no meaning.
        $this->assertSame(1, preg_match('~href="([^"]+)" rel="prev"~', $recipients, $previous));
        $url = html_entity_decode($previous[1], ENT_QUOTES, 'UTF-8');
        $this->assertSame('/staff/finance/delivery/'.$id, parse_url($url, PHP_URL_PATH));
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        ksort($query);
        $this->assertSame(['attempt_page' => '1', 'lang' => 'ar', 'per_page' => '25', 'recipient_page' => '1'], $query);

        [, $attempts] = $sections($this->ok('/staff/finance/delivery/'.$id.'?lang=ar&recipient_page=2&attempt_page=2'));
        $this->assertStringContainsString('page-01@example.test', $attempts);
        $this->assertStringNotContainsString('page-26@example.test', $attempts);
    }

    public function test_reads_change_no_business_row_and_a_failed_read_is_a_generic_503(): void
    {
        // Sign-in itself may audit; only the reads between two snapshots must change nothing.
        $this->signIn($this->staff['account_code']);
        $before = $this->snapshot();
        $this->ok('/staff/finance/delivery?lang=ar');
        $this->ok('/staff/finance/delivery/'.$this->ids['n1'].'?lang=ar&recipient_page=2&attempt_page=abc');
        $this->assertSame($before, $this->snapshot());
        $this->signOut();
        $this->signInHttp();
        $this->signedIn = 'owner';
        $before = $this->snapshot();
        $this->ok('/owner/finance-delivery/'.$this->ids['n2'].'?lang=ar');
        $this->assertSame($before, $this->snapshot());

        $armed = true;
        $this->database->beforeExecuting(function (string $query) use (&$armed): void {
            if ($armed && str_contains($query, 'from `finance_notifications` as `n`')) {
                throw new RuntimeException('Injected read failure with stale-retry@example.test');
            }
        });
        foreach (['/owner/finance-delivery?lang=ar', '/owner/finance-delivery/'.$this->ids['n2'].'?lang=en'] as $path) {
            $response = $this->httpRequest($path)->assertStatus(503);
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $this->assertStringNotContainsString('Injected', $response->getContent());
            $this->assertNoFixtureAddress($response->getContent());
        }
        $this->assertSame($before, $this->snapshot());
        $this->signIn($this->staff['account_code']);
        $before = $this->snapshot();
        $response = $this->httpRequest('/staff/finance/delivery/'.$this->ids['n2'].'?lang=ar')->assertStatus(503)->assertSee(trans('finance_delivery.unavailable', [], 'ar'));
        $this->assertStringNotContainsString('Injected', $response->getContent());
        $armed = false;
        foreach (glob($this->sessionDirectory.'/*') as $file) {
            $this->assertStringNotContainsString('Injected', file_get_contents($file));
            $this->assertNoFixtureAddress(file_get_contents($file));
        }
        $this->assertSame($before, $this->snapshot());
    }
}
