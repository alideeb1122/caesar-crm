<?php

namespace Tests\Unit;

use App\Reservations\TicketPendingUploads;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use RuntimeException;
use Tests\TestCase;

/** Real uploaded-file fixtures on a disposable private disk root; no database and no mocked intake. */
#[RequiresPhpExtension('intl')]
#[RequiresPhpExtension('fileinfo')]
class TicketPendingUploadsTest extends TestCase
{
    public const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    public const JPEG = '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=';

    public const WEBP = 'UklGRhoAAABXRUJQVlA4TA0AAAAvAAAAEAcQERGIiP4HAA==';

    public const PDF = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";

    private string $directory;

    private TicketPendingUploads $uploads;

    public static function bytes(string $type): string
    {
        return $type === 'pdf' ? self::PDF : base64_decode(['png' => self::PNG, 'jpeg' => self::JPEG, 'webp' => self::WEBP][$type]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/crm-ticket-uploads-'.bin2hex(random_bytes(8));
        mkdir($this->directory.'/in', 0700, true);
        config()->set('filesystems.disks.reservation_attachments.root', $this->directory.'/disk');
        Storage::forgetDisk(TicketPendingUploads::DISK);
        $this->uploads = app(TicketPendingUploads::class);
    }

    protected function tearDown(): void
    {
        Storage::forgetDisk(TicketPendingUploads::DISK);
        (new Filesystem)->deleteDirectory($this->directory);
        parent::tearDown();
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
            $this->fail('The files must be refused.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey($field, $error->errors(), json_encode($error->errors(), JSON_UNESCAPED_UNICODE));
        }
        $this->assertSame([], Storage::disk(TicketPendingUploads::DISK)->allFiles());
    }

    public function test_every_allowed_type_is_inspected_in_order_with_canonical_safe_names_and_hashes(): void
    {
        $files = [$this->file('تذكرة سفر.JPEG', self::bytes('jpeg')), $this->file('b.png', self::bytes('png')), $this->file('c.webp', self::bytes('webp')), $this->file('e-ticket (1).pdf', self::bytes('pdf'))];

        $inspected = $this->uploads->inspect($files);
        $this->assertSame(['تذكرة سفر.JPEG', 'b.png', 'c.webp', 'e-ticket (1).pdf'], array_column($inspected, 'original_name'));
        $this->assertSame(['تذكرة_سفر.jpg', 'b.png', 'c.webp', 'e-ticket_1.pdf'], array_column($inspected, 'safe_name'));
        $this->assertSame(['image/jpeg', 'image/png', 'image/webp', 'application/pdf'], array_column($inspected, 'mime_type'));
        $this->assertSame(hash('sha256', self::bytes('png')), $inspected[1]['sha256']);
        $this->assertSame(strlen(self::bytes('pdf')), $inspected[3]['size_bytes']);
        $this->assertSame([], Storage::disk(TicketPendingUploads::DISK)->allFiles(), 'Inspection stores nothing.');

        // Symfony keeps only the last path component of a client name, so a submitted folder path never reaches the record.
        $this->assertSame(['a.png', 'b.png'], array_column($this->uploads->inspect([$this->file('dir/a.png', self::bytes('png')), $this->file('..\\b.png', self::bytes('png'))]), 'original_name'));
    }

    public function test_count_and_list_shape_are_enforced(): void
    {
        $this->rejected([], 'attachments');
        $this->rejected(null, 'attachments');
        $this->rejected($this->file('a.png', self::bytes('png')), 'attachments');
        $this->rejected(['x' => $this->file('a.png', self::bytes('png'))], 'attachments');
        // The direct intake never skips empty or nested entries; only the HTTP layer drops empty native controls.
        $this->rejected([null], 'attachments.0');
        $this->rejected([[$this->file('a.png', self::bytes('png'))]], 'attachments.0');
        $this->rejected(array_map(fn () => $this->file('a.png', self::bytes('png')), range(1, 11)), 'attachments');
        $this->assertCount(10, $this->uploads->inspect(array_map(fn () => $this->file('a.png', self::bytes('png')), range(1, 10))));
    }

    #[DataProvider('badFiles')]
    public function test_bad_files_are_refused_on_their_position(string $name, string $content, int $error): void
    {
        $this->rejected([$this->file('ok.png', self::bytes('png')), $this->file($name, $content, $error)], 'attachments.1');
    }

    public static function badFiles(): array
    {
        return [
            'empty' => ['a.png', '', UPLOAD_ERR_OK],
            'too large' => ['a.pdf', '%PDF-'.str_repeat('x', TicketPendingUploads::MAX_BYTES), UPLOAD_ERR_OK],
            'partial upload' => ['a.png', base64_decode(self::PNG), UPLOAD_ERR_PARTIAL],
            'spoofed extension' => ['a.pdf', base64_decode(self::PNG), UPLOAD_ERR_OK],
            'png named jpg' => ['a.jpg', base64_decode(self::PNG), UPLOAD_ERR_OK],
            'text named pdf' => ['a.pdf', 'not a pdf at all', UPLOAD_ERR_OK],
            'truncated png' => ['a.png', substr(base64_decode(self::PNG), 0, 16), UPLOAD_ERR_OK],
            'html' => ['a.png', '<html><script></script></html>', UPLOAD_ERR_OK],
            'no extension' => ['ticket', base64_decode(self::PNG), UPLOAD_ERR_OK],
            'dot only' => ['..', base64_decode(self::PNG), UPLOAD_ERR_OK],
            'bidi override' => ["a\u{202E}gnp.png", base64_decode(self::PNG), UPLOAD_ERR_OK],
            'control character' => ["a\x07.png", base64_decode(self::PNG), UPLOAD_ERR_OK],
            'invalid utf8' => ["a\xff.png", base64_decode(self::PNG), UPLOAD_ERR_OK],
            'too long' => [str_repeat('أ', 252).'.png', base64_decode(self::PNG), UPLOAD_ERR_OK],
        ];
    }

    public function test_staging_writes_private_hash_checked_copies_and_discard_removes_only_given_keys(): void
    {
        $inspected = $this->uploads->inspect([$this->file('a.png', self::bytes('png')), $this->file('b.pdf', self::bytes('pdf'))]);
        $staged = $this->uploads->stage($inspected);
        $this->assertSame(['local', false], [$staged['storage_backend'], $staged['storage_offload']], 'B2 is off by default.');
        $keys = $staged['storage_keys'];

        $this->assertCount(2, $keys);
        $disk = Storage::disk(TicketPendingUploads::DISK);
        foreach ($keys as $index => $key) {
            $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $key);
            $this->assertSame($inspected[$index]['sha256'], hash('sha256', $disk->get($key)));
        }
        $this->assertStringStartsWith(realpath($this->directory), realpath($disk->path($keys[0])));
        $this->assertFalse(config('filesystems.disks.reservation_attachments.serve'));

        $this->uploads->discard([$keys[0]], 'local');
        $this->assertSame([$keys[1]], $disk->allFiles());
        try {
            $this->uploads->discard(['../outside'], 'local');
            $this->fail('Foreign keys must be refused.');
        } catch (RuntimeException $error) {
            $this->assertSame('Refusing to discard a key not produced by ticket intake.', $error->getMessage());
        }
    }

    public function test_a_changed_or_unreadable_source_fails_staging_and_removes_every_copy_of_the_call(): void
    {
        $inspected = $this->uploads->inspect([$this->file('a.png', self::bytes('png')), $this->file('b.png', self::bytes('png'))]);
        file_put_contents($inspected[1]['path'], self::bytes('pdf'));
        try {
            $this->uploads->stage($inspected);
            $this->fail('A changed source must fail staging.');
        } catch (RuntimeException $error) {
            $this->assertSame('Staged ticket file content changed during upload.', $error->getMessage());
        }
        $this->assertSame([], Storage::disk(TicketPendingUploads::DISK)->allFiles());

        $inspected = $this->uploads->inspect([$this->file('a.png', self::bytes('png')), $this->file('b.png', self::bytes('png'))]);
        unlink($inspected[1]['path']);
        try {
            @$this->uploads->stage($inspected);
            $this->fail('An unreadable source must fail staging.');
        } catch (RuntimeException $error) {
            $this->assertSame('Uploaded ticket file could not be read for staging.', $error->getMessage());
        }
        $this->assertSame([], Storage::disk(TicketPendingUploads::DISK)->allFiles());
    }
}
