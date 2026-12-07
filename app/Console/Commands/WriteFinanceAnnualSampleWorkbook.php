<?php

namespace App\Console\Commands;

use App\Finance\FinanceAnnualSampleWorkbook;
use Illuminate\Console\Command;

/**
 * FIN-ANNUAL-WORKBOOK: writes the synthetic annual template (invented accounts, no amounts) for trying the annual flow before
 * Finance maps its own workbook. It never reads or replaces an existing file.
 */
final class WriteFinanceAnnualSampleWorkbook extends Command
{
    protected $signature = 'finance:annual-workbook-sample {path : Where to write the new XLSX} {--year= : The business year}';

    protected $description = 'Write the synthetic annual Finance workbook template of one year (FIN-ANNUAL-WORKBOOK).';

    public function handle(): int
    {
        $year = (string) $this->option('year');
        $path = (string) $this->argument('path');
        if (preg_match('/\A2[0-9]{3}\z/', $year) !== 1 || strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'xlsx') {
            $this->error('--year=YYYY and a path ending in .xlsx are required.');

            return self::FAILURE;
        }
        if (file_exists($path) || ! is_dir(dirname($path)) || file_put_contents($path, FinanceAnnualSampleWorkbook::bytes((int) $year), LOCK_EX) === false) {
            $this->error('The path exists already or cannot be written; nothing was written.');

            return self::FAILURE;
        }
        $this->info('Synthetic annual template for '.$year.' written. Provision it with finance:annual-workbook-template --year='.$year.'.');

        return self::SUCCESS;
    }
}
