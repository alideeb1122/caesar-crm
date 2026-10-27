<?php

namespace App\Reservations;

use Illuminate\Support\Facades\DB;
use OverflowException;
use RuntimeException;

/**
 * D-130 permanent GRD numbers (type + year): GRD-YYYY-000001 from one global counter that never resets each year,
 * separate from the TKT counter. The year is the database UTC year at reservation. A committed short reservation,
 * so a later failed save leaves a gap, never a reuse.
 */
final class GroundNumbers
{
    public function reserve(): string
    {
        $database = DB::connection('mariadb');
        if ($database->getDriverName() !== 'mariadb') {
            throw new RuntimeException('Ground transport numbers require MariaDB.');
        }

        if ($database->transactionLevel() !== 0) {
            throw new RuntimeException('Reserve a ground transport number before starting the ground transport transaction.');
        }

        return $database->transaction(function () use ($database): string {
            $row = $database->table('ground_sequences')->where('id', 1)->lockForUpdate()->first(['next_value']);

            if ($row === null) {
                throw new RuntimeException('Ground transport sequence has not been initialized.');
            }

            $nextNumber = (string) $row->next_value;
            if (strlen($nextNumber) > strlen((string) PHP_INT_MAX)
                || (strlen($nextNumber) === strlen((string) PHP_INT_MAX) && strcmp($nextNumber, (string) PHP_INT_MAX) >= 0)) {
                throw new OverflowException('Ground transport sequence cannot be advanced safely.');
            }

            $year = (string) $database->selectOne('SELECT YEAR(UTC_TIMESTAMP(6)) AS year')->year;
            $database->table('ground_sequences')->where('id', 1)
                ->update(['next_value' => (int) $nextNumber + 1, 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')]);

            return 'GRD-'.$year.'-'.str_pad($nextNumber, 6, '0', STR_PAD_LEFT);
        });
    }
}
