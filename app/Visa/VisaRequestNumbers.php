<?php

namespace App\Visa;

use Illuminate\Support\Facades\DB;
use OverflowException;
use RuntimeException;

/** D-166 permanent VIS numbers: a committed short reservation, so a later failed save leaves a gap, never a reuse. */
final class VisaRequestNumbers
{
    public function reserve(): string
    {
        $database = DB::connection('mariadb');
        if ($database->getDriverName() !== 'mariadb') {
            throw new RuntimeException('Visa request numbers require MariaDB.');
        }

        if ($database->transactionLevel() !== 0) {
            throw new RuntimeException('Reserve a visa request number before starting the request transaction.');
        }

        return $database->transaction(function () use ($database): string {
            $row = $database->table('visa_request_sequences')->where('id', 1)->lockForUpdate()->first(['next_value']);

            if ($row === null) {
                throw new RuntimeException('Visa request sequence has not been initialized.');
            }

            $nextNumber = (string) $row->next_value;
            if (strlen($nextNumber) > strlen((string) PHP_INT_MAX)
                || (strlen($nextNumber) === strlen((string) PHP_INT_MAX) && strcmp($nextNumber, (string) PHP_INT_MAX) >= 0)) {
                throw new OverflowException('Visa request sequence cannot be advanced safely.');
            }

            $database->table('visa_request_sequences')->where('id', 1)
                ->update(['next_value' => (int) $nextNumber + 1, 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')]);

            return 'VIS-'.str_pad($nextNumber, 6, '0', STR_PAD_LEFT);
        });
    }
}
