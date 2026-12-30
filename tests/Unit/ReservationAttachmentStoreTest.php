<?php

namespace Tests\Unit;

use App\Reservations\ReservationAttachmentStore;
use App\Reservations\ReservationStorageHealth;
use App\Reservations\TicketPendingUploads;
use Aws\S3\S3Client;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use RuntimeException;
use Tests\Support\FakeB2;
use Tests\TestCase;

/**
 * RES-B2-30 storage without a database: the disabled default stays local, B2 writes are proven, failures name no secret, old
 * local files stay readable, removal is version-specific and verified, the bucket measurement counts every version, the
 * capacity levels keep their hysteresis, and the Artisan check never prints a secret. The bucket is FakeB2 behind the real SDK
 * client; nothing reaches the network. Intake choice, offload and alerts need MariaDB: ReservationB2AttachmentsTest.
 */
#[RequiresPhpExtension('intl')]
#[RequiresPhpExtension('fileinfo')]
class ReservationAttachmentStoreTest extends TestCase
{
    private string $directory;

    private FakeB2 $b2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/crm-reservation-b2-'.bin2hex(random_bytes(8));
        mkdir($this->directory.'/in', 0700, true);
        config()->set('filesystems.disks.reservation_attachments.root', $this->directory.'/disk');
        Storage::forgetDisk(TicketPendingUploads::DISK);
        $this->b2 = FakeB2::bind(false);
    }

    protected function tearDown(): void
    {
        app()->offsetUnset(S3Client::class);
        Storage::forgetDisk(TicketPendingUploads::DISK);
        (new Filesystem)->deleteDirectory($this->directory);
        parent::tearDown();
    }

    private function inspected(string ...$types): array
    {
        return app(TicketPendingUploads::class)->inspect(array_map(function (string $type): UploadedFile {
            $path = $this->directory.'/in/'.bin2hex(random_bytes(8));
            file_put_contents($path, TicketPendingUploadsTest::bytes($type));

            return new UploadedFile($path, 'ticket.'.$type, null, UPLOAD_ERR_OK, true);
        }, $types));
    }

    /** @return list<string> keys written to $backend through the store, in order */
    private function stored(array $inspected, string $backend): array
    {
        $store = app(ReservationAttachmentStore::class);

        return array_map(function (array $file) use ($store, $backend): string {
            $key = bin2hex(random_bytes(32));
            $store->write($backend, $key, $file['path'], $file['sha256'], $file['mime_type']);

            return $key;
        }, $inspected);
    }

    private function row(string $key, string $backend, array $file): object
    {
        return (object) ['storage_key' => $key, 'storage_backend' => $backend, 'size_bytes' => $file['size_bytes'], 'sha256' => $file['sha256']];
    }

    public function test_disabled_by_default_every_file_stays_on_the_local_disk_and_b2_is_never_called(): void
    {
        $this->assertFalse(config('reservations.b2.enabled'));
        $inspected = $this->inspected('pdf');
        $staged = app(TicketPendingUploads::class)->stage($inspected);

        $this->assertSame(['local', false], [$staged['storage_backend'], $staged['storage_offload']]);
        $this->assertSame($staged['storage_keys'], Storage::disk(TicketPendingUploads::DISK)->allFiles());
        $this->assertTrue(app(ReservationAttachmentStore::class)->verify($this->row($staged['storage_keys'][0], 'local', $inspected[0])));
        $this->assertSame([], $this->b2->calls);
    }

    public function test_b2_writes_are_proven_private_objects_and_old_local_files_stay_readable(): void
    {
        $old = $this->inspected('png');
        $localKeys = app(TicketPendingUploads::class)->stage($old)['storage_keys'];
        config()->set('reservations.b2.enabled', true);
        $inspected = $this->inspected('pdf', 'jpeg');
        $keys = $this->stored($inspected, 'b2');

        $this->assertSame($keys, $this->b2->keys());
        $this->assertSame($localKeys, Storage::disk(TicketPendingUploads::DISK)->allFiles(), 'Enabling B2 never moves or adds local files.');
        $puts = array_values(array_filter($this->b2->calls, fn (array $call): bool => $call[0] === 'PutObject'));
        $this->assertCount(2, $puts);
        foreach ($puts as $index => [, $args]) {
            $this->assertSame('crm-fake-bucket', $args['Bucket']);
            $this->assertSame($inspected[$index]['sha256'], $args['Metadata']['sha256']);
            $this->assertSame(base64_encode(md5(TicketPendingUploadsTest::bytes($index === 0 ? 'pdf' : 'jpeg'), true)), $args['ContentMD5']);
            $this->assertArrayNotHasKey('ACL', $args, 'Objects inherit the private bucket; nothing is made public.');
        }
        $store = app(ReservationAttachmentStore::class);
        $this->assertTrue($store->verify($this->row($keys[0], 'b2', $inspected[0])));
        $this->assertTrue($store->verify($this->row($localKeys[0], 'local', $old[0])), 'An old local file is read from the local disk after enabling B2.');
        $this->assertFalse($store->verify($this->row($keys[0], 'b2', ['size_bytes' => $inspected[0]['size_bytes'], 'sha256' => str_repeat('0', 64)])));
    }

    public function test_presigned_links_are_short_lived_attachment_downloads_without_the_secret(): void
    {
        $inspected = $this->inspected('pdf');
        $keys = $this->stored($inspected, 'b2');
        $store = app(ReservationAttachmentStore::class);

        $url = $store->downloadUrl($this->row($keys[0], 'b2', $inspected[0]), 'تذكرة.pdf', 'application/pdf');
        $this->assertIsString($url);
        $this->assertStringStartsWith('https://s3.eu-central-003.backblazeb2.com/crm-fake-bucket/'.$keys[0].'?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertGreaterThan(0, (int) $query['X-Amz-Expires']);
        $this->assertLessThanOrEqual(ReservationAttachmentStore::DOWNLOAD_MINUTES * 60, (int) $query['X-Amz-Expires']);
        $this->assertStringStartsWith('attachment;', $query['response-content-disposition']);
        $this->assertSame('no-store, private', $query['response-cache-control']);
        $this->assertStringNotContainsString(FakeB2::SECRET, $url);

        // A missing object or changed metadata gets no link.
        $this->assertNull($store->downloadUrl($this->row(str_repeat('a', 64), 'b2', $inspected[0]), 'x.pdf', 'application/pdf'));
        $this->assertNull($store->downloadUrl($this->row($keys[0], 'b2', ['size_bytes' => 1, 'sha256' => $inspected[0]['sha256']]), 'x.pdf', 'application/pdf'));
    }

    public function test_a_failed_b2_write_names_no_secret_and_discard_removes_its_versions(): void
    {
        $inspected = $this->inspected('pdf');
        foreach (['HeadObject' => 'Reservation B2 HeadObject failed: InternalError.', 'PutObject' => 'Reservation B2 PutObject failed: ServiceUnavailable.'] as $operation => $message) {
            $this->b2->failures = [$operation => $operation === 'HeadObject' ? 'InternalError' : 'ServiceUnavailable'];
            try {
                $this->stored($inspected, 'b2');
                $this->fail('A failed '.$operation.' must fail the write.');
            } catch (RuntimeException $error) {
                $this->assertSame($message, $error->getMessage());
                $this->assertNull($error->getPrevious(), 'The SDK message names the endpoint, bucket and key.');
                foreach ([FakeB2::SECRET, 'crm-fake-bucket'] as $private) {
                    $this->assertStringNotContainsString($private, $error->getMessage());
                }
            }
        }
        // The object written before the failed proof is removed by the intake's discard, every version by ID.
        $this->b2->failures = [];
        $written = array_keys($this->b2->objects);
        $this->assertCount(1, $written);
        app(TicketPendingUploads::class)->discard($written, 'b2');
        $this->assertSame([], $this->b2->keys());

        // A source changed after inspection fails before any upload.
        file_put_contents($inspected[0]['path'], TicketPendingUploadsTest::bytes('png'));
        $this->b2->calls = [];
        try {
            $this->stored($inspected, 'b2');
            $this->fail('A changed source must fail the write.');
        } catch (RuntimeException $error) {
            $this->assertSame('Staged ticket file content changed during upload.', $error->getMessage());
        }
        $this->assertNotContains('PutObject', $this->b2->operations());
    }

    public function test_removal_deletes_every_version_by_id_and_fails_closed_when_any_remains(): void
    {
        $inspected = $this->inspected('pdf');
        [$key] = $this->stored($inspected, 'b2');
        $this->b2->addVersion($key, 'older copy');
        $this->b2->addVersion($key, null, true);
        $neighbour = str_repeat('b', 64);
        $this->b2->addVersion($neighbour, 'another file');
        $store = app(ReservationAttachmentStore::class);

        $this->b2->failures['DeleteObject'] = 'AccessDenied';
        try {
            $store->remove('b2', $key);
            $this->fail('A refused delete must throw.');
        } catch (RuntimeException $error) {
            $this->assertSame('Reservation B2 DeleteObject failed: AccessDenied.', $error->getMessage());
        }
        $this->assertCount(3, $this->b2->objects[$key]);

        unset($this->b2->failures['DeleteObject']);
        $this->b2->calls = [];
        $store->remove('b2', $key);
        $this->assertSame([$neighbour], $this->b2->keys(), 'Only the exact key is removed.');
        $deletes = array_values(array_filter($this->b2->calls, fn (array $call): bool => $call[0] === 'DeleteObject'));
        $this->assertCount(3, $deletes);
        foreach ($deletes as [, $args]) {
            $this->assertSame($key, $args['Key']);
            $this->assertNotEmpty($args['VersionId'], 'A delete without a version ID would only hide the file on B2.');
        }
        $this->assertSame('ListObjectVersions', end($this->b2->calls)[0], 'Removal ends with a listing proving nothing remains.');

        // Already gone is success; foreign keys and unknown backends are refused.
        $store->remove('b2', $key);
        foreach ([['b2', '../x'], ['s3', $neighbour]] as [$backend, $bad]) {
            try {
                $store->remove($backend, $bad);
                $this->fail('Refused: '.$backend);
            } catch (RuntimeException) {
            }
        }
        $this->assertSame([$neighbour], $this->b2->keys());
    }

    public function test_bucket_measurement_counts_every_version_and_fails_rather_than_guess(): void
    {
        $this->b2->addVersion(str_repeat('a', 64), str_repeat('x', 100));
        $this->b2->addVersion(str_repeat('a', 64), str_repeat('x', 50));
        $this->b2->addVersion(str_repeat('a', 64), null, true);
        $this->b2->addVersion(str_repeat('c', 64), str_repeat('x', 7));
        $this->assertSame(157, app(ReservationAttachmentStore::class)->bucketBytes(), 'Old versions count; delete markers have no size.');

        $this->b2->failures['ListObjectVersions'] = 'ServiceUnavailable';
        $this->expectException(RuntimeException::class);
        app(ReservationAttachmentStore::class)->bucketBytes();
    }

    public static function levels(): array
    {
        return [
            'rises to log' => [0, 70.0, 1], 'rises to warning' => [1, 85.0, 2], 'rises to full' => [0, 96.0, 3], 'stays normal' => [0, 69.9, 0],
            'full holds inside the band' => [3, 90.5, 3], 'full leaves below the band' => [3, 89.9, 2],
            'warning holds' => [2, 80.0, 2], 'warning leaves' => [2, 79.0, 1], 'drops several levels' => [3, 10.0, 0],
        ];
    }

    #[DataProvider('levels')]
    public function test_capacity_levels_rise_at_each_threshold_and_fall_only_below_the_hysteresis_band(int $current, float $percent, int $expected): void
    {
        $this->assertSame($expected, ReservationStorageHealth::level($current, $percent));
    }

    public function test_the_artisan_check_uses_one_synthetic_object_removes_it_and_prints_no_secret(): void
    {
        $this->assertSame(0, Artisan::call('reservations:attachments-storage-check'));
        $output = Artisan::output();
        $this->assertStringContainsString('b2 enabled for new files: no', $output, 'The check works before B2 is enabled.');
        foreach (['put', 'head', 'get', 'presign', 'delete'] as $step) {
            $this->assertStringContainsString($step.': ok', $output);
        }
        $this->assertSame([], $this->b2->keys());
        $this->assertSame(1, count(array_unique(array_column(array_column($this->b2->calls, 1), 'Key'))));
        $this->assertStringStartsWith('crm-connection-check/', $this->b2->calls[0][1]['Key']);

        $this->b2->failures['GetObject'] = 'AccessDenied';
        $this->assertSame(1, Artisan::call('reservations:attachments-storage-check'));
        $output = Artisan::output();
        $this->assertStringContainsString('failed (AccessDenied)', $output);
        $this->assertStringContainsString('delete: ok', $output);
        $this->assertSame([], $this->b2->keys(), 'The synthetic object is removed after a failed step.');
        foreach ([FakeB2::SECRET, 'fake-key-id', 'crm-fake-bucket', 'backblazeb2.com'] as $private) {
            $this->assertStringNotContainsString($private, $output);
        }

        config()->set('reservations.b2.secret', null);
        $this->assertSame(1, Artisan::call('reservations:attachments-storage-check'));
        $this->assertStringContainsString('configuration: failed (Reservation B2 storage is not configured.)', Artisan::output());
    }
}
