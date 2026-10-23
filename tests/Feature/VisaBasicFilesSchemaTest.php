<?php

namespace Tests\Feature;

use App\Identity\StaffLogin;
use App\Organization\Departments;
use App\Visa\VisaPendingUploads;
use App\Visa\VisaRequestCreation;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use RuntimeException;
use Tests\Support\StaffSetupTestCase;
use Tests\Unit\VisaRequestInputTest;

/** Schema of V-BASIC2 (000044 proposed file context, 000045 D-254 test releases) and their guarded rollbacks, on real MariaDB. */
#[RequiresPhpExtension('intl')]
#[RequiresPhpExtension('fileinfo')]
class VisaBasicFilesSchemaTest extends StaffSetupTestCase
{
    private const CHILDREN = ['visa_attachment_test_releases', 'visa_state_transitions', 'command_attempts', 'visa_request_versions',
        'visa_attachments', 'visa_travelers', 'visa_requests', 'visa_types', 'visa_countries'];

    private const SHA = 'a3f1c2d4e5b60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';

    private string $files;

    private int $requestId;

    private int $otherRequestId;

    /** @var list<int> */
    private array $attachments;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::CHILDREN as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->files = sys_get_temp_dir().'/crm-basic-files-schema-'.bin2hex(random_bytes(8));
        mkdir($this->files, 0700, true);
        config()->set('filesystems.disks.visa_attachments.root', $this->files.'/disk');
        Storage::forgetDisk(VisaPendingUploads::DISK);
        $this->activeStaff('employee');
        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
        app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الفيزا']);
        $times = ['created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')];
        $country = $this->database->table('visa_countries')->insertGetId(['name_ar' => 'الأردن', 'name_en' => 'Jordan', 'normalized_name' => 'الأردن', 'status' => 'active', 'display_order' => 1] + $times);
        $type = $this->database->table('visa_types')->insertGetId(['name_ar' => 'سياحية', 'name_en' => 'Tourist', 'normalized_name' => 'سياحية', 'status' => 'active',
            'display_order' => 1, 'country_id' => $country] + $times);
        $path = $this->files.'/upload.png';
        file_put_contents($path, VisaPendingUploadsTest::bytes('png'));
        $this->otherRequestId = $this->create($country, $type, 'schema-key-0000002');
        $publicId = app(VisaRequestCreation::class)->create($this->staffSession, 'schema-key-0000001', VisaRequestInputTest::valid([
            'country_id' => (string) $country, 'visa_type_id' => (string) $type,
        ]), [new UploadedFile($path, 'passport.png', null, UPLOAD_ERR_OK, true)])['public_id'];
        $this->requestId = (int) $this->database->table('visa_requests')->where('public_id', $publicId)->value('id');
        $this->attachments = $this->database->table('visa_attachments')->where('visa_request_id', $this->requestId)->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    private function create(int $country, int $type, string $key): int
    {
        $path = $this->files.'/'.$key.'.png';
        file_put_contents($path, VisaPendingUploadsTest::bytes('png'));
        $publicId = app(VisaRequestCreation::class)->create($this->staffSession, $key, VisaRequestInputTest::valid([
            'country_id' => (string) $country, 'visa_type_id' => (string) $type,
        ]), [new UploadedFile($path, 'other.png', null, UPLOAD_ERR_OK, true)])['public_id'];

        return (int) $this->database->table('visa_requests')->where('public_id', $publicId)->value('id');
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            foreach (self::CHILDREN as $table) {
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

    public function test_attachment_context_allows_approved_and_proposed_only(): void
    {
        $id = $this->attachments[0];
        $this->database->table('visa_attachments')->where('id', $id)->update(['attachment_context' => 'proposed']);
        $this->assertSame('proposed', $this->database->table('visa_attachments')->where('id', $id)->value('attachment_context'));
        foreach (['rejected', 'Proposed', 'approved '] as $invalid) {
            $this->assertRefused(fn () => $this->database->table('visa_attachments')->where('id', $id)->update(['attachment_context' => $invalid]));
        }
        $clause = (string) $this->database->table('information_schema.CHECK_CONSTRAINTS')->where('CONSTRAINT_SCHEMA', $this->database->getDatabaseName())
            ->where('CONSTRAINT_NAME', 'chk_visa_attachments_context')->value('CHECK_CLAUSE');
        $this->assertStringContainsString("'proposed'", $clause);
        $this->database->table('visa_attachments')->where('id', $id)->update(['attachment_context' => 'approved']);
        $migration = require database_path('migrations/2026_10_23_000044_allow_proposed_visa_attachments.php');
        foreach (['up', 'down', 'up'] as $direction) {
            $migration->{$direction}();
            foreach (['original_name', 'safe_name'] as $field) {
                $this->assertRefused(fn () => $this->database->table('visa_attachments')->where('id', $id)->update([$field => "bad\nname.pdf"]));
                $this->database->table('visa_attachments')->where('id', $id)->update([$field => 'ملف.pdf']);
                $this->assertSame('ملف.pdf', $this->database->table('visa_attachments')->where('id', $id)->value($field));
            }
        }
    }

    public function test_test_release_is_one_per_file_with_exact_hash_and_real_references(): void
    {
        $row = ['visa_attachment_id' => $this->attachments[0], 'visa_request_id' => $this->requestId, 'sha256_snapshot' => self::SHA,
            'released_by_user_id' => $this->staff['id'], 'released_at' => DB::raw('UTC_TIMESTAMP(6)')];
        $this->database->table('visa_attachment_test_releases')->insert($row);
        $this->assertRefused(fn () => $this->database->table('visa_attachment_test_releases')->insert($row));
        $this->database->table('visa_attachment_test_releases')->delete();
        foreach ([['sha256_snapshot' => strtoupper(self::SHA)], ['sha256_snapshot' => 'abc'], ['visa_attachment_id' => 999999999],
            ['visa_request_id' => 999999999], ['visa_request_id' => $this->otherRequestId], ['released_by_user_id' => 999999999], ['released_at' => null]] as $invalid) {
            $this->assertRefused(fn () => $this->database->table('visa_attachment_test_releases')->insert($invalid + $row));
        }
        // A release never writes a scan result: the file keeps its pending state.
        $this->assertSame('pending_scan', $this->database->table('visa_attachments')->where('id', $this->attachments[0])->value('scan_status'));
    }

    public function test_rollbacks_refuse_populated_new_states(): void
    {
        $this->database->table('visa_attachment_test_releases')->insert(['visa_attachment_id' => $this->attachments[0], 'visa_request_id' => $this->requestId,
            'sha256_snapshot' => self::SHA, 'released_by_user_id' => $this->staff['id'], 'released_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $this->assertDownRefused('2026_10_23_000045_create_visa_attachment_test_releases_table.php', 'Refusing rollback of populated visa attachment test releases.');
        $this->assertTrue($this->database->getSchemaBuilder()->hasTable('visa_attachment_test_releases'));

        $this->database->table('visa_attachments')->where('id', $this->attachments[0])->update(['attachment_context' => 'proposed']);
        $this->assertDownRefused('2026_10_23_000044_allow_proposed_visa_attachments.php', 'Refusing rollback while proposed visa attachments exist.');
        $this->assertSame('proposed', $this->database->table('visa_attachments')->where('id', $this->attachments[0])->value('attachment_context'));
    }

    private function assertDownRefused(string $file, string $message): void
    {
        $migration = require database_path('migrations/'.$file);
        try {
            $migration->down();
            $this->fail('The rollback must be refused.');
        } catch (RuntimeException $error) {
            $this->assertSame($message, $error->getMessage());
        }
    }

    private function assertRefused(callable $write): void
    {
        try {
            $write();
            $this->fail('The constraint must refuse the write.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }
}
