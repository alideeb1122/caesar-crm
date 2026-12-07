<?php

namespace App\Finance;

use App\DepartmentFiles\DepartmentFileIntake;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * FIN-DAILY-REPORT approved workbook template, provisioned privately by an operator on the server (never uploaded through a
 * browser and never kept in the repository). The file must pass the administrative-file XLSX intake (D-210: real OOXML, no
 * macros, ActiveX or encryption) and carry no external links or connections. Approving the metrics records where each contract
 * name points in this exact file; without that approval reports still open and save, but no headline figure is ever shown.
 * Every provisioning is a new immutable row; reports started earlier keep their own template.
 */
final class FinanceDailyReportTemplates
{
    public function __construct(
        private readonly DepartmentFileIntake $intake,
        private readonly FinanceDailyReportWorkbook $workbook,
    ) {}

    /**
     * Provisions the workbook at $path; returns the new row's ID, the approved mapping (empty unless approved) and the contract
     * names that were found and unusable. Refuses, storing nothing, a file that is not a plain XLSX, a package that cannot be read
     * for figures, or an approval whose contract is incomplete.
     *
     * @return array{id: int, approved: bool, cells: array<string, array{sheet: string, cell: string}>, problems: array<string, string>}
     */
    public function provision(string $path, string $name, bool $approveMetrics): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException('The template file is not readable.');
        }
        $name = $this->name($name);
        $inspected = $this->intake->inspectPath($path, $name, DepartmentFileIntake::XLSX)
            ?? throw new RuntimeException('The template is not a plain XLSX workbook within the administrative-file rules.');
        $mapping = $this->workbook->mapping($path);
        if ($mapping['refusal'] !== null) {
            throw new RuntimeException('The template cannot be read for figures: '.$mapping['refusal'].'.');
        }
        if ($approveMetrics) {
            $this->assertApprovable($mapping);
        }
        $key = $this->intake->stage($inspected);
        try {
            $id = DB::connection('mariadb')->transaction(function () use ($inspected, $key, $mapping, $approveMetrics): int {
                $database = DB::connection('mariadb');
                $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
                $id = (int) $database->table('finance_daily_report_templates')->insertGetId([
                    'storage_key' => $key, 'original_name' => $inspected['original_name'], 'size_bytes' => $inspected['size_bytes'], 'sha256' => $inspected['sha256'],
                    'metric_cells_json' => $approveMetrics ? json_encode($mapping['cells'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : null,
                    'metrics_approved_at' => $approveMetrics ? $now : null, 'provisioned_at' => $now,
                ]);
                $database->table('audit_events')->insert([
                    'event_type' => 'finance_daily_report.template_provisioned', 'subject_type' => 'finance_daily_report_template', 'subject_id' => $id,
                    'after_json' => json_encode(['name' => $inspected['original_name'], 'size_bytes' => $inspected['size_bytes'], 'sha256' => $inspected['sha256'],
                        'metrics_approved' => $approveMetrics, 'cells' => $approveMetrics ? $mapping['cells'] : (object) []], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'result' => 'success', 'occurred_at' => $now,
                ]);

                return $id;
            }, 3);
        } catch (Throwable $error) {
            $this->intake->discardAfterFailure($key, $error);
        }

        return ['id' => $id, 'approved' => $approveMetrics, 'cells' => $approveMetrics ? $mapping['cells'] : [], 'problems' => $mapping['problems']];
    }

    /** The template new reports start from: the newest provisioned row, or null before any provisioning. */
    public function current(): ?object
    {
        return DB::connection('mariadb')->table('finance_daily_report_templates')->orderByDesc('id')->first();
    }

    /**
     * FIN-ANNUAL-WORKBOOK: provisions the annual template of $year, effective from $from (Y-m-d in that year, January 1 by
     * default). This is the deliberate cutover: from that date on, the year's days are opened in one shared workbook. Refuses,
     * storing nothing, what provision() refuses, a template whose day rows do not hold the year's own dates
     * (FinanceDailyReportWorkbook::annual), a year whose workbook already exists (it keeps its template), and a cutover on or
     * before a date that already has a daily report, so no date ever has two report files.
     *
     * @return array{id: int, approved: bool, sheet: string, row: int, cells: array<string, array{sheet: string, cell: string}>, problems: array<string, string>}
     */
    public function provisionAnnual(string $path, string $name, int $year, ?string $from, bool $approveMetrics): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException('The template file is not readable.');
        }
        $from ??= sprintf('%04d-01-01', $year);
        $start = FinanceReportPeriod::date($from)?->format('Y-m-d');
        if ($year < 2000 || $year > 2999 || $start !== $from || (int) substr($start, 0, 4) !== $year) {
            throw new RuntimeException('The cutover date must be a Y-m-d date within the template year.');
        }
        $name = $this->name($name);
        $inspected = $this->intake->inspectPath($path, $name, DepartmentFileIntake::XLSX)
            ?? throw new RuntimeException('The template is not a plain XLSX workbook within the administrative-file rules.');
        $annual = $this->workbook->annual($path, $year);
        if ($annual['refusal'] !== null) {
            throw new RuntimeException('The template is not a valid annual workbook for '.$year.': '.$annual['refusal'].'.');
        }
        if ($approveMetrics) {
            $this->assertApprovable($annual);
        }
        $key = $this->intake->stage($inspected);
        try {
            $id = DB::connection('mariadb')->transaction(function () use ($inspected, $key, $annual, $approveMetrics, $year, $start): int {
                $database = DB::connection('mariadb');
                if ($database->table('finance_annual_workbooks')->where('business_year', $year)->lockForUpdate()->exists()) {
                    throw new RuntimeException('The annual workbook of '.$year.' already exists and keeps its template.');
                }
                if ($database->table('finance_daily_reports')->whereBetween('business_date', [$start, $year.'-12-31'])->lockForUpdate()->exists()) {
                    throw new RuntimeException('A daily report already exists on or after '.$start.'; choose a later cutover date.');
                }
                $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
                $id = (int) $database->table('finance_annual_templates')->insertGetId([
                    'business_year' => $year, 'effective_from' => $start, 'storage_key' => $key, 'original_name' => $inspected['original_name'],
                    'size_bytes' => $inspected['size_bytes'], 'sha256' => $inspected['sha256'], 'day_sheet' => $annual['sheet'], 'day_row' => $annual['row'],
                    'metric_cells_json' => $approveMetrics ? json_encode($annual['cells'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : null,
                    'metrics_approved_at' => $approveMetrics ? $now : null, 'provisioned_at' => $now,
                ]);
                $database->table('audit_events')->insert([
                    'event_type' => 'finance_annual_workbook.template_provisioned', 'subject_type' => 'finance_annual_template', 'subject_id' => $id,
                    'after_json' => json_encode(['year' => $year, 'effective_from' => $start, 'name' => $inspected['original_name'], 'size_bytes' => $inspected['size_bytes'],
                        'sha256' => $inspected['sha256'], 'day_sheet' => $annual['sheet'], 'day_row' => $annual['row'], 'metrics_approved' => $approveMetrics,
                        'cells' => $approveMetrics ? $annual['cells'] : (object) []], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'result' => 'success', 'occurred_at' => $now,
                ]);

                return $id;
            }, 3);
        } catch (Throwable $error) {
            $this->intake->discardAfterFailure($key, $error);
        }

        return ['id' => $id, 'approved' => $approveMetrics, 'sheet' => $annual['sheet'], 'row' => $annual['row'],
            'cells' => $approveMetrics ? $annual['cells'] : [], 'problems' => $annual['problems']];
    }

    /**
     * The annual template that covers $date (Y-m-d): the template of the year's workbook once it exists, otherwise the newest
     * template provisioned for that year, and only from its cutover date on. Null when the date stays on the daily reports.
     */
    public function annualFor(string $date): ?object
    {
        $database = DB::connection('mariadb');
        $year = (int) substr($date, 0, 4);
        $template = $database->table('finance_annual_workbooks as w')->join('finance_annual_templates as t', 't.id', '=', 'w.template_id')
            ->where('w.business_year', $year)->first(['t.*']) ?? $database->table('finance_annual_templates')->where('business_year', $year)->orderByDesc('id')->first();

        return $template !== null && $template->effective_from <= $date ? $template : null;
    }

    /**
     * Whether an annual cutover happened for a year before $year: such a year without its own annual template is refused
     * rather than silently falling back to a daily report.
     */
    public function annualBefore(int $year): bool
    {
        return DB::connection('mariadb')->table('finance_annual_templates')->where('business_year', '<', $year)->exists();
    }

    /** The approved mapping of a template row, or null when its metrics were not approved. */
    public static function approved(object $template): ?array
    {
        return $template->metrics_approved_at === null ? null : json_decode((string) $template->metric_cells_json, true, 8, JSON_THROW_ON_ERROR);
    }

    /**
     * Approval needs every metric named in at least one currency and every defined contract name usable; a name that points at
     * a range, another workbook, a missing sheet or #REF! is never approved and never silently skipped.
     */
    private function assertApprovable(array $mapping): void
    {
        if ($mapping['problems'] !== []) {
            throw new RuntimeException('Unusable contract names: '.implode(', ', array_map(fn (string $name, string $reason): string => "$name ($reason)",
                array_keys($mapping['problems']), $mapping['problems'])).'.');
        }
        foreach (FinanceDailyReportWorkbook::METRICS as $stem) {
            $allowed = array_map(fn (string $currency): string => $stem.'_'.$currency, FinanceDailyReportWorkbook::CURRENCIES);
            $named = array_intersect($allowed, array_keys($mapping['cells']));
            if ($named === []) {
                throw new RuntimeException('No output cell is named '.implode(' or ', $allowed).'.');
            }
        }
    }

    private function name(string $name): string
    {
        $base = preg_replace('/[\p{C}]+/u', '', basename(str_replace('\\', '/', $name)));
        $base = is_string($base) ? trim($base) : '';
        if ($base === '' || mb_strlen($base, 'UTF-8') > 255 || strtolower(pathinfo($base, PATHINFO_EXTENSION)) !== 'xlsx') {
            throw new RuntimeException('The template name must end in .xlsx.');
        }

        return $base;
    }
}
