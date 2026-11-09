<?php

namespace Tests\Feature;

use App\Finance\FinanceDelivery;
use App\Finance\FinanceMessage;
use App\Finance\FinanceRoutes;
use App\Identity\StaffActivation;
use App\Identity\StaffFirstLogin;
use App\Identity\StaffLogin;
use App\Organization\Departments;
use App\Organization\StaffAccountCreation;
use App\Visa\VisaAttachmentDownloads;
use App\Visa\VisaChangeRequests;
use App\Visa\VisaEntryCorrection;
use App\Visa\VisaFileReadiness;
use App\Visa\VisaPendingUploads;
use App\Visa\VisaRequestCreation;
use App\Visa\VisaTestRelease;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Tests\Support\LegacyVisaInitialApproval;
use Tests\Support\StaffSetupTestCase;
use Tests\Unit\VisaRequestInputTest;
use Throwable;

require_once __DIR__.'/FinanceDeliveryTest.php';

/**
 * V-BASIC2/S13 over real MariaDB: pending files usable automatically on Staging (never a scan result), the legacy release
 * endpoint, file replacement through entry correction and through a documented change after the D-255 initial approval,
 * finance snapshots marked unscanned and sent by the real worker to the scripted SMTP stream, scoped private reads, and
 * Production refusing every test-released file. No scanner, mailer or service of ours is mocked.
 */
#[RequiresPhpExtension('intl')]
#[RequiresPhpExtension('fileinfo')]
class VisaBasicFilesTest extends StaffSetupTestCase
{
    use LegacyVisaInitialApproval;

    private const CHILDREN = [
        'finance_delivery_attempts', 'finance_recipients', 'finance_notification_attachments', 'finance_notifications', 'finance_routes',
        'visa_attachment_test_releases', 'visa_active_review_guards', 'visa_review_fields', 'visa_entry_correction_rounds', 'visa_change_proposals',
        'visa_change_requests', 'visa_state_transitions', 'command_attempts', 'visa_request_versions', 'visa_attachments', 'visa_travelers', 'visa_requests',
    ];

    private const CATALOG = ['visa_services', 'visa_types', 'visa_countries'];

    private string $files;

    private array $catalog = [];

    private array $employee;

    private int $keys = 0;

    private FinanceSmtpStream $smtp;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([...self::CHILDREN, ...self::CATALOG] as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->files = sys_get_temp_dir().'/crm-basic-files-'.bin2hex(random_bytes(8));
        mkdir($this->files.'/in', 0700, true);
        mkdir($this->files.'/disk', 0700, true);
        config()->set('filesystems.disks.visa_attachments.root', $this->files.'/disk');
        Storage::forgetDisk(VisaPendingUploads::DISK);
        config()->set('mail.default', 'smtp');
        config()->set('mail.mailers.smtp', ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 2525, 'timeout' => 30]);
        config()->set('mail.from', ['address' => 'crm-sender@example.test', 'name' => 'Caesar CRM']);
        config()->set('finance.mail_locale', 'en');
        $this->smtp = new FinanceSmtpStream;
        $this->smtp->setTimeout(30);
        Mail::mailer('smtp')->setSymfonyTransport(new EsmtpTransport('127.0.0.1', 2525, false, null, null, $this->smtp));
        $this->staging(true);

        $this->activeStaff('department_head');
        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
        app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الفيزا']);
        $this->employee = $this->member('employee', 'employee@example.test');
        $times = ['created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')];
        $item = fn (string $ar, ?string $en, array $extra = []) => ['name_ar' => $ar, 'name_en' => $en, 'normalized_name' => $ar, 'status' => 'active', 'display_order' => 1] + $extra + $times;
        $this->catalog['country'] = $this->database->table('visa_countries')->insertGetId($item('الأردن', 'Jordan'));
        $this->catalog['type'] = $this->database->table('visa_types')->insertGetId($item('سياحية', 'Tourist', ['country_id' => $this->catalog['country']]));
        $this->catalog['transport'] = $this->database->table('visa_services')->insertGetId($item('نقل بري', 'Ground transport',
            ['country_id' => $this->catalog['country'], 'requires_transport_route' => 1]));
        foreach (['request', 'approved_change'] as $event) {
            app(FinanceRoutes::class)->add($this->staffSession, $this->key(), ['event_type' => $event, 'email' => $event.'-finance@example.test']);
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            if (isset($this->smtp)) {
                Mail::mailer('smtp')->getSymfonyTransport()->stop();
            }
            $this->database->statement('SET timestamp = DEFAULT');
            $this->database->table('user_notifications')->delete();
            $this->database->table('notification_events')->delete();
            $this->database->table('finance_notifications')->update(['previous_notification_id' => null, 'superseded_by_id' => null]);
            foreach ([...self::CHILDREN, ...self::CATALOG] as $table) {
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

    public function test_pending_files_without_manual_release_flow_through_correction_initial_approval_change_and_finance(): void
    {
        // Denied staff-only operations deliberately clear an Owner session; provision the other actor before exercising them.
        $otherEmployee = $this->member('employee', 'second-employee@example.test');
        $publicId = $this->request('cash_customer', 'agency', true);
        $base = $this->ids($publicId, 1);
        $this->assertSame(['pending_scan', 'pending_scan'], $this->scan($base));

        // S13 removes the manual step, not its compatibility endpoint's role restrictions.
        $record = $this->database->table('visa_requests')->where('public_id', $publicId)->first();
        $this->assertTrue(app(VisaFileReadiness::class)->ready($record, $base, false));
        $this->assertThrowsAny(fn () => app(VisaTestRelease::class)->release($this->employee['session'], $publicId, $base));
        $this->assertThrowsAny(fn () => app(VisaTestRelease::class)->release($this->session, $publicId, $base));
        $this->assertSame(0, $this->database->table('visa_attachment_test_releases')->count());

        // Automatic eligibility is not a scan result and does not fabricate an audit action.
        $this->assertSame(['pending_scan', 'pending_scan'], $this->scan($base));
        $this->assertSame(0, $this->database->table('visa_attachments')->whereNotNull('scanned_at')->orWhereNotNull('available_at')->count());
        $this->assertSame(0, $this->database->table('audit_events')->where('event_type', 'visa_attachment.test_released')->count());

        // The head returns the file set; the creator keeps the form and replaces the passport scan.
        $entry = app(VisaEntryCorrection::class);
        $entry->returnForCorrection($this->staffSession, $publicId, $this->key(), ['expected_version' => 1, 'reason' => 'صورة الجواز غير واضحة',
            'fields' => ['attachments' => 'استبدل صورة الجواز']]);
        $other = $this->request('on_account', 'agency');
        $this->refused(fn () => $this->resubmit($publicId, $this->key(), [$this->ids($other, 1)[0]], [$this->upload('png')]), 'attachments');
        $this->refused(fn () => $this->resubmit($publicId, $this->key(), [$base[1]], [$this->upload('png', 'fake.pdf')]), 'attachments.0');
        $this->assertSame(4, $this->diskFiles(), 'refused uploads leave no bytes');

        $key = $this->key();
        $png = $this->upload('png');
        $this->assertFalse($this->resubmit($publicId, $key, [$base[1]], [$png])['replayed']);
        $this->assertTrue($this->resubmit($publicId, $key, [$base[1]], [$this->upload('png')])['replayed'], 'same key, keep list and bytes replay');
        $this->assertSame(5, $this->diskFiles(), 'a replay keeps no second copy');
        $this->refused(fn () => $this->resubmit($publicId, $key, [$base[1]], [$this->upload('pdf')]), 'idempotency_key');
        $proposed = $this->database->table('visa_attachments')->where('attachment_context', 'proposed')->sole();
        $this->assertSame('pending_scan', $proposed->scan_status);

        $entry->claim($this->staffSession, $publicId, $this->key(), ['expected_round' => 1, 'expected_version' => 1]);
        $entry->accept($this->staffSession, $publicId, $this->key(), ['expected_round' => 1, 'expected_version' => 1]);
        $this->assertSame($base, $this->ids($publicId, 1), 'version 1 keeps its files');
        $this->assertSame([$base[1], (int) $proposed->id], $this->ids($publicId, 2));
        $this->assertSame('approved', $this->database->table('visa_attachments')->where('id', $proposed->id)->value('attachment_context'));

        // A historical D-255 approval of the corrected version (legacy fixture); automatic test eligibility is frozen honestly as unscanned.
        $approval = $this->approve($publicId, 2);
        $notice = $this->database->table('finance_notifications')->where('id', $approval['finance_notification_id'])->first();
        $payload = json_decode($notice->payload_snapshot, true);
        $this->assertSame(['form.pdf', 'passport.png'], $payload['unscanned_files']);
        $this->assertSame(['service', 'أربيل', 'مطار عمّان', 'cash_customer', 'erbil', 'agency'], [$payload['record']['request_mode'],
            $payload['record']['transport_from'], $payload['record']['transport_to'], $payload['record']['payment_status'], $payload['record']['cash_location'],
            $payload['record']['customer_type']]);
        $content = app(FinanceMessage::class)->render($payload, 1);
        $warning = trans('finance_mail.unscanned', ['files' => 'form.pdf, passport.png'], 'en');
        $this->assertStringContainsString(e($warning), $content['html']);
        $this->assertStringContainsString($warning, $content['text']);
        $this->assertSame(['delivered' => 1, 'failed' => 0, 'unknown' => 0], app(FinanceDelivery::class)->deliverDue(10));
        $this->assertCount(1, $this->smtp->accepted);

        // One documented change replaces the kept file; acceptance publishes it into a locked version linked to the request notice.
        $this->propose($publicId, 2, [(int) $proposed->id], [$this->upload('pdf', 'visa-form.pdf')]);
        $changes = app(VisaChangeRequests::class);
        $changes->claim($this->staffSession, $publicId, $this->key(), ['expected_proposal' => 1, 'expected_version' => 2]);
        $replacement = (int) $this->database->table('visa_attachments')->where('attachment_context', 'proposed')->value('id');
        $changes->accept($this->staffSession, $publicId, $this->key(), ['expected_proposal' => 1, 'expected_version' => 2]);
        $this->assertSame([(int) $proposed->id, $replacement], $this->ids($publicId, 3));
        $this->assertSame([$base[1], (int) $proposed->id], $this->ids($publicId, 2), 'the approved version is immutable');
        $change = $this->database->table('finance_notifications')->where('event_type', 'approved_change')->sole();
        $this->assertSame((int) $notice->id, (int) $change->previous_notification_id);
        $changePayload = json_decode($change->payload_snapshot, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['before' => ['form.pdf', 'passport.png'], 'after' => ['passport.png', 'visa-form.pdf']], $changePayload['changes']['attachments']);
        foreach (['ar', 'en'] as $locale) {
            $content = app(FinanceMessage::class)->render(array_replace($changePayload, ['locale' => $locale]), 1);
            $this->assertStringContainsString(trans('finance_mail.fields.attachments', [], $locale), $content['text']);
            $this->assertStringContainsString('form.pdf, passport.png', $content['text']);
            $this->assertStringContainsString('passport.png, visa-form.pdf', $content['text']);
        }
        $this->assertSame([(int) $proposed->id, $replacement], $this->database->table('finance_notification_attachments')
            ->where('finance_notification_id', $change->id)->orderBy('id')->pluck('visa_attachment_id')->map(fn ($id): int => (int) $id)->all());
        $this->assertSame(['delivered' => 1, 'failed' => 0, 'unknown' => 0], app(FinanceDelivery::class)->deliverDue(10));
        $this->assertCount(2, $this->smtp->accepted);
        $snapshots = $this->database->table('finance_notifications')->orderBy('id')->get()->toJson();
        $this->assertSame(['delivered' => 0, 'failed' => 0, 'unknown' => 0], app(FinanceDelivery::class)->deliverDue(10));
        $this->assertSame($snapshots, $this->database->table('finance_notifications')->orderBy('id')->get()->toJson());
        $this->assertSame(0, $this->database->table('visa_attachment_test_releases')->count());
        $this->assertSame(0, $this->database->table('audit_events')->where('event_type', 'visa_attachment.test_released')->count());

        // Scoped private reads: the head and the creator get the exact bytes; another employee and the Owner are refused.
        $this->assertThrowsAny(fn () => app(VisaAttachmentDownloads::class)->read($otherEmployee['session'], $publicId, $replacement));
        $bytes = app(VisaAttachmentDownloads::class)->read($this->staffSession, $publicId, $replacement);
        $this->assertSame([true, 'application/pdf'], [$bytes['unscanned'], $bytes['mime']]);
        $this->assertSame($this->database->table('visa_attachments')->where('id', $replacement)->value('sha256'), hash('sha256', $bytes['bytes']));
        $this->assertSame($bytes['bytes'], app(VisaAttachmentDownloads::class)->read($this->employee['session'], $publicId, $replacement)['bytes']);
        $this->assertThrowsAny(fn () => app(VisaAttachmentDownloads::class)->read($this->session, $publicId, $replacement));
    }

    public function test_production_and_a_disabled_flag_never_use_released_test_files(): void
    {
        $publicId = $this->request('cash_customer', 'agency');
        $ids = $this->ids($publicId, 1);
        $this->release($publicId, $ids);
        $approval = $this->approve($publicId);

        // Production with the flag still on, and Staging with the flag off: release, readiness, download and sending all refuse.
        foreach ([['production', true], ['staging', false]] as [$environment, $flag]) {
            $this->app['env'] = $environment;
            config()->set('visa.unscanned_test_release', $flag);
            $this->refused(fn () => app(VisaTestRelease::class)->release($this->staffSession, $publicId, $ids), 'release');
            $this->assertThrowsAny(fn () => app(VisaAttachmentDownloads::class)->read($this->staffSession, $publicId, $ids[0]));
            $this->refused(fn () => app(VisaEntryCorrection::class)->returnForCorrection($this->staffSession, $publicId, $this->key(),
                ['expected_version' => 1, 'reason' => 'سبب', 'fields' => ['phone' => null]]), 'review');
        }
        $this->app['env'] = 'production';
        config()->set('visa.unscanned_test_release', true);
        $this->assertSame(['delivered' => 0, 'failed' => 1, 'unknown' => 0], app(FinanceDelivery::class)->deliverDue(10));
        $this->assertSame([], $this->smtp->accepted);
        $this->assertSame('attachment_unavailable', $this->database->table('finance_delivery_attempts')->value('safe_error_code'));
        $this->assertSame((int) $approval['finance_notification_id'], (int) $this->database->table('finance_notifications')->value('id'));
    }

    public static function damagedCopies(): array
    {
        return ['changed bytes' => [false], 'missing copy' => [true]];
    }

    #[DataProvider('damagedCopies')]
    public function test_automatic_test_files_with_damaged_private_bytes_are_not_downloaded_or_sent(bool $missing): void
    {
        $publicId = $this->request('on_account', 'regular_customer');
        $ids = $this->ids($publicId, 1);
        $approval = $this->approve($publicId);
        $notificationId = $approval['finance_notification_id'];
        $frozen = $this->database->table('finance_notifications')->where('id', $notificationId)->value('payload_snapshot');
        $file = $this->database->table('visa_attachments')->where('id', $ids[0])->first();
        $disk = Storage::disk(VisaPendingUploads::DISK);
        if ($missing) {
            $disk->delete($file->storage_key);
        } else {
            $bytes = $disk->get($file->storage_key);
            $bytes[0] = $bytes[0] === 'X' ? 'Y' : 'X';
            $disk->put($file->storage_key, $bytes);
        }

        $this->assertThrowsAny(fn () => app(VisaAttachmentDownloads::class)->read($this->employee['session'], $publicId, $ids[0]));
        $this->assertSame(['delivered' => 0, 'failed' => 1, 'unknown' => 0], app(FinanceDelivery::class)->deliverDue(10));
        $this->assertSame([], $this->smtp->accepted);
        $this->assertSame($missing ? 'attachment_missing' : 'attachment_mismatch', $this->database->table('finance_delivery_attempts')->value('safe_error_code'));
        $this->assertSame($frozen, $this->database->table('finance_notifications')->where('id', $notificationId)->value('payload_snapshot'));
        $this->assertSame(['pending_scan', 'pending_scan'], $this->scan($ids));
        $this->assertSame(0, $this->database->table('visa_attachment_test_releases')->count());
    }

    public function test_quarantined_or_changed_bytes_cannot_be_released_or_kept(): void
    {
        $publicId = $this->request('on_account', 'regular_customer');
        $ids = $this->ids($publicId, 1);
        $this->database->table('visa_attachments')->where('id', $ids[0])->update(['scan_status' => 'quarantined']);
        $this->refused(fn () => $this->release($publicId, $ids), 'release');
        $this->database->table('visa_attachments')->where('id', $ids[0])->update(['scan_status' => 'pending_scan']);
        $key = $this->database->table('visa_attachments')->where('id', $ids[1])->value('storage_key');
        file_put_contents($this->files.'/disk/'.$key, '%PDF-changed');
        $this->refused(fn () => $this->release($publicId, $ids), 'release');
        $this->assertSame(0, $this->database->table('visa_attachment_test_releases')->count());
        $this->refused(fn () => $this->release('VIS-999999', [$ids[0]]), null);

        // A repeated release re-checks the bytes of an already released file instead of reporting success.
        $again = $this->request('cash_customer', 'regular_customer');
        $againIds = $this->ids($again, 1);
        $this->assertSame($againIds, $this->release($again, $againIds));
        $this->assertSame([], $this->release($again, $againIds));
        file_put_contents($this->files.'/disk/'.$this->database->table('visa_attachments')->where('id', $againIds[1])->value('storage_key'), '%PDF-changed-again');
        $this->refused(fn () => $this->release($again, $againIds), 'release');
    }

    public function test_predeploy_check_reports_only_open_changes_that_can_no_longer_be_decided(): void
    {
        $publicId = $this->request('on_account', 'agency');
        $this->artisan('visa:legacy-open-changes')->assertExitCode(0);
        // An open change on a never-locked version, as the old unlocked path left it: S14 lets it be decided, so it passes.
        $requestId = (int) $this->database->table('visa_requests')->where('public_id', $publicId)->value('id');
        $changeId = $this->database->table('visa_change_requests')->insertGetId(['visa_request_id' => $requestId, 'requested_by_user_id' => $this->employee['id'],
            'state' => 'awaiting_head', 'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'submitted_at' => DB::raw('UTC_TIMESTAMP(6)'), 'base_version' => 1]);
        $this->database->table('visa_active_review_guards')->insert(['visa_request_id' => $requestId, 'entry_round_id' => null, 'change_request_id' => $changeId,
            'created_by_user_id' => $this->employee['id'], 'created_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $this->artisan('visa:legacy-open-changes')->doesntExpectOutputToContain($publicId)->assertExitCode(0);
        // The same change on a version locked without the historical request notice is stranded and reported.
        $this->database->table('visa_request_versions')->where('visa_request_id', $requestId)->update(['locked_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $this->artisan('visa:legacy-open-changes')->expectsOutputToContain($publicId)->assertExitCode(1);
    }

    public function test_php_and_sql_readiness_agree_on_preparation_automatic_test_files_and_duplicates(): void
    {
        $readiness = app(VisaFileReadiness::class);
        $check = function (string $publicId, bool $expected) use ($readiness): void {
            $request = $this->database->table('visa_requests')->where('public_id', $publicId)->first(['id', 'preparation_status', 'current_version']);
            $ids = $this->ids($publicId, (int) $request->current_version);
            $this->assertSame($expected, $readiness->ready($request, $ids, false), $publicId.' PHP');
            $this->assertSame($expected, $this->database->table('visa_requests as r')->where('r.id', $request->id)
                ->tap(fn ($query) => $readiness->whereReady($query))->exists(), $publicId.' SQL');
        };
        $scanned = fn (int $id) => $this->database->table('visa_attachments')->where('id', $id)
            ->update(['scan_status' => 'available', 'scanned_at' => DB::raw('UTC_TIMESTAMP(6)'), 'available_at' => DB::raw('UTC_TIMESTAMP(6)')]);

        // Scanner stand-in only: all available while preparation is still preparing stays not ready, whatever the flag.
        $available = $this->request('on_account', 'regular_customer');
        array_map($scanned, $this->ids($available, 1));
        $check($available, false);
        // Scanned and pending files together need no historical release in this Staging exception.
        $mixed = $this->request('cash_customer', 'agency', true);
        [$first, $second] = $this->ids($mixed, 1);
        $scanned($first);
        $check($mixed, true);
        $this->assertSame(0, $this->database->table('visa_attachment_test_releases')->count());
        $this->database->table('visa_attachments')->where('id', $second)->update(['scan_status' => 'quarantined']);
        $check($mixed, false);
        $this->database->table('visa_attachments')->where('id', $second)->update(['scan_status' => 'pending_scan']);
        $check($mixed, true);
        $this->staging(false);
        $check($mixed, false);
        $this->staging(true);
        // A duplicated ID in a stored list is never ready.
        $this->database->table('visa_request_versions')->where('visa_request_id', $this->database->table('visa_requests')->where('public_id', $mixed)->value('id'))
            ->update(['attachment_ids_snapshot' => json_encode([$second, $second])]);
        $check($mixed, false);
        // Real preparation readiness with scanned files needs no exception.
        $this->database->table('visa_requests')->where('public_id', $available)->update(['preparation_status' => 'ready']);
        $this->staging(false);
        $check($available, true);
    }

    public function test_http_release_is_csrf_protected_and_downloads_are_private_scoped_and_refused_in_production(): void
    {
        $otherDepartment = app(Departments::class)->createForOwner($this->session, [
            'code' => 'OTHER', 'name_ar' => 'قسم آخر', 'name_en' => 'Other department', 'display_order' => 2,
        ]);
        $publicId = $this->request('on_account', 'regular_customer');
        $ids = $this->ids($publicId, 1);
        $this->http($this->staff['account_code']);
        $this->httpRequest('/staff/visa/reviews/'.$publicId.'?lang=ar')->assertOk()
            ->assertDontSee(route('staff.visa-requests.files-release', ['publicId' => $publicId, 'lang' => 'ar']), false)
            ->assertDontSee('name="attachment_ids[]"', false);
        $this->httpRequest('/staff/visa/requests/'.$publicId.'/files/'.$ids[1])->assertOk()
            ->assertHeader('X-Caesar-File-Scan', 'unscanned');

        $this->post('/staff/visa/requests/'.$publicId.'/files/release?lang=ar', ['attachment_ids' => $ids, 'back' => 'review'])->assertStatus(419);
        $this->assertSame(0, $this->database->table('visa_attachment_test_releases')->count());
        $this->httpRequest('/staff/visa/requests/'.$publicId.'/files/release?lang=ar', ['attachment_ids' => array_map('strval', $ids), 'back' => 'review'])
            ->assertStatus(303)->assertRedirect(route('staff.visa-reviews.show', ['publicId' => $publicId, 'lang' => 'ar']));
        $this->assertSame(2, $this->database->table('visa_attachment_test_releases')->count());

        $url = route('staff.visa-requests.file', ['publicId' => $publicId, 'id' => $ids[1]]);
        $html = $this->httpRequest('/staff/visa/reviews/'.$publicId.'?lang=ar')->assertOk()->assertSee(e(trans('visa_files.unscanned', [], 'ar')), false)
            ->assertSee($url, false)->getContent();
        foreach ($this->database->table('visa_attachments')->pluck('storage_key') as $storageKey) {
            $this->assertStringNotContainsString($storageKey, $html);
        }
        $download = $this->httpRequest(parse_url($url, PHP_URL_PATH))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Caesar-File-Scan', 'unscanned')->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('no-store', (string) $download->headers->get('Cache-Control'));
        $this->assertStringStartsWith('attachment; filename="form.pdf"', (string) $download->headers->get('Content-Disposition'));
        $this->assertSame($this->database->table('visa_attachments')->where('id', $ids[1])->value('sha256'), hash('sha256', $download->getContent()));

        // Another department's request and Production are a plain 404.
        $requestId = $this->database->table('visa_requests')->where('public_id', $publicId)->value('id');
        $this->database->table('visa_requests')->where('id', $requestId)->update(['department_id' => $otherDepartment]);
        $this->httpRequest(parse_url($url, PHP_URL_PATH))->assertNotFound();
        $this->database->table('visa_requests')->where('id', $requestId)->update(['department_id' => $this->staff['department']]);
        $this->app->instance('env', 'production');
        $this->httpRequest(parse_url($url, PHP_URL_PATH))->assertNotFound();
    }

    public function test_http_correction_posts_multipart_keep_and_new_files_and_a_failed_post_keeps_the_draft(): void
    {
        $publicId = $this->request('cash_customer', 'regular_customer');
        $base = $this->ids($publicId, 1);
        $this->release($publicId, $base);
        app(VisaEntryCorrection::class)->returnForCorrection($this->staffSession, $publicId, $this->key(), ['expected_version' => 1,
            'reason' => 'استبدل صورة الجواز', 'fields' => ['phone' => null, 'attachments' => null]]);
        $this->http($this->employee['code']);
        $html = $this->httpRequest('/staff/visa/requests/'.$publicId.'/correction?lang=ar')->assertOk()->getContent();
        $this->assertStringContainsString('enctype="multipart/form-data"', $html);
        $this->assertStringContainsString('name="attachments[]"', $html);
        $this->assertStringContainsString('name="keep_files[]" value="'.$base[0].'"', $html);
        $this->assertSame(1, preg_match('/name="idempotency_key" value="([^"]+)"/', $html, $match));
        $post = fn (UploadedFile $file) => $this->httpRequest('/staff/visa/requests/'.$publicId.'/correction?lang=ar', [
            'intent' => 'save', 'idempotency_key' => $match[1], 'expected_round' => '1', 'expected_version' => '1', 'values' => ['phone' => '0999123456'],
            'keep_files' => [(string) $base[1]], 'files_shown' => '1', 'attachments' => [$file],
        ]);

        $files = $this->database->table('visa_attachments')->count();
        $failed = $post($this->upload('png', 'fake.pdf'))->assertStatus(422)->getContent();
        $this->assertStringContainsString('value="'.$match[1].'"', $failed);
        $this->assertStringContainsString('value="0999123456"', $failed);
        $this->assertStringContainsString(e(trans('visa_files.reselect', [], 'ar')), $failed);
        $this->assertMatchesRegularExpression('/name="keep_files\[\]" value="'.$base[1].'"[^>]*checked/', $failed);
        $this->assertDoesNotMatchRegularExpression('/name="keep_files\[\]" value="'.$base[0].'"[^>]*checked/', $failed);
        $this->assertSame($files, $this->database->table('visa_attachments')->count());

        $post($this->upload('png'))->assertStatus(303);
        $proposed = (int) $this->database->table('visa_attachments')->where('attachment_context', 'proposed')->value('id');
        $this->assertSame([$base[1], $proposed], json_decode((string) $this->database->table('visa_review_fields')->where('field_key', 'attachments')
            ->value('proposed_value'), true));
        $this->assertSame('awaiting_head', $this->database->table('visa_entry_correction_rounds')->value('state'));
        $storedFiles = $this->database->table('visa_attachments')->count();
        $post($this->upload('png'))->assertStatus(303);
        $this->assertSame($storedFiles, $this->database->table('visa_attachments')->count(), 'same multipart command replays after the round stops being editable');
    }

    private function staging(bool $flag): void
    {
        $this->app['env'] = 'staging';
        config()->set('visa.unscanned_test_release', $flag);
    }

    private function member(string $role, string $email): array
    {
        $handoff = app(StaffAccountCreation::class)->createForOwner($this->session, [
            'display_name_ar' => 'موظف الفيزا', 'display_name_en' => 'Visa Clerk', 'recovery_email' => $email,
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

        return ['id' => $id, 'session' => $session, 'code' => $handoff['account_code']];
    }

    private function key(): string
    {
        return 'basic-files-'.str_pad((string) ++$this->keys, 8, '0', STR_PAD_LEFT);
    }

    private function upload(string $type, ?string $name = null): UploadedFile
    {
        $path = $this->files.'/in/'.bin2hex(random_bytes(8));
        file_put_contents($path, VisaPendingUploadsTest::bytes($type).($type === 'pdf' ? "\n%".bin2hex(random_bytes(4)) : ''));

        return new UploadedFile($path, $name ?? ($type === 'png' ? 'passport.png' : 'form.pdf'), null, UPLOAD_ERR_OK, true);
    }

    /**
     * A real pending request with two files: cash (Erbil) or on-account payment, independent of a regular customer or an agency;
     * with $transport the approved ground-transport service of the visa department and its route.
     */
    private function request(string $payment, string $customer, bool $transport = false): string
    {
        $mode = $transport ? ['request_mode' => 'service', 'visa_type_id' => '', 'service_id' => (string) $this->catalog['transport'],
            'transport_from' => 'أربيل', 'transport_to' => 'مطار عمّان'] : ['visa_type_id' => (string) $this->catalog['type']];

        return app(VisaRequestCreation::class)->create($this->employee['session'], $this->key(), VisaRequestInputTest::valid($mode + [
            'country_id' => (string) $this->catalog['country'], 'payment_status' => $payment,
            'cash_location' => $payment === 'cash_customer' ? 'erbil' : '', 'cash_method' => $payment === 'cash_customer' ? 'cash' : '', 'customer_type' => $customer, 'passports' => ['n1234567'], 'custom_supplier_name' => 'مورد خارجي',
        ]), [$this->upload('png'), $this->upload('pdf')])['public_id'];
    }

    /** Signs $accountCode in over HTTP on Staging with the D-254 exception enabled. */
    private function http(string $accountCode): void
    {
        $this->enableHttp();
        $this->staging(true);
        config()->set('onboarding.staging_http_enabled', true);
        config()->set('onboarding.staging_host', 'stage.example.test');
        config()->set('app.url', 'https://stage.example.test');
        config()->set('session.secure', true);
        config()->set('session.domain', null);
        config()->set('session.same_site', 'lax');
        app('url')->forceRootUrl('https://stage.example.test');
        app('url')->forceScheme('https');
        $this->withServerVariables(['HTTPS' => 'on', 'REMOTE_ADDR' => '127.0.0.1']);
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $accountCode, 'password' => self::PASSWORD])->assertRedirect(route('staff.home', ['lang' => 'ar']));
    }

    private function ids(string $publicId, int $version): array
    {
        return json_decode((string) $this->database->table('visa_request_versions as v')->join('visa_requests as r', 'r.id', '=', 'v.visa_request_id')
            ->where('r.public_id', $publicId)->where('v.version_number', $version)->value('v.attachment_ids_snapshot'), true);
    }

    private function scan(array $ids): array
    {
        return $this->database->table('visa_attachments')->whereIn('id', $ids)->orderBy('id')->pluck('scan_status')->all();
    }

    private function diskFiles(): int
    {
        return count(glob($this->files.'/disk/*') ?: []);
    }

    private function release(string $publicId, array $ids): array
    {
        return app(VisaTestRelease::class)->release($this->staffSession, $publicId, $ids)['released'];
    }

    private function approve(string $publicId, int $version = 1): array
    {
        return $this->legacyInitialApproval($this->staffSession, $publicId, $this->key(), $version);
    }

    private function resubmit(string $publicId, string $key, array $keep, array $uploads): array
    {
        return app(VisaEntryCorrection::class)->resubmit($this->employee['session'], $publicId, $key,
            ['expected_round' => 1, 'expected_version' => 1, 'values' => ['attachments' => $keep]], $uploads);
    }

    private function propose(string $publicId, int $version, array $keep, array $uploads): array
    {
        return app(VisaChangeRequests::class)->propose($this->employee['session'], $publicId, $this->key(),
            ['expected_version' => $version, 'values' => ['attachments' => $keep]], $uploads);
    }

    /** Rows a refused command might touch; they must be unchanged. */
    private function rows(): array
    {
        $rows = [];
        foreach (self::CHILDREN as $table) {
            $rows[$table] = $this->database->table($table)->count();
        }
        $rows['audit'] = $this->database->table('audit_events')->count();

        return $rows;
    }

    private function refused(callable $action, ?string $field): void
    {
        $before = $this->rows();
        $files = $this->diskFiles();
        try {
            $action();
            $this->fail('The command must be refused.');
        } catch (AuthorizationException|ValidationException $error) {
            if ($field !== null) {
                $this->assertInstanceOf(ValidationException::class, $error);
                $this->assertArrayHasKey($field, $error->errors());
            }
        }
        $this->assertSame($before, $this->rows());
        $this->assertSame($files, $this->diskFiles());
    }

    private function assertThrowsAny(callable $action): void
    {
        $before = $this->rows();
        try {
            $action();
            $this->fail('The action must be refused.');
        } catch (AuthorizationException|ValidationException) {
        } catch (Throwable $error) {
            $this->fail('Unexpected '.$error::class);
        }
        $this->assertSame($before, $this->rows());
    }
}
