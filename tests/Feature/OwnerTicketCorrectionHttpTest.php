<?php

namespace Tests\Feature;

use App\Reservations\TicketPendingUploads;
use Carbon\CarbonImmutable;
use DOMDocument;
use DOMXPath;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\StaffSetupTestCase;
use Tests\Unit\TicketPendingUploadsTest;

/**
 * Real MariaDB HTTP Owner exceptional ticket correction (S-06-O1): Owner navigation, list, detail and the same correction
 * form through the real Owner session and the Owner routes only; CSRF, validation, replay and refusal for staff sessions,
 * escalation attempts and an expired Owner session. Test-owned rows are removed newest notice first.
 */
class OwnerTicketCorrectionHttpTest extends StaffSetupTestCase
{
    private const TABLES = ['finance_notification_attachments', 'finance_recipients', 'finance_notifications', 'finance_routes', 'reservation_revisions',
        'reservation_attachments', 'ticket_fare_lines', 'air_tickets', 'command_attempts', 'reservation_suppliers'];

    private const PASSENGER = 'مسافر سري';

    private const REASON = 'سبب استثنائي خاص';

    private string $files;

    private int $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TABLES as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->files = sys_get_temp_dir().'/crm-owner-ticket-http-'.bin2hex(random_bytes(8));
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

    /** The RESERVATIONS employee signs in over HTTP and creates one ticket through the real form; returns its public ID. */
    private function employeeTicket(): string
    {
        $this->activeStaff('employee');
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['code' => 'RESERVATIONS']);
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
        $path = $this->files.'/in/'.bin2hex(random_bytes(8));
        file_put_contents($path, TicketPendingUploadsTest::bytes('png'));
        $this->httpRequest('/staff/reservations/tickets?lang=ar', $this->fields(['idempotency_key' => bin2hex(random_bytes(16)),
            'attachments' => [new UploadedFile($path, 'ticket.png', null, UPLOAD_ERR_OK, true)]]))->assertStatus(303);

        return $this->database->table('air_tickets')->orderByDesc('id')->value('public_id');
    }

    private function asOwner(): void
    {
        $this->httpRequest('/staff/logout', []);
        $this->signInHttp();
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

    private function correction(string $key, array $overrides = []): array
    {
        return $this->fields(array_replace(['idempotency_key' => $key, 'expected_version' => '1', 'reason' => self::REASON], $overrides));
    }

    private function editKey(string $publicId, string $lang = 'ar'): string
    {
        $html = $this->httpRequest('/owner/reservations/tickets/'.$publicId.'/correct?lang='.$lang)->assertOk()->getContent();
        $this->assertSame(1, preg_match('/name="idempotency_key" value="([0-9a-f]{32})"/', $html, $match));

        return $match[1];
    }

    private function written(): array
    {
        return [(int) $this->database->table('air_tickets')->value('version'), $this->database->table('reservation_revisions')->count(),
            $this->database->table('command_attempts')->count(), $this->database->table('finance_notifications')->count()];
    }

    public function test_owner_navigates_reads_and_corrects_through_the_owner_shell_in_both_languages(): void
    {
        $publicId = $this->employeeTicket();
        $this->asOwner();
        foreach (['ar', 'en'] as $lang) {
            $list = route('owner.reservation-tickets.index', ['lang' => $lang]);
            $this->assertStringContainsString(e($list), $this->httpRequest('/owner/workspace/reservations?lang='.$lang)->assertOk()->getContent());
            $html = $this->httpRequest('/owner/reservations/tickets?lang='.$lang)->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')->getContent();
            $dom = new DOMDocument;
            @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);
            $search = (new DOMXPath($dom))->query('//header//form[contains(@class,"workspace-request-search")]');
            $this->assertSame(1, $search->length);
            $this->assertSame(route('owner.reservation-tickets.index'), $search->item(0)->getAttribute('action'));
            foreach ([$publicId, __('reservation_ticket_ui.list_help_owner', [], $lang), e(route('owner.reservation-tickets.show', ['publicId' => $publicId, 'lang' => $lang]))] as $text) {
                $this->assertStringContainsString($text, $html, $lang.': '.$text);
            }
            $this->assertStringNotContainsString(route('staff.reservation-tickets.create'), $html);
            $detail = $this->httpRequest('/owner/reservations/tickets/'.$publicId.'?lang='.$lang)->assertOk()->getContent();
            $this->assertStringContainsString(e(route('owner.reservation-tickets.edit', ['publicId' => $publicId, 'lang' => $lang])), $detail);
            $this->assertStringContainsString(__('reservation_ticket_ui.owner_correct_link', [], $lang), $detail);
            $form = $this->httpRequest('/owner/reservations/tickets/'.$publicId.'/correct?lang='.$lang)->assertOk()->getContent();
            foreach (['data-owner-exception', e(__('reservation_ticket_ui.owner_exception', [], $lang)), 'name="reason"', 'name="expected_version" value="1"',
                e(route('owner.reservation-tickets.correct', ['publicId' => $publicId, 'lang' => $lang])), e(route('owner.reservation-tickets.options', ['lang' => $lang]))] as $text) {
                $this->assertStringContainsString($text, $form, $lang.': '.$text);
            }
            $this->assertStringNotContainsString(route('staff.reservation-suppliers.index'), $form);
            $this->assertStringNotContainsString('/staff/reservations', $form);
        }
        $this->httpRequest('/owner/reservations/tickets/options?lang=en')->assertOk()->assertJsonPath('total', 1);
        $this->httpRequest('/owner/reservations/tickets?q=AB12CD&lang=en')->assertOk()->assertSee($publicId);
        $this->httpRequest('/owner/reservations/tickets?q=not-a-ticket&lang=en')->assertOk()->assertDontSee($publicId);

        $key = $this->editKey($publicId, 'en');
        $before = $this->written();
        $this->httpRequest('/owner/reservations/tickets/'.$publicId.'/correct?lang=en', $this->correction($key, ['pnr' => 'ZZ99YY', '_token' => 'wrong-token']))->assertStatus(419);
        $this->httpRequest('/owner/reservations/tickets/'.$publicId.'/correct?lang=en', $this->correction($key, ['pnr' => 'ZZ99YY', 'reason' => '']))->assertStatus(422);
        $this->assertSame($before, $this->written());

        $this->httpRequest('/owner/reservations/tickets/'.$publicId.'/correct?lang=en', $this->correction($key, ['pnr' => 'ZZ99YY']))
            ->assertStatus(303)->assertRedirect(route('owner.reservation-tickets.show', ['publicId' => $publicId, 'lang' => 'en']));
        $this->httpRequest('/owner/reservations/tickets/'.$publicId.'/correct?lang=en', $this->correction($key, ['pnr' => 'ZZ99YY']))->assertStatus(303);
        $this->assertSame([2, 1], array_slice($this->written(), 0, 2));
        $this->httpRequest('/owner/reservations/tickets/'.$publicId.'/correct?lang=en', $this->correction($key, ['pnr' => 'OTHER1']))->assertStatus(422);
        $this->httpRequest('/owner/reservations/tickets/'.$publicId.'/correct?lang=en', $this->correction($this->editKey($publicId, 'en'), ['pnr' => 'QQ11WW']))
            ->assertStatus(422)->assertSee(__('reservation_ticket.correction_stale', [], 'en'));
        $this->assertSame([2, 1], array_slice($this->written(), 0, 2));
        $owner = (int) $this->database->table('owner_bootstrap')->where('id', 1)->value('owner_user_id');
        $this->assertSame($owner, (int) $this->database->table('reservation_revisions')->value('actor_user_id'));
        $this->assertSame($this->staff['id'], (int) $this->database->table('air_tickets')->value('creator_user_id'));
        $this->assertSame($this->staff['department'], (int) $this->database->table('air_tickets')->value('department_id'));

        $detail = $this->httpRequest('/owner/reservations/tickets/'.$publicId.'?lang=en')->assertOk()->getContent();
        foreach ([__('reservation_ticket_ui.history_title', [], 'en'), self::REASON, 'AB12CD', 'ZZ99YY'] as $text) {
            $this->assertStringContainsString($text, $detail, $text);
        }
        $this->assertStringNotContainsString('finance@example.test', $detail);
        foreach (glob($this->sessionDirectory.'/*') as $file) {
            foreach ([self::REASON, 'ZZ99YY', self::PASSENGER] as $value) {
                $this->assertStringNotContainsString($value, file_get_contents($file));
            }
        }

        // No Owner create or supplier route exists; the staff ones refuse the Owner session.
        $this->httpRequest('/owner/reservations/tickets/create')->assertNotFound();
        $this->httpRequest('/owner/reservations/tickets', $this->fields(['idempotency_key' => bin2hex(random_bytes(16))]))->assertStatus(405);
        // Unmatched routes do not start the session; reload a real Owner page before the next CSRF-protected request.
        $this->httpRequest('/owner/reservations/tickets?lang=ar')->assertOk();
        $this->httpRequest('/staff/reservations/tickets?lang=ar', $this->fields(['idempotency_key' => bin2hex(random_bytes(16))]))->assertRedirect(route('login', ['lang' => 'ar']));
        $this->httpRequest('/staff/reservations/suppliers?lang=ar', ['name_ar' => 'مورد الأونر'])->assertRedirect(route('login', ['lang' => 'ar']));
        $this->assertSame([1, 1], [$this->database->table('air_tickets')->count(), $this->database->table('reservation_suppliers')->count()]);
    }

    public function test_staff_session_cannot_use_owner_routes_or_escalate_with_an_owner_flag(): void
    {
        $publicId = $this->employeeTicket();
        $before = $this->written();
        $this->httpRequest('/owner/reservations/tickets?lang=ar')->assertRedirect(route('login', ['lang' => 'ar']));
        $this->httpRequest('/owner/reservations/tickets/'.$publicId.'/correct?lang=ar', $this->correction(bin2hex(random_bytes(16)), ['pnr' => 'ZZ99YY']))
            ->assertRedirect(route('login', ['lang' => 'ar']));
        $this->assertSame($before, $this->written());

        // The staff session still works, and no request field turns the head/employee route into the Owner path.
        $this->httpRequest('/staff/reservations/tickets?lang=ar')->assertOk();
        foreach (['asOwner' => '1', 'as_owner' => 'true', 'role' => 'owner'] as $field => $value) {
            $this->httpRequest('/staff/reservations/tickets/'.$publicId.'/correct?lang=ar&'.$field.'='.$value,
                $this->correction(bin2hex(random_bytes(16)), ['pnr' => 'ZZ99YY', $field => $value]))->assertForbidden();
        }
        $this->assertSame($before, $this->written());
    }

    public function test_authenticated_hr_session_gets_no_owner_ticket_access(): void
    {
        $this->activeStaff('hr');
        $this->enableHttp();
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->staff['account_code'], 'password' => self::PASSWORD])->assertRedirect(route('staff.home', ['lang' => 'ar']));
        $this->httpRequest('/owner/reservations/tickets?lang=ar')->assertRedirect(route('login', ['lang' => 'ar']));
        $this->httpRequest('/owner/reservations/tickets/options?lang=ar')->assertRedirect(route('login', ['lang' => 'ar']));
        $this->httpRequest('/owner/reservations/tickets/TKT-2026-000001/correct?lang=ar', ['reason' => 'x'])->assertRedirect(route('login', ['lang' => 'ar']));
        $this->assertSame(0, $this->database->table('command_attempts')->count());
    }

    public function test_expired_owner_session_is_refused_without_writing(): void
    {
        $publicId = $this->employeeTicket();
        $this->asOwner();
        $ownerId = (int) $this->database->table('owner_bootstrap')->where('id', 1)->value('owner_user_id');
        $expiredAt = CarbonImmutable::parse($this->database->table('user_sessions')->where('user_id', $ownerId)->max('idle_expires_at'), 'UTC')->getTimestamp() + 1;
        $this->clock($expiredAt);
        $before = $this->written();
        $this->httpRequest('/owner/reservations/tickets/'.$publicId.'?lang=en')->assertRedirect(route('login', ['lang' => 'en']));
        $this->httpRequest('/owner/reservations/tickets/'.$publicId.'/correct?lang=en', $this->correction(bin2hex(random_bytes(16)), ['pnr' => 'ZZ99YY']))
            ->assertRedirect(route('login', ['lang' => 'en']));
        $this->assertSame($before, $this->written());
    }
}
