<?php

namespace App\Console\Commands;

use App\Finance\FinanceDailyReportTemplates;
use App\Finance\FinanceDailyReportWorkbook;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use RuntimeException;

/**
 * FIN-ANNUAL-WORKBOOK: stores the annual template of one year privately from a path on the server; this is the deliberate
 * cutover of that year (from --from, January 1 by default) to one shared workbook. Days before the cutover, and every daily
 * report already started, stay on the daily reports.
 */
final class ProvisionFinanceAnnualWorkbookTemplate extends Command
{
    protected $signature = 'finance:annual-workbook-template {path : The annual XLSX on this server} {--year= : The business year it is for}
        {--from= : Cutover date (Y-m-d) within that year; January 1 by default} {--approve-metrics : Approve the CRM_* named output cells of this exact file}';

    protected $description = 'Provision the annual Finance comprehensive workbook template of one year privately (FIN-ANNUAL-WORKBOOK).';

    public function handle(FinanceDailyReportTemplates $templates): int
    {
        $year = (string) $this->option('year');
        if (preg_match('/\A[0-9]{4}\z/', $year) !== 1) {
            $this->error('--year=YYYY is required.');

            return self::FAILURE;
        }
        $path = (string) $this->argument('path');
        $from = $this->option('from');
        try {
            $result = $templates->provisionAnnual($path, basename($path), (int) $year, is_string($from) ? $from : null, (bool) $this->option('approve-metrics'));
        } catch (QueryException) {
            $this->error('Database operation failed; nothing was provisioned.');

            return self::FAILURE;
        } catch (RuntimeException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }
        $this->info('Annual template provisioned: #'.$result['id'].' for '.$year.'. Days of '.$year.' from '.(is_string($from) ? $from : $year.'-01-01')
            .' open in one shared workbook.');
        $this->line("Day rows: '".$result['sheet']."' from row ".$result['row'].' (January 1), one row per day.');
        if (! $result['approved']) {
            $this->warn('Metrics not approved: the workbook opens and saves, and no headline figure is shown or submitted.');
        }
        foreach (FinanceDailyReportWorkbook::names() as $name) {
            $cell = $result['cells'][$name] ?? null;
            $this->line($name.': '.($cell !== null ? "'".$cell['sheet']."'!".$cell['cell'] : ($result['problems'][$name] ?? 'not approved')));
        }

        return self::SUCCESS;
    }
}
