<?php

namespace Tests\Feature;

use App\Organization\Departments;
use App\Reservations\TicketPendingUploads;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\Support\StaffSetupTestCase;
use Tests\Unit\TicketPendingUploadsTest;

/**
 * Real MariaDB HTTP head correction through the same ticket form (S-06-U1): prefill, save, replay, validation re-render,
 * logical file changes and refusal for every other role or department. No outer test transaction; test-owned rows are
 * removed newest notice first because a correction notice references the earlier one.
 */
class TicketCorrectionHttpTest extends StaffSetupTestCase
{
    private const TABLES = ['finance_notification_attachments', 'finance_recipients', 'finance_notifications', 'finance_routes', 'reservation_revisions',
        'reservation_attachments', 'ticket_fare_lines', 'air_tickets', 'command_attempts', 'reservation_suppliers'];

    private const PASSENGER = 'مسافر سري';

    private const REASON = 'سبب تصحيح خاص';

    private string $files;

    private int $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TABLES as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->files = sys_get_temp_dir().'/crm-ticket-correct-http-'.bin2hex(random_bytes(8));
        mkdir($this->files.'/in', 0700, true);
        config()->set('filesystems.disks.reservation_attachments.root', $this->files.'/disk');
        Storage::forgetDisk(TicketPendingUploads::DISK);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->statement('SET timestamp = DEFAULT');
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            foreach (self::TABLES as $table) {
                if ($table === 'finance_notifications') {
                    foreach ($this->database->table($table)->orderByDesc('id')->pluck('id') as $id) {
                        $this->database->table($table)->where('id', $id)->delete();
                    }
                } else {
                    $this->database->table($table)->delete();
                }
            }
            $this->database->table('ticket_sequences')->where('id', 1)->update(['next_value' => 1]);
        }
        Storage::forgetDisk(TicketPendingUploads::DISK);
        if (isset($this->files)) {
            (new Filesystem)->deleteDirectory($this->files);
        }
        parent::tearDown();
    }

    private function signIn(string $role, string $code = 'RESERVATIONS'): void
    {
        $this->activeStaff($role);
        if ($role === 'department_head') {
            app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الحجوزات']);
        }
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['code' => $code]);
        foreach (['request', 'approved_change'] as $event) {
            $this->database->table('finance_routes')->insert([
                'department_id' => $this->staff['department'], 'event_type' => $event, 'email_address' => 'finance@example.test',
                'effective_from' => DB::raw('UTC_TIMESTAMP(6) - INTERVAL 1 SECOND'), 'effective_until' => null, 'created_by_user_id' => $this->staff['id'], 'ended_by_user_id' => null,
            ]);
        }
        $this->supplier = (int) $this->database->table('reservation_suppliers')->insertGetId(['name_ar' => 'مورد الطيران', 'name_en' => 'Sky Air', 'normalized_name' => 'مورد الطيران',
            'status' => 'active', 'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $this->enableHttp();
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->staff['account_code'], 'password' => self::PASSWORD])->assertRedirect(route('staff.home', ['lang' => 'ar']));
    }

    private function upload(string $name = 'ticket.png', string $type = 'png'): UploadedFile
    {
        $path = $this->files.'/in/'.bin2hex(random_bytes(8));
        file_put_contents($path, TicketPendingUploadsTest::bytes($type));

        return new UploadedFile($path, $name, null, UPLOAD_ERR_OK, true);
    }

    private function fields(array $overrides = []): array
    {
        return array_replace([
            'operation_type' => 'issued', 'payment_status' => 'cash_payment', 'cash_location' => 'syria', 'cash_method' => 'cash',
            'customer_type' => 'cash_customer', 'customer_name' => 'زبون', 'agent_rep_name' => '', 'passenger_name' => self::PASSENGER, 'pnr' => 'AB12CD',
            'supplier_id' => (string) $this->supplier, 'currency' => 'USD', 'flight_datetime' => '2026-11-01T14:30', 'notes' => '',
            'fare_mode' => 'per_category', 'adult_count' => '2', 'child_count' => '0', 'infant_count' => '0',
            'total_sale_amount' => '', 'total_cost_amount' => '', 'adult_unit_sale_amount' => '100', 'adult_unit_cost_amount' => '80',
            'child_unit_sale_amount' => '', 'child_unit_cost_amount' => '', 'infant_unit_sale_amount' => '', 'infant_unit_cost_amount' => '',
            'refund_to_customer' => '', 'refund_from_supplier' => '',
        ], $overrides);
    }

    /** One ticket created through the real HTTP form; returns its public ID. */
    private function created(): string
    {
        $this->httpRequest('/staff/reservations/tickets?lang=ar', $this->fields(['idempotency_key' => bin2hex(random_bytes(16)), 'attachments' => [$this->upload()]]))->assertStatus(303);

        return $this->database->table('air_tickets')->orderByDesc('id')->value('public_id');
    }

    private function editKey(string $publicId, string $lang = 'ar'): string
    {
        $html = $this->httpRequest('/staff/reservations/tickets/'.$publicId.'/correct?lang='.$lang)->assertOk()->getContent();
        $this->assertSame(1, preg_match('/name="idempotency_key" value="([0-9a-f]{32})"/', $html, $match));

        return $match[1];
    }

    private function correction(string $key, array $overrides = []): array
    {
        return $this->fields(array_replace(['idempotency_key' => $key, 'expected_version' => '1', 'reason' => self::REASON], $overrides));
    }

    private function assertSessionsFreeOf(string ...$values): void
    {
        foreach (glob($this->sessionDirectory.'/*') as $file) {
            foreach ($values as $value) {
                $this->assertStringNotContainsString($value, file_get_contents($file));
            }
        }
    }

    public function test_head_prefilled_form_saves_replays_and_shows_readable_history_in_both_languages(): void
    {
        $this->signIn('department_head');
        $publicId = $this->created();
        $file = $this->database->table('reservation_attachments')->sole();
        foreach (['ar', 'en'] as $lang) {
            $html = $this->httpRequest('/staff/reservations/tickets/'.$publicId.'/correct?lang='.$lang)->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')->getContent();
            foreach (['value="AB12CD"', 'value="2026-11-01T14:30"', 'name="expected_version" value="1"', $publicId, 'name="remove_attachments[]" value="'.$file->id.'"',
                'ticket.png', 'tabler-settings', 'name="reason"', route('staff.reservation-tickets.correct', ['publicId' => $publicId, 'lang' => $lang])] as $text) {
                $this->assertStringContainsString($text, $html, $lang.': '.$text);
            }
            $this->assertStringNotContainsString($file->storage_key, $html);
            $this->assertStringNotContainsString('tabler-edit', $html);
        }

        $key = $this->editKey($publicId, 'en');
        $this->httpRequest('/staff/reservations/tickets/'.$publicId.'/correct?lang=en', $this->correction($key, ['pnr' => 'ZZ99YY', 'currency' => 'AED']))
            ->assertStatus(303)->assertRedirect(route('staff.reservation-tickets.show', ['publicId' => $publicId, 'lang' => 'en']));
        $this->assertSame(['ZZ99YY', 2], [$this->database->table('air_tickets')->value('pnr'), (int) $this->database->table('air_tickets')->value('version')]);
        $this->assertSessionsFreeOf(self::REASON, 'ZZ99YY', self::PASSENGER);

        // The same submission replays to the same version without a second revision.
        $this->httpRequest('/staff/reservations/tickets/'.$publicId.'/correct?lang=en', $this->correction($key, ['pnr' => 'ZZ99YY', 'currency' => 'AED']))->assertStatus(303);
        $this->assertSame(1, $this->database->table('reservation_revisions')->count());

        $detail = $this->httpRequest('/staff/reservations/tickets/'.$publicId.'?lang=en')->assertOk()->getContent();
        foreach ([__('reservation_ticket_ui.history_title', [], 'en'), self::REASON, 'AB12CD', 'ZZ99YY', '>USD<', '>AED<', route('staff.reservation-tickets.edit', ['publicId' => $publicId, 'lang' => 'en'])] as $text) {
            $this->assertStringContainsString($text, $detail, $text);
        }
        foreach (['finance@example.test', 'total_sale_amount', 'supplier_name_snapshot', '{"'] as $raw) {
            $this->assertStringNotContainsString($raw, $detail, $raw);
        }
    }

    public function test_validation_and_stale_rerender_keep_the_attempt_and_explain_files(): void
    {
        $this->signIn('department_head');
        $publicId = $this->created();
        $file = (int) $this->database->table('reservation_attachments')->value('id');
        $key = $this->editKey($publicId);

        $html = $this->httpRequest('/staff/reservations/tickets/'.$publicId.'/correct?lang=ar', $this->correction($key, ['reason' => '', 'pnr' => 'NEW123', 'remove_attachments' => [(string) $file]]))
            ->assertStatus(422)->getContent();
        foreach (['value="NEW123"', 'name="idempotency_key" value="'.$key.'"', 'name="expected_version" value="1"', 'id="ticket-reason-error"', 'id="ticket-error-summary"',
            __('reservation_ticket_ui.files_reselect')] as $text) {
            $this->assertStringContainsString($text, $html, $text);
        }
        $this->assertMatchesRegularExpression('/value="'.$file.'" id="ticket-remove-file-'.$file.'" data-ticket-retained\s+checked/', $html);
        $this->assertSame(0, $this->database->table('reservation_revisions')->count());

        // Unknown fields are refused, never stored.
        $this->httpRequest('/staff/reservations/tickets/'.$publicId.'/correct?lang=ar', $this->correction($key, ['public_id' => 'TKT-2026-999999']))->assertStatus(422);

        $this->httpRequest('/staff/reservations/tickets/'.$publicId.'/correct?lang=ar', $this->correction($key, ['pnr' => 'NEW123']))->assertStatus(303);
        $stale = $this->httpRequest('/staff/reservations/tickets/'.$publicId.'/correct?lang=ar', $this->correction($this->editKey($publicId), ['pnr' => 'OLD999', 'reason' => 'سبب آخر']))
            ->assertStatus(422)->getContent();
        foreach ([__('reservation_ticket.correction_stale'), 'value="OLD999"', 'سبب آخر', 'name="expected_version" value="1"'] as $text) {
            $this->assertStringContainsString($text, $stale, $text);
        }
        $this->assertSame('NEW123', $this->database->table('air_tickets')->value('pnr'));
        $this->assertSessionsFreeOf('OLD999', 'سبب آخر');
    }

    public function test_committed_removal_is_resent_as_attempted_after_a_later_validation_error(): void
    {
        $this->signIn('department_head');
        $publicId = $this->created();
        $old = (int) $this->database->table('reservation_attachments')->value('id');
        $key = $this->editKey($publicId);
        $attempt = $this->correction($key, ['remove_attachments' => [(string) $old], 'attachments' => [$this->upload('new.pdf', 'pdf')]]);
        $this->httpRequest('/staff/reservations/tickets/'.$publicId.'/correct?lang=ar', $attempt)->assertStatus(303);
        $this->assertSame('removed', $this->database->table('reservation_attachments')->where('id', $old)->value('scan_status'));

        // The user retries (outcome unknown to them) with a mistake: the removed ID is no longer a checkbox but is kept as posted.
        $html = $this->httpRequest('/staff/reservations/tickets/'.$publicId.'/correct?lang=ar', ['pnr' => ''] + $attempt)->assertStatus(422)->getContent();
        $this->assertStringContainsString('<input type="hidden" name="remove_attachments[]" value="'.$old.'">', $html);
        $this->assertStringNotContainsString('id="ticket-remove-file-'.$old.'"', $html);
        $this->assertStringContainsString('name="expected_version" value="1"', $html);
        $this->assertStringContainsString('name="idempotency_key" value="'.$key.'"', $html);
        $this->assertSame(1, $this->database->table('reservation_revisions')->count());
    }

    public function test_original_inactive_supplier_stays_selected_and_saves(): void
    {
        $this->signIn('department_head');
        $publicId = $this->created();
        $this->database->table('reservation_suppliers')->where('id', $this->supplier)->update(['status' => 'inactive']);
        $html = $this->httpRequest('/staff/reservations/tickets/'.$publicId.'/correct?lang=ar')->assertOk()->getContent();
        $this->assertStringContainsString('<option value="'.$this->supplier.'" selected>مورد الطيران</option>', $html);
        $this->httpRequest('/staff/reservations/tickets/'.$publicId.'/correct?lang=ar', $this->correction($this->editKey($publicId), ['pnr' => 'ZZ99YY']))->assertStatus(303);
        $this->assertSame([$this->supplier, 'مورد الطيران'], [(int) $this->database->table('air_tickets')->value('supplier_id'), $this->database->table('air_tickets')->value('supplier_name_snapshot')]);
    }

    public function test_file_badges_report_real_scan_state_without_exposing_storage_keys(): void
    {
        $this->signIn('department_head');
        $publicId = $this->created();
        $file = $this->database->table('reservation_attachments')->sole();
        foreach (['available' => 'file_available', 'quarantined' => 'file_quarantined'] as $status => $label) {
            // Test fixture only; there is no application action that marks files clean.
            $this->database->table('reservation_attachments')->where('id', $file->id)->update([
                'scan_status' => $status, 'scanned_at' => DB::raw('UTC_TIMESTAMP(6)'), 'available_at' => DB::raw('UTC_TIMESTAMP(6)'),
            ]);
            $html = $this->httpRequest('/staff/reservations/tickets/'.$publicId.'?lang=en')->assertOk()->getContent();
            $this->assertStringContainsString(__('reservation_ticket_ui.'.$label, [], 'en'), $html);
            $this->assertStringNotContainsString($file->storage_key, $html);
        }
    }

    public function test_employee_creator_cannot_open_or_post_a_correction_and_sees_no_edit_controls(): void
    {
        $this->signIn('employee');
        $publicId = $this->created();
        $this->httpRequest('/staff/reservations/tickets/'.$publicId.'/correct?lang=ar')->assertStatus(403);
        $this->httpRequest('/staff/reservations/tickets/'.$publicId.'/correct?lang=ar', $this->correction(str_repeat('a', 32), ['pnr' => 'ZZ99YY']))->assertStatus(403);
        $detail = $this->httpRequest('/staff/reservations/tickets/'.$publicId.'?lang=ar')->assertOk()->getContent();
        $this->assertStringNotContainsString('/correct', $detail);
        $this->assertStringNotContainsString(__('reservation_ticket_ui.history_title'), $detail);
        $this->assertSame(['AB12CD', 0], [$this->database->table('air_tickets')->value('pnr'), $this->database->table('reservation_revisions')->count()]);
    }

    public function test_authenticated_hr_is_refused(): void
    {
        $this->signIn('hr', 'HR');
        $this->httpRequest('/staff/reservations/tickets/corrections?lang=ar')->assertStatus(403);
        $this->httpRequest('/staff/reservations/tickets/TKT-2026-000001/correct?lang=ar')->assertStatus(403);
        $this->httpRequest('/staff/reservations/tickets/TKT-2026-000001/correct?lang=ar', $this->correction(str_repeat('a', 32)))->assertStatus(403);
    }

    public function test_head_has_an_explicit_ticket_corrections_entry_scoped_to_the_department(): void
    {
        $this->signIn('department_head');
        $publicId = $this->created();
        foreach (['ar', 'en'] as $lang) {
            $list = $this->httpRequest('/staff/reservations/tickets?lang='.$lang)->assertOk()->getContent();
            $this->assertStringContainsString(route('staff.reservation-tickets.corrections', ['lang' => $lang]), $list, $lang);
            $html = $this->httpRequest('/staff/reservations/tickets/corrections?lang='.$lang)->assertOk()->assertHeader('Cache-Control')->getContent();
            foreach ([__('reservation_ticket_ui.corrections_menu', [], $lang), __('reservation_ticket_ui.corrections_help', [], $lang), $publicId,
                route('staff.reservation-tickets.edit', ['publicId' => $publicId, 'lang' => $lang]), 'aria-current="page"'] as $text) {
                $this->assertStringContainsString($text, $html, $lang.': '.$text);
            }
            $this->assertStringNotContainsString(route('staff.reservation-tickets.create', ['lang' => $lang]), $html, $lang);
        }
        // No Owner navigation entry exists; the Owner keeps only its accepted exceptional routes.
        $this->assertFalse(Route::has('owner.reservation-tickets.corrections'));

        $other = app(Departments::class)->createForOwner($this->session, ['code' => 'OTHER', 'name_ar' => 'قسم آخر', 'name_en' => 'Other department', 'display_order' => 2]);
        $this->database->table('air_tickets')->where('public_id', $publicId)->update(['department_id' => $other]);
        $this->assertStringNotContainsString($publicId, $this->httpRequest('/staff/reservations/tickets/corrections?lang=ar')->assertOk()->getContent());
        $this->assertSame(0, $this->database->table('reservation_revisions')->count());
    }

    public function test_employee_gets_no_corrections_entry_and_the_direct_url_is_refused(): void
    {
        $this->signIn('employee');
        $publicId = $this->created();
        $list = $this->httpRequest('/staff/reservations/tickets?lang=ar')->assertOk()->getContent();
        $this->assertStringNotContainsString('/staff/reservations/tickets/corrections', $list);
        $this->assertStringNotContainsString(__('reservation_ticket_ui.corrections_menu'), $list);
        $denied = $this->httpRequest('/staff/reservations/tickets/corrections?lang=ar')->assertStatus(403)->getContent();
        $this->assertStringNotContainsString($publicId, $denied);
    }

    public function test_another_department_head_gets_no_corrections_entry_and_the_direct_url_is_refused(): void
    {
        $this->signIn('department_head', 'VISA');
        $html = $this->httpRequest('/staff/reservations/tickets/corrections?lang=ar')->assertStatus(403)->getContent();
        $this->assertStringNotContainsString('/staff/reservations/tickets/corrections', $html);
        $this->assertStringNotContainsString(__('reservation_ticket_ui.corrections_menu'), $html);
        $this->httpRequest('/staff/reservations/tickets/TKT-2026-000001/correct?lang=ar')->assertStatus(403);
    }

    public function test_head_of_reservations_cannot_correct_a_ticket_of_an_explicit_other_department(): void
    {
        $this->signIn('department_head');
        $publicId = $this->created();
        $other = app(Departments::class)->createForOwner($this->session, ['code' => 'OTHER', 'name_ar' => 'قسم آخر', 'name_en' => 'Other department', 'display_order' => 2]);
        $this->database->table('air_tickets')->where('public_id', $publicId)->update(['department_id' => $other]);
        $this->httpRequest('/staff/reservations/tickets/'.$publicId.'/correct?lang=ar')->assertNotFound();
        $this->httpRequest('/staff/reservations/tickets/'.$publicId.'/correct?lang=ar', $this->correction(str_repeat('a', 32), ['pnr' => 'ZZ99YY']))->assertNotFound();
        $this->assertSame(['AB12CD', 0], [$this->database->table('air_tickets')->value('pnr'), $this->database->table('reservation_revisions')->count()]);
    }
}
