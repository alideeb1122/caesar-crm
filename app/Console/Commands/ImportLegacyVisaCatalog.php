<?php

namespace App\Console\Commands;

use App\Visa\LegacyCatalogDump;
use App\Visa\LegacyCatalogImport;
use Illuminate\Console\Command;
use RuntimeException;

/** S16: dry run by default. --apply needs the reviewed dump hash and the exact target database name. */
final class ImportLegacyVisaCatalog extends Command
{
    protected $signature = 'visa:import-legacy-catalog
        {dump : Old-system SQL dump; read only, its SQL is never executed}
        {--source-only : Plan against an empty catalog without reading the database}
        {--apply : Insert the planned new rows in one transaction}
        {--sha256= : Required with --apply: SHA-256 of the reviewed dump}
        {--database= : Required with --apply: exact target MariaDB database name}';

    protected $description = 'Plan or apply the one-way import of the old visa catalogs (dry run by default).';

    public function handle(LegacyCatalogDump $dump, LegacyCatalogImport $import): int
    {
        $path = (string) $this->argument('dump');
        $sql = is_file($path) && is_readable($path) ? file_get_contents($path) : false;
        if ($sql === false) {
            $this->error('The dump file cannot be read.');

            return self::FAILURE;
        }
        $hash = hash('sha256', $sql);
        $this->line('Dump SHA-256: '.$hash);
        try {
            $source = $dump->parse($sql);
        } catch (RuntimeException $error) {
            $this->error('Dump refused: '.$error->getMessage());

            return self::FAILURE;
        }
        if (! $this->option('apply')) {
            if ($this->option('source-only')) {
                $this->line('Import marker: not read.');
                $plan = $import->plan($source);
                $this->report($source, $plan, 'Dry run against an empty catalog; the database was not read.');

                return $plan['problems'] === [] ? self::SUCCESS : self::FAILURE;
            }
            $marker = $import->marker();
            if ($marker !== null) {
                $same = hash_equals($marker['sha256'], $hash);
                $this->line("Import marker: {$marker['sha256']} applied at {$marker['occurred_at']} UTC (event #{$marker['id']}).");
                $this->line($same ? 'This dump is already applied; --apply would write nothing.' : 'A different dump was applied; --apply would be refused.');

                return $same ? self::SUCCESS : self::FAILURE;
            }
            $this->line('Import marker: none.');
            $plan = $import->plan($source, $import->existing());
            $this->report($source, $plan, 'Dry run; nothing was written.');

            return $plan['problems'] === [] ? self::SUCCESS : self::FAILURE;
        }
        if ($this->option('source-only')) {
            $this->error('--apply cannot be combined with --source-only.');

            return self::FAILURE;
        }
        if (! hash_equals($hash, strtolower((string) $this->option('sha256')))) {
            $this->error('Refused: --sha256 does not match the dump.');

            return self::FAILURE;
        }
        if ((string) $this->option('database') !== (string) config('database.connections.mariadb.database')) {
            $this->error('Refused: --database does not match the configured MariaDB database.');

            return self::FAILURE;
        }
        $result = $import->apply($source, $hash);
        switch ($result['status']) {
            case 'busy':
                $this->error('Refused: another legacy catalog import holds the lock; nothing was written.');

                return self::FAILURE;
            case 'already_applied':
                $this->line("Already applied at {$result['marker']['occurred_at']} UTC (event #{$result['marker']['id']}); nothing was written.");

                return self::SUCCESS;
            case 'other_dump':
                $this->error("Refused: dump {$result['marker']['sha256']} was already applied; a second dump is never merged. Nothing was written.");

                return self::FAILURE;
        }
        $applied = $result['status'] === 'applied';
        $this->report($source, $result['plan'], $applied
            ? 'Applied in one transaction with one system batch event (no actor); per-row catalog history is not recorded.'
            : 'Refused; nothing was written.');

        return $applied ? self::SUCCESS : self::FAILURE;
    }

    private function report(array $source, array $plan, string $result): void
    {
        $rows = [];
        foreach (['country' => 'countries', 'type' => 'visa_types', 'service' => 'services', 'supplier' => 'suppliers'] as $kind => $table) {
            $rows[] = [$kind, count($source[$table]), $kind === 'service' ? count($plan['excluded']) : 0, count($plan['matched'][$kind]), count($plan['create'][$kind])];
        }
        $this->table(['Kind', 'Source rows', 'Excluded', 'Already in CRM', 'To create'], $rows);
        $this->line('Excluded service ids: '.($plan['excluded'] === [] ? 'none' : implode(', ', $plan['excluded'])));
        $this->line('Not carried (no target column; values not shown): '.implode(', ', array_map(
            fn (string $field, int $count): string => "{$field} {$count}", array_keys($plan['dropped']), $plan['dropped'])));
        foreach ($plan['problems'] as $problem) {
            $this->error($problem);
        }
        $this->line(count($plan['problems']).' problem(s). '.$result);
    }
}
