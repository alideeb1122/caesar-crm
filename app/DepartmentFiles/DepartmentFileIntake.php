<?php

namespace App\DepartmentFiles;

use finfo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * D-210 intake for administrative files: DOCX/XLSX/PPTX and PDF/JPG/JPEG/PNG/WEBP up to 10MB, checked by real content, never
 * by extension alone. Office files must be plain OOXML packages of the named kind without macros, ActiveX or encryption; ZIP
 * archives, executables and macro formats are refused. Accepted bytes are staged on the private disk under a server key and
 * recorded as pending_scan by the caller; nothing here makes a file usable.
 */
final class DepartmentFileIntake
{
    public const DISK = 'department_files';

    public const DOCX = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    public const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    public const PPTX = 'application/vnd.openxmlformats-officedocument.presentationml.presentation';

    /** Extension => stored content type. */
    public const TYPES = [
        'pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp',
        'docx' => self::DOCX, 'xlsx' => self::XLSX, 'pptx' => self::PPTX,
    ];

    /** The office kinds an editor may open once its live support is proven. */
    public const EDITABLE = [self::DOCX, self::XLSX, self::PPTX];

    /** Office kind => [main part, main part content type]. */
    private const OOXML = [
        self::DOCX => ['word/document.xml', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml'],
        self::XLSX => ['xl/workbook.xml', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml'],
        self::PPTX => ['ppt/presentation.xml', 'application/vnd.openxmlformats-officedocument.presentationml.presentation.main+xml'],
    ];

    private const IMAGE_TYPES = ['image/jpeg' => IMAGETYPE_JPEG, 'image/png' => IMAGETYPE_PNG, 'image/webp' => IMAGETYPE_WEBP];

    /** Bounds on an office package's directory, so a small upload cannot expand without limit when it is read later. */
    private const ZIP_MAX_ENTRIES = 2000;

    private const ZIP_MAX_EXPANDED = 104857600;

    /**
     * One uploaded file, validated without storing anything.
     *
     * @return array{path: string, original_name: string, mime_type: string, size_bytes: int, sha256: string}
     */
    public function inspectUpload(mixed $file, string $field = 'file'): array
    {
        if (! $file instanceof UploadedFile || ! $file->isValid() || ($path = $file->getRealPath()) === false) {
            throw ValidationException::withMessages([$field => __('department_files.file_invalid')]);
        }
        $name = $this->originalName($file->getClientOriginalName());
        $inspected = $name === null ? null : $this->inspectPath($path, $name);
        if ($inspected === null) {
            $size = filesize($path);
            throw ValidationException::withMessages([$field => $size === false || $size < 1 || $size > config('department_files.max_bytes')
                ? __('department_files.file_size') : __('department_files.file_type')]);
        }

        return $inspected;
    }

    /**
     * A local file under the D-210 rules, or null when it is refused. $expected, when given, must be the detected type too
     * (an editor save must stay the kind it was opened as).
     */
    public function inspectPath(string $path, string $name, ?string $expected = null): ?array
    {
        $size = filesize($path);
        $mime = self::TYPES[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? null;
        if ($size === false || $size < 1 || $size > config('department_files.max_bytes') || $mime === null
            || ($expected !== null && $expected !== $mime) || ! $this->contentMatches($path, $mime)) {
            return null;
        }

        return ['path' => $path, 'original_name' => $name, 'mime_type' => $mime, 'size_bytes' => $size, 'sha256' => hash_file('sha256', $path)];
    }

    /** Copies an inspected file to the private disk under a new server key and proves the copy; returns the key. */
    public function stage(array $inspected): string
    {
        $disk = Storage::disk(self::DISK);
        $key = bin2hex(random_bytes(32));
        try {
            $stream = fopen($inspected['path'], 'rb');
            if ($stream === false) {
                throw new RuntimeException('Administrative file could not be read for staging.');
            }
            try {
                $disk->writeStream($key, $stream);
            } finally {
                fclose($stream);
            }
            if (hash_file('sha256', $disk->path($key)) !== $inspected['sha256']) {
                throw new RuntimeException('Staged administrative file changed during upload.');
            }
        } catch (Throwable $error) {
            $this->discardAfterFailure($key, $error);
        }

        return $key;
    }

    /** The private path of a stored key, after proving the key shape. */
    public function path(string $key): string
    {
        if (preg_match('/\A[0-9a-f]{64}\z/', $key) !== 1) {
            throw new RuntimeException('Refusing an administrative file key not produced by intake.');
        }

        return Storage::disk(self::DISK)->path($key);
    }

    /** Whether the stored bytes still match the recorded size and hash; a missing or changed copy is never served or scanned. */
    public function intact(object $version): bool
    {
        $path = $this->path($version->storage_key);

        return is_file($path) && filesize($path) === (int) $version->size_bytes && hash_equals($version->sha256, (string) hash_file('sha256', $path));
    }

    /** Removes a staged key that no version row references; a cleanup failure is reported, never thrown. */
    public function discard(string $key): void
    {
        try {
            $disk = Storage::disk(self::DISK);
            if (preg_match('/\A[0-9a-f]{64}\z/', $key) === 1 && $disk->exists($key)) {
                $disk->delete($key);
            }
        } catch (Throwable $cleanup) {
            report($cleanup);
        }
    }

    /** Cleanup after a failed save never replaces the original error. */
    public function discardAfterFailure(string $key, Throwable $original): never
    {
        $this->discard($key);

        throw $original;
    }

    /**
     * A blank DOCX or XLSX package for "create within the department", written to a temporary file. PPTX has no blank template: a
     * valid empty presentation needs a full master, layout and theme set, so presentations are uploaded instead.
     */
    public function blank(string $mime): string
    {
        $parts = match ($mime) {
            self::DOCX => [
                '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="'.self::OOXML[self::DOCX][1].'"/></Types>',
                '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>',
                'word/document.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p/></w:body></w:document>',
            ],
            self::XLSX => [
                '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="'.self::OOXML[self::XLSX][1].'"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>',
                '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
                'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Sheet1" sheetId="1" r:id="rId1"/></sheets></workbook>',
                'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>',
                'xl/worksheets/sheet1.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData/></worksheet>',
            ],
            default => throw new RuntimeException('No blank template for this type.'),
        };
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('The zip extension is required to create office files.');
        }
        $path = tempnam(sys_get_temp_dir(), 'crm-blank-');
        $zip = new ZipArchive;
        if ($path === false || $zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('A blank office file could not be created.');
        }
        foreach ($parts as $name => $xml) {
            $zip->addFromString($name, $xml);
        }
        $zip->close();

        return $path;
    }

    private function originalName(string $name): ?string
    {
        $base = preg_replace('/[\p{C}]+/u', '', basename(str_replace('\\', '/', $name)));
        $base = is_string($base) ? trim($base) : '';

        return $base === '' || $base === '.' || $base === '..' || mb_strlen($base, 'UTF-8') > 255 ? null : $base;
    }

    private function contentMatches(string $path, string $mime): bool
    {
        $detected = (new finfo(FILEINFO_MIME_TYPE))->file($path);
        if ($mime === 'application/pdf') {
            $handle = fopen($path, 'rb');
            $head = $handle === false ? false : fread($handle, 5);
            if ($handle !== false) {
                fclose($handle);
            }

            return $detected === 'application/pdf' && $head === '%PDF-';
        }
        if (isset(self::IMAGE_TYPES[$mime])) {
            $image = @getimagesize($path);

            return $detected === $mime && is_array($image) && $image[2] === self::IMAGE_TYPES[$mime] && $image[0] > 0 && $image[1] > 0;
        }

        // libmagic names a package by its content types when it can, or only as a ZIP; the package itself decides.
        return in_array($detected, [$mime, 'application/zip', 'application/octet-stream'], true) && $this->ooxmlMatches($path, $mime);
    }

    private function ooxmlMatches(string $path, string $mime): bool
    {
        if (! class_exists(ZipArchive::class)) {
            return false;
        }
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return false;
        }
        try {
            if ($zip->numFiles < 1 || $zip->numFiles > self::ZIP_MAX_ENTRIES) {
                return false;
            }
            $expanded = 0;
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $entry = $zip->statIndex($index);
                if ($entry === false) {
                    return false;
                }
                $name = strtolower((string) $entry['name']);
                $expanded += (int) $entry['size'];
                // Macro projects and ActiveX controls are refused even inside a package that names a plain type.
                if (($entry['encryption_method'] ?? 0) !== 0 || $expanded > self::ZIP_MAX_EXPANDED || str_starts_with($name, '/')
                    || str_contains($name, '..') || str_ends_with($name, 'vbaproject.bin') || str_contains($name, 'activex')) {
                    return false;
                }
            }
            [$main, $contentType] = self::OOXML[$mime];
            $types = $zip->getFromName('[Content_Types].xml');

            return $zip->locateName($main) !== false && is_string($types) && strlen($types) <= 1048576 && str_contains($types, $contentType)
                && stripos($types, 'macroEnabled') === false && stripos($types, 'vbaProject') === false;
        } finally {
            $zip->close();
        }
    }
}
