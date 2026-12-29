<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TABLES = ['air_tickets', 'ground_transport_orders'];

    public function up(): void
    {
        $this->checkDriver();
        foreach (self::TABLES as $table) {
            // MariaDB commits each ALTER separately. Resume only a complete table change.
            if ($this->installed($table)) {
                continue;
            }
            $checks = $this->paymentChecks($table, "'installment', 'on_account'");
            DB::statement(<<<SQL
            ALTER TABLE {$table}
                {$checks},
                ADD COLUMN cash_method VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER cash_location,
                ADD COLUMN cash_channel VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER cash_method,
                ADD CONSTRAINT chk_{$table}_cash_detail CHECK (
                    (cash_method IS NULL AND cash_channel IS NULL)
                    OR (BINARY payment_status = 'cash_payment' AND cash_location IS NOT NULL AND cash_method IS NOT NULL AND (
                        (cash_channel IS NULL AND BINARY cash_method = 'cash' AND BINARY cash_location IN ('syria', 'erbil', 'uae'))
                        OR (cash_channel IS NULL AND BINARY cash_method = 'bank' AND BINARY cash_location = 'uae')
                        OR (cash_channel IS NOT NULL AND BINARY cash_method = 'transfer' AND (
                            (BINARY cash_location = 'syria' AND BINARY cash_channel IN ('sham_cash', 'hawala'))
                            OR (BINARY cash_location = 'erbil' AND BINARY cash_channel IN ('fib', 'super_qi', 'hawala'))
                        ))
                    ))
                )
            SQL);
        }
    }

    public function down(): void
    {
        $this->checkDriver();
        foreach (self::TABLES as $table) {
            if ($this->installed($table) && DB::table($table)->whereNotNull('cash_method')->orWhereNotNull('cash_channel')
                ->orWhere('payment_status', 'on_account')->exists()) {
                throw new RuntimeException('Reservation receipt data exists. Rollback refused.');
            }
        }
        foreach (self::TABLES as $table) {
            if (! $this->installed($table)) {
                continue;
            }
            $checks = $this->paymentChecks($table, "'installment'");
            DB::statement(<<<SQL
            ALTER TABLE {$table}
                {$checks},
                DROP CONSTRAINT chk_{$table}_cash_detail,
                DROP COLUMN cash_channel,
                DROP COLUMN cash_method
            SQL);
        }
    }

    private function checkDriver(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
    }

    private function installed(string $table): bool
    {
        $columns = DB::selectOne("SELECT COUNT(*) AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = ? AND COLUMN_NAME IN ('cash_method', 'cash_channel')", [$table]);
        $check = DB::selectOne('SELECT COUNT(*) AS n FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?', [$table, "chk_{$table}_cash_detail"]);

        return match ([(int) $columns->n, (int) $check->n]) {
            [0, 0] => false,
            [2, 1] => true,
            default => throw new RuntimeException("Unexpected receipt schema on {$table}."),
        };
    }

    private function paymentChecks(string $table, string $nonCash): string
    {
        return <<<SQL
            DROP CONSTRAINT chk_{$table}_payment_status,
            DROP CONSTRAINT chk_{$table}_cash_location,
            ADD CONSTRAINT chk_{$table}_payment_status CHECK (BINARY payment_status IN ('cash_payment', {$nonCash})),
            ADD CONSTRAINT chk_{$table}_cash_location CHECK (
                (BINARY payment_status = 'cash_payment' AND cash_location IS NOT NULL AND BINARY cash_location IN ('syria', 'erbil', 'uae'))
                OR (BINARY payment_status IN ({$nonCash}) AND cash_location IS NULL)
            )
        SQL;
    }
};
