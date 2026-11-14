<?php

namespace Tests\Feature;

use App\Finance\FinanceRoutes;
use App\Identity\StaffActivation;
use App\Identity\StaffFirstLogin;
use App\Identity\StaffLogin;
use App\Organization\Departments;
use App\Organization\StaffAccountCreation;
use App\Visa\VisaAdministrativeCorrection;
use App\Visa\VisaFinanceReport;
use App\Visa\VisaPendingUploads;
use App\Visa\VisaRequestCreation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Tests\Support\LegacyVisaInitialApproval;
use Tests\Support\StaffSetupTestCase;
use Tests\Unit\VisaRequestInputTest;

/**
 * S15-VISA-FIN VR2-A on real MariaDB: the report reads the frozen notices written by the real create, legacy initial approval
 * and administrative correction services. Only notice times are moved (fixture) so the month rules can be checked against
 * fixed instants; delivery outcomes are fixture rows because no SMTP runs here.
 */
#[RequiresPhpExtension('intl')]
#[RequiresPhpExtension('fileinfo')]
class VisaFinanceReportTest extends StaffSetupTestCase
{
    use LegacyVisaInitialApproval;

    private const TABLES = [
        'user_notifications', 'notification_events', 'finance_manual_retries', 'finance_delivery_attempts', 'finance_recipients', 'finance_notification_attachments', 'finance_notifications', 'finance_routes',
        'visa_active_review_guards', 'visa_review_fields', 'visa_entry_correction_rounds', 'visa_change_proposals', 'visa_change_requests',
        'visa_state_transitions', 'command_attempts', 'visa_request_versions', 'visa_attachments', 'visa_travelers', 'visa_requests',
        'visa_services', 'visa_types', 'visa_suppliers', 'visa_countries',
    ];

    private string $files;

    private array $catalog = [];

    private array $employee;

    private array $headB;

    private int $keys = 0;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TABLES as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->files = sys_get_temp_dir().'/crm-visa-report-'.bin2hex(random_bytes(8));
        mkdir($this->files.'/in', 0700, true);
        config()->set('filesystems.disks.visa_attachments.root', $this->files.'/disk');
        Storage::forgetDisk(VisaPendingUploads::DISK);
        Mail::fake();
        $this->activeStaff('department_head');
        app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الفيزا']);
        $this->employee = $this->member('employee', 'employee@example.test');
        $this->headB = $this->member('department_head', 'second-head@example.test');
        $times = ['created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')];
        $item = fn (string $ar, ?string $en, array $extra = []) => ['name_ar' => $ar, 'name_en' => $en, 'normalized_name' => $ar, 'status' => 'active', 'display_order' => 1] + $extra + $times;
        $this->catalog['country'] = $this->database->table('visa_countries')->insertGetId($item('الأردن', 'Jordan'));
        $this->catalog['type'] = $this->database->table('visa_types')->insertGetId($item('سياحية', 'Tourist', ['country_id' => $this->catalog['country']]));
        $this->catalog['supplier'] = $this->database->table('visa_suppliers')->insertGetId($item('مورد معتمد', 'Supplier'));
        foreach (['request', 'administrative_correction'] as $event) {
            app(FinanceRoutes::class)->add($this->headB['session'], $this->key(), ['event_type' => $event, 'email' => $event.'@example.test']);
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $this->database->table('finance_notifications')->update(['previous_notification_id' => null]);
            $this->database->table('finance_notifications')->whereNotNull('superseded_by_id')->update(['superseded_by_id' => null, 'status' => 'failed_attention']);
            foreach (self::TABLES as $table) {
                $this->database->table($table)->delete();
            }
            $this->database->table('visa_request_sequences')->where('id', 1)->update(['next_value' => 1]);
        }
        Storage::forgetDisk(VisaPendingUploads::DISK);
        if (isset($this->files)) {
            (new Filesystem)->deleteDirectory($this->files);
        }
        parent::tearDown();
    }

    private function member(string $role, string $email): array
    {
        $handoff = app(StaffAccountCreation::class)->createForOwner($this->session, [
            'display_name_ar' => 'عضو', 'display_name_en' => 'Member', 'recovery_email' => $email,
            'department_id' => $this->staff['department'], 'role' => $role, 'preferred_locale' => 'ar',
        ]);
        $id = (int) $this->database->table('users')->where('account_code', $handoff['account_code'])->value('id');
        $session = $this->store();
        app(StaffFirstLogin::class)->start($session, $handoff['account_code'], $handoff['temporary_password']);
        app(StaffFirstLogin::class)->changePassword($session, $handoff['temporary_password'], self::PASSWORD);
        $this->database->table('users')->where('id', $id)->update(['recovery_email_verified_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        app(StaffFirstLogin::class)->start($session, $handoff['account_code'], self::PASSWORD);
        app(StaffActivation::class)->activate($session);
        $this->assertSame('authenticated', app(StaffLogin::class)->start($session, $handoff['account_code'], self::PASSWORD, $this->device()));

        return ['id' => $id, 'session' => $session];
    }

    private function key(): string
    {
        return 'report-key-'.str_pad((string) ++$this->keys, 8, '0', STR_PAD_LEFT);
    }

    /** A real October submission, ready by the scanner fixture and initially approved by head B: its request notice is the first row. */
    private function approved(string $sale = '100.5'): string
    {
        $uploads = [];
        foreach (['passport.png' => 'png', 'form.pdf' => 'pdf'] as $name => $type) {
            $path = $this->files.'/in/'.bin2hex(random_bytes(8));
            file_put_contents($path, VisaPendingUploadsTest::bytes($type));
            $uploads[] = new UploadedFile($path, $name, null, UPLOAD_ERR_OK, true);
        }
        $publicId = app(VisaRequestCreation::class)->create($this->employee['session'], $this->key(), VisaRequestInputTest::valid([
            'country_id' => (string) $this->catalog['country'], 'visa_type_id' => (string) $this->catalog['type'],
            'supplier_id' => (string) $this->catalog['supplier'], 'passports' => ['n1234567'], 'sale_amount' => $sale, 'submission_date' => '2026-10-18',
        ]), $uploads)['public_id'];
        $id = (int) $this->database->table('visa_requests')->where('public_id', $publicId)->value('id');
        $this->database->table('visa_requests')->where('id', $id)->update(['preparation_status' => 'ready']);
        $this->database->table('visa_attachments')->where('visa_request_id', $id)
            ->update(['scan_status' => 'available', 'scanned_at' => DB::raw('UTC_TIMESTAMP(6)'), 'available_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $this->legacyInitialApproval($this->headB['session'], $publicId, $this->key(), 1);

        return $publicId;
    }

    private function latest(string $publicId): object
    {
        return $this->database->table('finance_notifications as n')->join('visa_requests as r', 'r.id', '=', 'n.visa_request_id')
            ->where('r.public_id', $publicId)->orderByDesc('n.record_version')->orderByDesc('n.id')->first(['n.*']);
    }

    /** Fixture: the notice happened at $utc and was delivered, so a later correction may follow it. */
    private function at(int $notice, string $utc): void
    {
        $this->database->table('finance_notifications')->where('id', $notice)->update(['created_at' => $utc, 'next_attempt_at' => null, 'status' => 'delivered', 'delivered_at' => $utc]);
        $this->database->table('finance_recipients')->where('finance_notification_id', $notice)->update(['delivery_status' => 'delivered', 'delivered_at' => $utc]);
    }

    private function correct(string $publicId, array $values, array $extra = []): int
    {
        $request = $this->database->table('visa_requests')->where('public_id', $publicId)->first();
        app(VisaAdministrativeCorrection::class)->head($this->headB['session'], $publicId, $this->key(), array_replace([
            'expected_version' => (int) $request->current_version, 'expected_notification_id' => (int) $this->latest($publicId)->id,
            'reason' => 'تصحيح مالي', 'values' => $values,
        ], $extra));

        return (int) $this->latest($publicId)->id;
    }

    private function headReport(array $query): array
    {
        return app(VisaFinanceReport::class)->forHead($this->headB['session'], VisaFinanceReport::filters($query, 'head'));
    }

    private function ownerReport(array $query): array
    {
        return app(VisaFinanceReport::class)->forOwner($this->session, VisaFinanceReport::filters($query, 'owner'));
    }

    private function summary(array $report): array
    {
        return array_map(fn (array $line): array => [$line['notice_id'], $line['kind'], $line['part'], $line['currency'], $line['sale'], $line['refund_to'], $line['refund_from']],
            $report['lines']->items());
    }

    public function test_months_follow_approval_time_and_later_corrections_are_deltas_with_currency_reversal(): void
    {
        $publicId = $this->approved();
        $first = (int) $this->latest($publicId)->id;
        // Submitted 2026-10-18, approved 2026-10-31 22:30 UTC = 1 November 01:30 in Damascus: a November event.
        $this->at($first, '2026-10-31 22:30:00.000000');
        $currency = $this->correct($publicId, ['currency_code' => 'AED'], ['currency_only_confirmed' => true]);
        $this->at($currency, '2026-12-03 10:00:00.000000');
        $refund = $this->correct($publicId, ['status' => 'rejected', 'refund_to_customer' => '20', 'refund_from_supplier' => '25.125']);
        $this->at($refund, '2026-12-20 10:00:00.000000');

        $this->assertSame([], $this->summary($this->headReport(['month' => '2026-10'])), 'Submission month is not the recognition month.');
        $november = $this->headReport(['month' => '2026-11']);
        $this->assertSame([[$first, 'first', 'entry', 'USD', '100.500', null, null]], $this->summary($november));
        $this->assertSame(['USD'], array_keys($november['totals']));

        $december = $this->headReport(['month' => '2026-12']);
        $this->assertSame([
            [$currency, 'correction', 'reversal', 'USD', '-100.500', null, null],
            [$currency, 'correction', 'moved', 'AED', '100.500', null, null],
            [$refund, 'correction', 'delta', 'AED', '0.000', '20.000', '25.125'],
        ], $this->summary($december));
        $this->assertSame(['id' => $first, 'at' => '2026-10-31 22:30:00.000000'], $december['lines']->items()[2]['original']);
        $this->assertSame(['-100.500', '100.500', '20.000', '5.125'],
            [$december['totals']['USD']['sale'], $december['totals']['AED']['sale'], $december['totals']['AED']['refund_to'], $december['totals']['AED']['refund_result']]);

        // The frozen notices are the source: a later change of the mutable request row rewrites no month.
        $this->database->table('visa_requests')->where('public_id', $publicId)->update(['sale_amount' => '999.000']);
        $this->assertSame($this->summary($november), $this->summary($this->headReport(['month' => '2026-11'])));
        $currencyOnly = $this->headReport(['month' => '2026-12', 'currency' => 'USD']);
        $this->assertSame(['USD'], array_keys($currencyOnly['totals']));
        $this->assertSame(1, $currencyOnly['lines']->total());
    }

    public function test_a_rejection_without_refund_amounts_stays_unknown_and_pagination_counts_every_line(): void
    {
        $publicId = $this->approved();
        $first = (int) $this->latest($publicId)->id;
        $this->at($first, '2026-11-02 10:00:00.000000');
        // A rejection frozen before the refund pair existed: its payload has no refund keys at all.
        $legacy = $this->correct($publicId, ['currency_code' => 'AED'], ['currency_only_confirmed' => true]);
        $this->database->table('finance_notifications')->where('id', $legacy)->update(['payload_snapshot' => DB::raw(
            "JSON_REMOVE(JSON_SET(payload_snapshot, '$.record.status', 'rejected'), '$.record.refund_to_customer', '$.record.refund_from_supplier')")]);
        $this->at($legacy, '2026-11-03 10:00:00.000000');

        $report = $this->headReport(['month' => '2026-11', 'per_page' => '25']);
        $this->assertSame(3, $report['lines']->total(), 'The currency change is two lines.');
        $moved = $report['lines']->items()[2];
        $this->assertSame(['moved', 'unknown', 'unknown', 'unknown'], [$moved['part'], $moved['refund_to'], $moved['refund_from'], $moved['refund_result']]);
        $this->assertNull($report['totals']['AED']['refund_to']);
        $this->assertSame(1, $report['totals']['AED']['unknown']['refund_to']);
        $page = $this->headReport(['month' => '2026-11', 'page' => '2']);
        $this->assertSame([0, 3, 1], [count($page['lines']->items()), $page['lines']->total(), $page['lines']->lastPage()]);
    }

    public function test_head_reads_only_their_department_owner_reads_the_company_and_employees_are_refused(): void
    {
        $own = $this->approved();
        $other = $this->approved('50');
        $this->at((int) $this->latest($own)->id, '2026-11-02 10:00:00.000000');
        $this->at((int) $this->latest($other)->id, '2026-11-02 11:00:00.000000');
        // Fixture: the second notice's frozen department snapshot belongs to another department.
        $elsewhere = app(Departments::class)->createForOwner($this->session, ['code' => 'RESERVATIONS', 'name_ar' => 'الحجوزات', 'name_en' => 'Reservations', 'display_order' => 2]);
        $this->database->table('finance_notifications')->where('id', $this->latest($other)->id)->update(['department_id' => $elsewhere]);

        $this->assertSame([$own], array_column($this->headReport(['month' => '2026-11'])['lines']->items(), 'public_id'));
        $company = $this->ownerReport(['month' => '2026-11']);
        $this->assertSame([$own, $other], array_column($company['lines']->items(), 'public_id'));
        $this->assertSame(2, $company['departments']->count());
        $this->assertSame([$other], array_column($this->ownerReport(['month' => '2026-11', 'department' => (string) $elsewhere])['lines']->items(), 'public_id'));
        $this->assertSame(['100.500', '50.000'], [$company['lines']->items()[0]['sale'], $company['lines']->items()[1]['sale']]);
        $this->assertSame('150.500', $company['totals']['USD']['sale']);

        $this->expectException(AuthorizationException::class);
        app(VisaFinanceReport::class)->forHead($this->employee['session'], VisaFinanceReport::filters([], 'head'));
    }

    public function test_owner_http_page_renders_the_report_read_only(): void
    {
        $publicId = $this->approved();
        $this->at((int) $this->latest($publicId)->id, '2026-11-02 10:00:00.000000');
        $this->signInHttp();
        $response = $this->httpRequest('/owner/visa/finance-report?lang=en&month=2026-11')->assertOk()->assertSee($publicId)
            ->assertSee(__('visa_finance_report.title', [], 'en'))->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringNotContainsString('method="post" action="'.route('owner.visa-finance-report.index'), $response->getContent());
        $this->httpRequest('/owner/visa/finance-report?lang=en&month=2026-10')->assertOk()->assertSee(__('visa_finance_report.empty', [], 'en'));
    }

    public function test_exports_hold_every_matching_page_line_from_the_frozen_notices_within_the_reader_scope(): void
    {
        $first = $this->approved();
        $second = $this->approved('50');
        $this->at((int) $this->latest($first)->id, '2026-11-02 10:00:00.000000');
        $this->at((int) $this->latest($second)->id, '2026-11-02 11:00:00.000000');
        $moved = $this->correct($first, ['currency_code' => 'AED'], ['currency_only_confirmed' => true]);
        $this->at($moved, '2026-11-20 10:00:00.000000');
        $query = ['month' => '2026-11', 'per_page' => '25', 'page' => '2'];
        $export = app(VisaFinanceReport::class)->exportForHead($this->headB['session'], VisaFinanceReport::filters($query, 'head'));
        $page = $this->headReport(['month' => '2026-11']);

        // Pagination never limits an export: page 2 of the screen is empty, the export still holds all four lines.
        $this->assertSame([], $this->headReport($query)['lines']->items());
        $this->assertSame(array_column($page['lines']->items(), 'notice_id'), array_column($export['lines'], 'notice_id'));
        $this->assertSame(array_column($page['lines']->items(), 'part'), array_column($export['lines'], 'part'));
        $this->assertSame($page['totals'], $export['totals']);
        $this->assertSame(['USD', 'AED'], array_keys($export['totals']));
        $this->assertSame((int) $this->staff['department'], (int) $export['scope']->id);
        $this->assertSame(['AED'], array_keys(app(VisaFinanceReport::class)->exportForHead($this->headB['session'], VisaFinanceReport::filters(['month' => '2026-11', 'currency' => 'AED'], 'head'))['totals']));

        // The frozen notices stay the source after the mutable request row changes.
        $this->database->table('visa_requests')->where('public_id', $first)->update(['sale_amount' => '999.000', 'currency_code' => 'IQD']);
        $again = app(VisaFinanceReport::class)->exportForHead($this->headB['session'], VisaFinanceReport::filters($query, 'head'));
        $this->assertSame($export['totals'], $again['totals']);

        // Another department's notice is outside the head's export and inside the Owner's.
        $elsewhere = app(Departments::class)->createForOwner($this->session, ['code' => 'RESERVATIONS', 'name_ar' => 'الحجوزات', 'name_en' => 'Reservations', 'display_order' => 2]);
        $this->database->table('finance_notifications')->where('id', $this->latest($second)->id)->update(['department_id' => $elsewhere]);
        $this->assertNotContains($second, array_column(app(VisaFinanceReport::class)->exportForHead($this->headB['session'], VisaFinanceReport::filters($query, 'head'))['lines'], 'public_id'));
        $owner = app(VisaFinanceReport::class)->exportForOwner($this->session, VisaFinanceReport::filters(['month' => '2026-11'], 'owner'));
        $this->assertContains($second, array_column($owner['lines'], 'public_id'));
        $this->assertNull($owner['scope']);

        $this->expectException(AuthorizationException::class);
        app(VisaFinanceReport::class)->exportForHead($this->employee['session'], VisaFinanceReport::filters([], 'head'));
    }

    #[RequiresPhpExtension('zip')]
    public function test_owner_http_export_is_a_private_attachment_and_bad_filters_or_formats_are_refused(): void
    {
        $publicId = $this->approved();
        $this->at((int) $this->latest($publicId)->id, '2026-11-02 10:00:00.000000');
        $this->signInHttp();
        $response = $this->httpRequest('/owner/visa/finance-report/export/xlsx?lang=en&month=2026-11')->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
            ->assertHeader('Content-Disposition', 'attachment; filename="visa-finance-report-2026-11-01-2026-11-30.xlsx"')
            ->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringStartsWith('PK', $response->getContent());
        $this->httpRequest('/owner/visa/finance-report/export/xlsx?lang=en&month=2026-11&currency=EUR')
            ->assertRedirect(route('owner.visa-finance-report.index', ['lang' => 'en', 'month' => '2026-11', 'currency' => 'EUR']));
        $this->httpRequest('/owner/visa/finance-report/export/csv?lang=en')->assertNotFound();
        $this->httpRequest('/owner/visa/finance-report?lang=en&month=2026-11')->assertOk()
            ->assertSee(route('owner.visa-finance-report.export', ['format' => 'pdf', 'lang' => 'en', 'month' => '2026-11']));
    }
}
