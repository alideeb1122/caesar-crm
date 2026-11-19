<?php

namespace Tests\Unit;

use App\DepartmentFiles\DepartmentFileIntake;
use App\DepartmentFiles\OnlyOfficeEditor;
use App\DepartmentFiles\OnlyOfficeJwt;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use ZipArchive;

/**
 * FIN-WORKSPACE D-210 intake on synthetic files: real content decides, macros/ActiveX/encryption/plain ZIP are refused, and the
 * signed ONLYOFFICE token contract holds. No database; the private disk is a temporary fake.
 */
class DepartmentFileIntakeTest extends TestCase
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    private array $temporary = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (! class_exists(ZipArchive::class)) {
            $this->markTestSkipped('The zip extension is required for office package checks (CI has it; enable php_zip locally).');
        }
        Storage::fake(DepartmentFileIntake::DISK);
    }

    protected function tearDown(): void
    {
        foreach ($this->temporary as $path) {
            @unlink($path);
        }
        parent::tearDown();
    }

    private function file(string $bytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'dfi-');
        file_put_contents($path, $bytes);

        return $this->temporary[] = $path;
    }

    /** A copy of the blank package with extra entries or replaced parts. */
    private function package(string $mime, array $parts): string
    {
        $intake = app(DepartmentFileIntake::class);
        $path = $this->temporary[] = $intake->blank($mime);
        $zip = new ZipArchive;
        $zip->open($path);
        foreach ($parts as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return $path;
    }

    public function test_blank_office_packages_and_real_pdf_and_image_content_are_accepted_as_their_own_kind(): void
    {
        $intake = app(DepartmentFileIntake::class);
        $docx = $this->temporary[] = $intake->blank(DepartmentFileIntake::DOCX);
        $xlsx = $this->temporary[] = $intake->blank(DepartmentFileIntake::XLSX);
        $this->assertSame(DepartmentFileIntake::DOCX, $intake->inspectPath($docx, 'تقرير.docx')['mime_type']);
        $this->assertSame(DepartmentFileIntake::XLSX, $intake->inspectPath($xlsx, 'report.xlsx', DepartmentFileIntake::XLSX)['mime_type']);
        $this->assertNull($intake->inspectPath($docx, 'report.xlsx'), 'A word package named as a workbook is refused.');
        $this->assertNull($intake->inspectPath($xlsx, 'report.xlsx', DepartmentFileIntake::DOCX), 'An editor save must stay the opened kind.');
        $pdf = $this->file("%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
        $this->assertSame('application/pdf', $intake->inspectPath($pdf, 'statement.pdf')['mime_type']);
        $png = $this->file(base64_decode(self::PNG));
        $this->assertSame('image/png', $intake->inspectPath($png, 'receipt.png')['mime_type']);
        $this->assertNull($intake->inspectPath($png, 'receipt.jpg'), 'The extension must match the real content.');
        $this->assertNull($intake->inspectPath($pdf, 'statement.png'));
        $this->expectException(\RuntimeException::class);
        $intake->blank(DepartmentFileIntake::PPTX);
    }

    public function test_macros_activex_plain_zip_executables_and_size_are_refused(): void
    {
        $intake = app(DepartmentFileIntake::class);
        $macro = $this->package(DepartmentFileIntake::DOCX, ['word/vbaProject.bin' => 'VBA']);
        $activeX = $this->package(DepartmentFileIntake::DOCX, ['word/activeX/activeX1.xml' => '<ax/>']);
        $macroType = $this->package(DepartmentFileIntake::DOCX, ['[Content_Types].xml' => '<Types><Override PartName="/word/document.xml" ContentType="application/vnd.ms-word.document.macroEnabled.main+xml"/></Types>']);
        $zip = $this->temporary[] = tempnam(sys_get_temp_dir(), 'dfi-zip-');
        $archive = new ZipArchive;
        $archive->open($zip, ZipArchive::OVERWRITE);
        $archive->addFromString('readme.txt', 'not an office file');
        $archive->close();
        foreach (['macro' => [$macro, 'a.docx'], 'activex' => [$activeX, 'a.docx'], 'macro content type' => [$macroType, 'a.docx'], 'plain zip' => [$zip, 'a.docx'],
            'zip named as zip' => [$zip, 'a.zip'], 'executable' => [$this->file("MZ\x90\x00".str_repeat("\x00", 60)), 'tool.pdf'], 'docm' => [$macro, 'a.docm'],
            'script' => [$this->file('<?php echo 1;'), 'x.png']] as $case => [$path, $name]) {
            $this->assertNull($intake->inspectPath($path, $name), $case);
        }
        config()->set('department_files.max_bytes', 10);
        $this->assertNull($intake->inspectPath($this->file("%PDF-1.4\n".str_repeat('x', 20)), 'big.pdf'));
    }

    public function test_upload_errors_name_the_field_and_staging_keeps_bytes_private_under_a_server_key(): void
    {
        $intake = app(DepartmentFileIntake::class);
        try {
            $intake->inspectUpload(new UploadedFile($this->file('plain text'), 'notes.txt', null, UPLOAD_ERR_OK, true));
            $this->fail('A text file is not an accepted type.');
        } catch (ValidationException $error) {
            $this->assertSame([__('department_files.file_type')], $error->errors()['file']);
        }
        $pdf = $intake->inspectUpload(new UploadedFile($this->file("%PDF-1.7\n%%EOF\n"), '../../كشف حساب.pdf', null, UPLOAD_ERR_OK, true));
        $this->assertSame('كشف حساب.pdf', $pdf['original_name'], 'Only the base name is kept.');
        $key = $intake->stage($pdf);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $key);
        $this->assertTrue(Storage::disk(DepartmentFileIntake::DISK)->exists($key));
        $this->assertTrue($intake->intact((object) ['storage_key' => $key, 'size_bytes' => $pdf['size_bytes'], 'sha256' => $pdf['sha256']]));
        $this->assertFalse($intake->intact((object) ['storage_key' => $key, 'size_bytes' => $pdf['size_bytes'], 'sha256' => str_repeat('0', 64)]));
        $intake->discard($key);
        $this->assertFalse(Storage::disk(DepartmentFileIntake::DISK)->exists($key));
        $this->expectException(\RuntimeException::class);
        $intake->path('../escape');
    }

    public function test_onlyoffice_is_off_by_default_and_tokens_are_hs256_only(): void
    {
        $this->assertFalse(app(OnlyOfficeEditor::class)->enabled());
        config()->set('department_files.onlyoffice', ['enabled' => true, 'server_url' => 'https://docs.example.test', 'jwt_secret' => 'short', 'session_minutes' => 240]);
        $this->assertFalse(app(OnlyOfficeEditor::class)->enabled(), 'A weak secret keeps the editor off.');
        config()->set('department_files.onlyoffice.jwt_secret', str_repeat('s', 40));
        $this->assertTrue(app(OnlyOfficeEditor::class)->enabled());
        $this->assertTrue(app(OnlyOfficeEditor::class)->supports(DepartmentFileIntake::XLSX));
        $this->assertFalse(app(OnlyOfficeEditor::class)->supports('application/pdf'));

        $secret = str_repeat('s', 40);
        $token = OnlyOfficeJwt::encode(['key' => 'abc', 'status' => 2], $secret);
        $this->assertSame(['key' => 'abc', 'status' => 2], OnlyOfficeJwt::decode($token, $secret));
        $this->assertNull(OnlyOfficeJwt::decode($token, str_repeat('t', 40)));
        [$header, $payload] = explode('.', $token);
        $forged = rtrim(strtr(base64_encode('{"alg":"none","typ":"JWT"}'), '+/', '-_'), '=').'.'.$payload.'.';
        $this->assertNull(OnlyOfficeJwt::decode($forged, $secret));
        $tampered = $header.'.'.rtrim(strtr(base64_encode('{"key":"abc","status":4}'), '+/', '-_'), '=').'.'.explode('.', $token)[2];
        $this->assertNull(OnlyOfficeJwt::decode($tampered, $secret));
        $this->assertNull(OnlyOfficeJwt::decode(OnlyOfficeJwt::encode(['exp' => time() - 10], $secret), $secret));
        $this->assertNull(OnlyOfficeJwt::decode('not-a-token', $secret));
    }
}
