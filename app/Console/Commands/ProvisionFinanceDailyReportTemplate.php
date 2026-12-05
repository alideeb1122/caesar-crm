<?php

namespace App\Console\Commands;

use App\Finance\FinanceDailyReportTemplates;
use App\Finance\FinanceDailyReportWorkbook;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use RuntimeException;

/**
 * FIN-DAILY-REPORT: stores the approved comprehensive report workbook privately from a path on the server. Without
 * --approve-metrics the reports open and save but show no headline figure; with it, every metric must be named in the workbook.
 */
final class ProvisionFinanceDailyReportTemplate extends Command
{
    protected $signature = 'finance:daily-report-template {path : The approved XLSX on this server} {--approve-metrics : Approve the CRM_* named output cells of this exact file}';

    protected $description = 'Provision the approved Finance comprehensive report template privately (FIN-DAILY-REPORT).';

    public function handle(FinanceDailyReportTemplates $templates): int
    {
        $path = (string) $this->argument('path');
        try {
            $result = $templates->provision($path, basename($path), (bool) $this->option('approve-metrics'));
        } catch (QueryException) {
            $this->error('Database operation failed; nothing was provisioned.');

            return self::FAILURE;
        } catch (RuntimeException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }
        $this->info('Template provisioned: #'.$result['id'].'. Reports started from now on use it.');
        if (! $result['approved']) {
            $this->warn('Metrics not approved: reports open and save, and no headline figure is shown.');
        }
        foreach (FinanceDailyReportWorkbook::names() as $name) {
            $cell = $result['cells'][$name] ?? null;
            $this->line($name.': '.($cell !== null ? "'".$cell['sheet']."'!".$cell['cell'] : ($result['problems'][$name] ?? 'not approved')));
        }

        return self::SUCCESS;
    }
}
