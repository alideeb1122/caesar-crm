<?php

declare(strict_types=1);
use App\Attendance\Exports\AttendanceExportSnapshot;
use App\Attendance\Exports\AttendancePdfRenderer;
use App\Attendance\Exports\AttendanceXlsxRenderer;
use Composer\Autoload\ClassLoader;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use OpenSpout\Writer\XLSX\Writer;
use setasign\Fpdi\PdfParser\PdfParser;
use setasign\Fpdi\PdfParser\StreamReader;
use setasign\Fpdi\PdfReader\PdfReader;

/*
 * ATT6-BUNDLE-COMPAT: trusted synthetic build QA of the attendance exports inside a freshly extracted release tree (the
 * NEW_PRIVATE_SCRATCH that check-bundle.php produced), never a live path. It boots that tree's own Laravel and vendor,
 * writes one named synthetic daily snapshot with its AttendanceExportSnapshot::write, and renders and inspects the PDF and
 * XLSX in Arabic and English. No database, session, mail or request is used. Only the tree's missing runtime directories
 * are created; a tree that already holds runtime state is refused, and nothing is deleted. Outputs stay in that scratch.
 */

if (PHP_SAPI !== 'cli' || count($argv) !== 2 || ! class_exists(ZipArchive::class)) {
    file_put_contents('php://stderr', "Usage: PHP with zip check-attendance-export-runtime.php EXTRACTED_PRIVATE_SCRATCH\n");
    exit(64);
}

function attendanceRuntimeRoot(string $root): string
{
    $root = str_replace('\\', '/', $root);
    $canonical = realpath($root);
    if ($canonical === false || str_replace('\\', '/', $canonical) !== $root || is_link($root) || ! is_dir($root)) {
        throw new RuntimeException('The verification root must be an existing canonical directory.');
    }
    foreach (['artisan', 'bootstrap/app.php', 'vendor/autoload.php', 'public/ui/vuexy/brand/IBMPlexSansArabic-Regular.ttf'] as $required) {
        if (is_link($root.'/'.$required) || ! is_file($root.'/'.$required)) {
            throw new RuntimeException('The verification root is not an extracted release tree.');
        }
    }
    foreach (['storage', 'bootstrap/cache', '.env'] as $state) {
        if (file_exists($root.'/'.$state) || is_link($root.'/'.$state)) {
            throw new RuntimeException('The verification root already holds runtime state.');
        }
    }

    return $root;
}

/** The disposable runtime directories and cache locations of the extracted tree only; nothing outside it is written. */
function attendanceRuntimeState(string $root): void
{
    foreach (['storage', 'storage/app', 'storage/framework', 'storage/framework/cache', 'storage/framework/cache/data', 'storage/framework/sessions',
        'storage/framework/views', 'storage/logs', 'bootstrap/cache'] as $directory) {
        if (! mkdir($root.'/'.$directory, 0700)) {
            throw new RuntimeException('Cannot create the verification runtime directories.');
        }
    }
    $environment = ['APP_BASE_PATH' => $root, 'LARAVEL_STORAGE_PATH' => $root.'/storage',
        'APP_CONFIG_CACHE' => 'bootstrap/cache/config.php', 'APP_SERVICES_CACHE' => 'bootstrap/cache/services.php',
        'APP_PACKAGES_CACHE' => 'bootstrap/cache/packages.php', 'APP_ROUTES_CACHE' => 'bootstrap/cache/routes-v7.php',
        'APP_EVENTS_CACHE' => 'bootstrap/cache/events.php', 'VIEW_COMPILED_PATH' => $root.'/storage/framework/views',
        'LOG_CHANNEL' => 'null', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array'];
    foreach ($environment as $name => $value) {
        putenv($name.'='.$value);
        $_ENV[$name] = $_SERVER[$name] = $value;
    }
}

/** Every loaded PHP file, so the Laravel and vendor classes under test, must come from the extracted tree. */
function attendanceRuntimeOrigins(string $root): void
{
    foreach ([ClassLoader::class, Application::class, Mpdf\Mpdf::class, Writer::class,
        AttendanceExportSnapshot::class, AttendancePdfRenderer::class, AttendanceXlsxRenderer::class] as $class) {
        if (! class_exists($class)) {
            throw new RuntimeException('A runtime class is missing: '.$class);
        }
    }
    foreach (get_included_files() as $file) {
        $file = str_replace('\\', '/', $file);
        if ($file !== str_replace('\\', '/', __FILE__) && ! str_starts_with($file, $root.'/')) {
            throw new RuntimeException('Code outside the extracted tree was loaded: '.$file);
        }
    }
}

/** A worked corrected day with an Arabic name and a hostile partial view, as named synthetic fixtures only. */
function attendanceRuntimeSnapshot(): string
{
    $user = fn (int $id, string $english, string $arabic, ?string $code = null): array => ['id' => $id, 'account_code' => $code ?? sprintf('EMP-%04d', $id),
        'display_name_ar' => $arabic, 'display_name_en' => $english];
    $department = ['id' => 3, 'code' => 'VISA', 'name_ar' => 'التأشيرات', 'name_en' => 'Visas', 'status' => 'active'];
    $movement = fn (int $id, int $userId, string $start, ?string $end, int $seconds): array => ['id' => $id, 'user_id' => $userId, 'department_id' => 3,
        'work_date' => '2026-10-04', 'session_type' => 'regular', 'status' => $end === null ? 'open' : 'completed', 'opened_at_utc' => $start, 'closed_at_utc' => $end,
        'auto_closed' => false, 'version' => 1, 'approved_seconds' => $seconds, 'adjusted' => false, 'original_work_date' => '2026-10-04',
        'original_opened_at_utc' => $start, 'original_closed_at_utc' => $end, 'auto_closed_at_utc' => null];
    $day = fn (int $id, string $status, int $regular, ?int $required, array $sessions): array => ['status' => $status, 'user_id' => $id, 'work_date' => '2026-10-04',
        'day_closed' => true, 'requirement_known' => $required !== null, 'required_regular_seconds' => $required, 'day_exempt' => $required === null ? null : false,
        'proven_department_id' => null, 'regular_seconds' => $regular, 'overtime_seconds' => 0, 'remaining_regular_seconds' => $required === null ? null : max(0, $required - $regular),
        'regular_deficit_seconds' => $required === null ? null : max(0, $required - $regular), 'open_sessions' => 0, 'pending_review_sessions' => 0, 'sessions' => $sessions];
    $rows = [
        ['day' => $day(7, 'complete', 28800, 28800, [$movement(1, 7, '2026-10-04 05:00:00.000000', '2026-10-04 13:00:00.000000', 28800)]),
            'names' => ['user' => $user(7, 'Samer Probe', 'سامر'), 'departments' => [3 => $department]]],
        ['day' => $day(8, 'partial_view', 7200, null, [$movement(2, 8, '2026-10-04 06:00:00.000000', null, 0)]),
            'names' => ['user' => $user(8, '=HYPERLINK("http://evil.test/x","click")', '+SUM(1,2)'), 'departments' => [3 => $department]]],
    ];
    $meta = ['kind' => 'daily', 'work_date' => '2026-10-04', 'reader' => 'hr', 'department_id' => null, 'read_at_utc' => '2026-10-06 07:00:00.000000',
        'exported_by' => $user(2, 'Hala Probe', 'هالة', 'HR-0002'), 'scope_department' => null, 'rows' => count($rows)];

    return app(AttendanceExportSnapshot::class)->write('daily', function (callable $put) use ($rows, $meta): array {
        foreach ($rows as $row) {
            $put($row);
        }

        return $meta;
    });
}

function attendanceRuntimeExpect(bool $condition, string $failure): void
{
    if (! $condition) {
        throw new RuntimeException($failure);
    }
}

function attendanceRuntimePdf(string $path, string $locale): void
{
    $raw = file_get_contents($path);
    attendanceRuntimeExpect(is_string($raw) && str_starts_with($raw, '%PDF-') && preg_match('/%%EOF\s*\z/', $raw) === 1, 'The '.$locale.' PDF is not a complete PDF file.');
    foreach (['/BaseFont /MPDFAA+IBMPlexSansArabic-Regular', 'IBMPlexSansArabic-Bold', '/FontFile2', '/ToUnicode'] as $present) {
        attendanceRuntimeExpect(str_contains($raw, $present), 'The '.$locale.' PDF does not embed the brand font: '.$present);
    }
    foreach (['/URI', '/Launch', '/JavaScript', '/EmbeddedFile', '/GoToR', 'evil.test'] as $absent) {
        attendanceRuntimeExpect(! str_contains($raw, $absent), 'The '.$locale.' PDF holds a forbidden part: '.$absent);
    }
    $reader = new PdfReader(new PdfParser(StreamReader::createByFile($path)));
    attendanceRuntimeExpect($reader->getPageCount() === 1, 'The '.$locale.' PDF does not have its one page.');
    $page = $reader->getPage(1);
    [$width, $height] = $page->getWidthAndHeight();
    attendanceRuntimeExpect($width > $height && $page->getExternalLinks() === [], 'The '.$locale.' daily PDF is not a link-free A4 landscape page.');
    // mPDF's identity ToUnicode map makes each shown code its UTF-16BE unit; shaped Arabic is checked in the workbook instead.
    $string = '\((?:\\\\.|[^\\\\)])*\)|<[0-9A-Fa-f\s]*>';
    preg_match_all('/(\[(?:'.$string.'|[^\]])*\])\s*TJ|('.$string.')\s*Tj/s', $page->getContentStream(), $operators, PREG_SET_ORDER);
    $shown = '';
    foreach ($operators as $operator) {
        preg_match_all('/'.$string.'/s', $operator[1] !== '' ? $operator[1] : $operator[2], $parts);
        foreach ($parts[0] as $part) {
            $bytes = $part[0] === '<' ? hex2bin(preg_replace('/\s+/', '', substr($part, 1, -1))) : stripcslashes(substr($part, 1, -1));
            $shown .= mb_convert_encoding($bytes, 'UTF-8', 'UTF-16BE');
        }
    }
    $shown = preg_replace('/\s+/u', '', $shown);
    foreach (array_merge(['EMP-0007', 'EMP-0008', 'HR-0002'], $locale === 'en' ? ['Dailyreport', 'SamerProbe', '=HYPERLINK("http://evil.test/x","click")'] : []) as $text) {
        attendanceRuntimeExpect(str_contains($shown, $text), 'The '.$locale.' PDF does not show: '.$text);
    }
}

function attendanceRuntimeXlsx(string $path, string $locale): void
{
    $zip = new ZipArchive;
    attendanceRuntimeExpect($zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) === true, 'The '.$locale.' XLSX is not a ZIP package.');
    try {
        $names = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $names[] = $zip->getNameIndex($index);
        }
        foreach (['[Content_Types].xml', 'xl/workbook.xml', 'xl/styles.xml', 'xl/worksheets/sheet1.xml', 'xl/worksheets/sheet2.xml'] as $part) {
            attendanceRuntimeExpect(in_array($part, $names, true), 'The '.$locale.' XLSX lacks '.$part);
        }
        foreach ($names as $name) {
            attendanceRuntimeExpect(preg_match('~vbaProject|externalLink|activeX|embeddings|\.\.|\A/~i', $name) !== 1, 'The '.$locale.' XLSX holds a forbidden part: '.$name);
        }
        $workbook = new SimpleXMLElement($zip->getFromName('xl/workbook.xml'));
        $sheets = [];
        foreach ($workbook->sheets->sheet as $sheet) {
            $sheets[] = (string) $sheet['name'];
        }
        attendanceRuntimeExpect($sheets === [__('attendance_exports.sheets.summary', [], $locale), __('attendance_exports.sheets.details', [], $locale)],
            'The '.$locale.' XLSX sheets are not the summary and the details.');
        foreach ([1, 2] as $number) {
            $xml = $zip->getFromName('xl/worksheets/sheet'.$number.'.xml');
            attendanceRuntimeExpect(! str_contains($xml, '<f>') && ! str_contains($xml, '<f ') && ! str_contains($xml, '<hyperlink'), 'The '.$locale.' XLSX holds a formula or link.');
            $sheet = new SimpleXMLElement($xml);
            $rtl = in_array((string) $sheet->sheetViews->sheetView['rightToLeft'], ['1', 'true'], true);
            attendanceRuntimeExpect($rtl === ($locale === 'ar'), 'The '.$locale.' XLSX sheet '.$number.' has the wrong direction.');
        }
        $details = [];
        foreach ((new SimpleXMLElement($zip->getFromName('xl/worksheets/sheet2.xml')))->sheetData->row as $row) {
            foreach ($row->c as $cell) {
                $details[(string) $cell['r']] = [(string) $cell['t'], (string) $cell['t'] === 'inlineStr' ? (string) $cell->is->t : (string) $cell->v];
            }
        }
        $expected = ['A1' => __('attendance_ui.columns.person', [], $locale), 'A2' => ($locale === 'ar' ? 'سامر' : 'Samer Probe').' · EMP-0007',
            'B2' => $locale === 'ar' ? 'التأشيرات' : 'Visas', 'A3' => ($locale === 'ar' ? '+SUM(1,2)' : '=HYPERLINK("http://evil.test/x","click")').' · EMP-0008'];
        foreach ($expected as $reference => $text) {
            attendanceRuntimeExpect(($details[$reference] ?? null) === ['inlineStr', $text], 'The '.$locale.' XLSX cell '.$reference.' is not the literal text.');
        }
        attendanceRuntimeExpect(in_array($details['E2'][0] ?? null, ['', 'n'], true) && (float) $details['E2'][1] === 1.0, 'The '.$locale.' XLSX session count is not a typed number.');
    } finally {
        $zip->close();
    }
}

try {
    $root = attendanceRuntimeRoot($argv[1]);
    attendanceRuntimeState($root);
    require $root.'/vendor/autoload.php';
    $app = require $root.'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    attendanceRuntimeExpect(str_replace('\\', '/', $app->basePath()) === $root && str_replace('\\', '/', public_path()) === $root.'/public'
        && str_replace('\\', '/', storage_path()) === $root.'/storage',
        'The application did not boot from the extracted tree.');
    $snapshot = attendanceRuntimeSnapshot();
    foreach (['ar', 'en'] as $locale) {
        attendanceRuntimePdf(app(AttendancePdfRenderer::class)->render($snapshot, $locale), $locale);
        attendanceRuntimeXlsx(app(AttendanceXlsxRenderer::class)->render($snapshot, $locale), $locale);
    }
    attendanceRuntimeOrigins($root);
    echo "Attendance PDF and XLSX rendered from the extracted tree in Arabic and English; outputs stay in its private scratch.\n";
} catch (Throwable $error) {
    file_put_contents('php://stderr', 'Attendance export runtime check failed: '.$error->getMessage()."\n");
    file_put_contents('php://stderr', "Discard this verification scratch; never activate it.\n");
    exit(78);
}
