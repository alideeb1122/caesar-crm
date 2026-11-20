<?php

namespace Tests\Feature;

use App\Visa\VisaPendingUploads;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use RuntimeException;
use Tests\TestCase;

#[RequiresPhpExtension('intl')]
#[RequiresPhpExtension('fileinfo')]
class VisaPendingUploadsTest extends TestCase
{
    public const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    public const JPEG = '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=';

    public const WEBP = 'UklGRhoAAABXRUJQVlA4TA0AAAAvAAAAEAcQERGIiP4HAA==';

    public const PDF = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";

    private string $directory;

    private VisaPendingUploads $uploads;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/crm-visa-uploads-'.bin2hex(random_bytes(8));
        mkdir($this->directory.'/in', 0700, true);
        config()->set('filesystems.disks.visa_attachments.root', $this->directory.'/disk');
        Storage::forgetDisk(VisaPendingUploads::DISK);
        $this->uploads = app(VisaPendingUploads::class);
    }

    protected function tearDown(): void
    {
        Storage::forgetDisk(VisaPendingUploads::DISK);
        (new Filesystem)->deleteDirectory($this->directory);
        parent::tearDown();
    }

    public static function bytes(string $type): string
    {
        return $type === 'pdf' ? self::PDF : base64_decode(['png' => self::PNG, 'jpeg' => self::JPEG, 'webp' => self::WEBP][$type]);
    }

    private function file(string $name, string $content, int $error = UPLOAD_ERR_OK): UploadedFile
    {
        $path = $this->directory.'/in/'.bin2hex(random_bytes(8));
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, null, $error, true);
    }

    private function rejected(mixed $files, string $field): void
    {
        try {
            $this->uploads->inspect($files);
            $this->fail("Files must be rejected at $field.");
        } catch (ValidationException $error) {
            $this->assertArrayHasKey($field, $error->errors());
        }
        $this->assertDirectoryDoesNotExist($this->directory.'/disk');
    }

    public function test_disk_is_private_dedicated_and_never_served(): void
    {
        $disk = config('filesystems.disks.visa_attachments');
        $this->assertSame(['local', 'private', false, true], [$disk['driver'], $disk['visibility'], $disk['serve'], $disk['throw']]);
        $this->assertArrayNotHasKey('url', $disk);
        $original = require config_path('filesystems.php');
        $root = $original['disks']['visa_attachments']['root'];
        $this->assertSame(storage_path('app/visa-private'), $root);
        $this->assertNotSame($original['disks']['local']['root'], $root);
        $this->assertStringNotContainsString(rtrim($original['disks']['local']['root'], '/\\').DIRECTORY_SEPARATOR, $root.DIRECTORY_SEPARATOR);
        $this->assertNotContains($root, array_values($original['links']));
    }

    public function test_each_accepted_type_is_described_in_order_without_storing(): void
    {
        $files = [
            $this->file('جواز السفر.JPG', self::bytes('jpeg')), $this->file('../../photo.png', self::bytes('png')),
            $this->file('scan.webp', self::bytes('webp')), $this->file('C:\\docs\\طلب (1).pdf', self::bytes('pdf')),
        ];
        $inspected = $this->uploads->inspect($files);

        $this->assertSame(['جواز السفر.JPG', 'photo.png', 'scan.webp', 'طلب (1).pdf'], array_column($inspected, 'original_name'));
        $this->assertSame(['جواز_السفر.jpg', 'photo.png', 'scan.webp', 'طلب_1.pdf'], array_column($inspected, 'safe_name'));
        $this->assertSame(['image/jpeg', 'image/png', 'image/webp', 'application/pdf'], array_column($inspected, 'mime_type'));
        foreach (['jpeg', 'png', 'webp', 'pdf'] as $index => $type) {
            $this->assertSame(strlen(self::bytes($type)), $inspected[$index]['size_bytes']);
            $this->assertSame(hash('sha256', self::bytes($type)), $inspected[$index]['sha256']);
        }
        $this->assertDirectoryDoesNotExist($this->directory.'/disk');
    }

    public function test_ten_files_are_accepted_and_eleven_are_not(): void
    {
        $ten = array_map(fn (int $n): UploadedFile => $this->file("p$n.png", self::bytes('png')), range(1, 10));
        $this->assertCount(10, $this->uploads->inspect($ten));
        $this->rejected([...$ten, $this->file('p11.png', self::bytes('png'))], 'attachments');
    }

    public function test_size_limit_is_ten_mebibytes_measured_on_the_real_bytes(): void
    {
        $max = $this->sizedPdf('max.pdf', VisaPendingUploads::MAX_BYTES);
        $big = $this->sizedPdf('big.pdf', VisaPendingUploads::MAX_BYTES + 1);
        $this->assertSame(VisaPendingUploads::MAX_BYTES, $this->uploads->inspect([$max])[0]['size_bytes']);
        $this->rejected([$big], 'attachments.0');
        $this->rejected([$this->file('empty.pdf', '')], 'attachments.0');
    }

    private function sizedPdf(string $name, int $size): UploadedFile
    {
        // Grow the on-disk fixture without allocating a full-size PHP string.
        $file = $this->file($name, self::bytes('pdf'));
        $handle = fopen($file->getPathname(), 'r+b');
        $this->assertIsResource($handle);
        try {
            $this->assertTrue(ftruncate($handle, $size));
        } finally {
            fclose($handle);
        }

        return $file;
    }

    public static function invalidSets(): array
    {
        return [
            'no files' => [fn () => [], 'attachments'],
            'not a list' => [fn ($test) => ['a' => $test->file('a.png', self::bytes('png'))], 'attachments'],
            'not an upload' => [fn () => ['/etc/passwd'], 'attachments.0'],
            'partial upload' => [fn ($test) => [$test->file('a.png', self::bytes('png'), UPLOAD_ERR_PARTIAL)], 'attachments.0'],
            'png named pdf' => [fn ($test) => [$test->file('a.pdf', self::bytes('png'))], 'attachments.0'],
            'pdf named jpg' => [fn ($test) => [$test->file('a.jpg', self::bytes('pdf'))], 'attachments.0'],
            'text named png' => [fn ($test) => [$test->file('a.png', 'plain text')], 'attachments.0'],
            'broken jpeg' => [fn ($test) => [$test->file('a.jpg', "\xFF\xD8\xFF\xE0".str_repeat("\0", 32))], 'attachments.0'],
            'gif' => [fn ($test) => [$test->file('a.gif', base64_decode('R0lGODlhAQABAAAAACw='))], 'attachments.0'],
            'no extension' => [fn ($test) => [$test->file('scan', self::bytes('png'))], 'attachments.0'],
            'control character name' => [fn ($test) => [$test->file("a\u{0007}.png", self::bytes('png'))], 'attachments.0'],
            'bidi spoofed name' => [fn ($test) => [$test->file("a\u{202E}gnp.pdf", self::bytes('pdf'))], 'attachments.0'],
            'second invalid' => [fn ($test) => [$test->file('a.png', self::bytes('png')), $test->file('b.png', 'x')], 'attachments.1'],
        ];
    }

    #[DataProvider('invalidSets')]
    public function test_invalid_files_are_rejected_before_any_storage(callable $files, string $field): void
    {
        $this->rejected($files($this), $field);
    }

    public function test_stage_copies_exact_bytes_under_random_keys_and_discard_removes_only_own_keys(): void
    {
        $inspected = $this->uploads->inspect([$this->file('a.png', self::bytes('png')), $this->file('b.pdf', self::bytes('pdf'))]);
        $keys = $this->uploads->stage($inspected);
        $disk = Storage::disk(VisaPendingUploads::DISK);

        $this->assertCount(2, $keys);
        $this->assertNotSame($keys[0], $keys[1]);
        foreach ($keys as $index => $key) {
            $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $key);
            $this->assertSame($inspected[$index]['sha256'], hash_file('sha256', $disk->path($key)));
        }
        $disk->put('other', 'kept');
        $this->uploads->discard([$keys[0]]);
        $remaining = $disk->files();
        sort($remaining);
        $expected = [$keys[1], 'other'];
        sort($expected);
        $this->assertSame($expected, $remaining);
        $this->uploads->discard([$keys[1], $keys[1]]);
        $this->assertSame(['other'], $disk->files());

        $this->expectException(RuntimeException::class);
        $this->uploads->discard(['../other']);
    }

    public function test_failed_staging_removes_its_partial_keys_and_keeps_the_original_error(): void
    {
        $inspected = $this->uploads->inspect([$this->file('a.png', self::bytes('png')), $this->file('b.png', self::bytes('png'))]);
        $inspected[1]['sha256'] = str_repeat('0', 64);
        try {
            $this->uploads->stage($inspected);
            $this->fail('A changed staged file must fail.');
        } catch (RuntimeException $error) {
            $this->assertSame('Staged file content changed during upload.', $error->getMessage());
        }
        $this->assertSame([], Storage::disk(VisaPendingUploads::DISK)->files());
    }
}
