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
