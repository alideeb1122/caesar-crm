<?php

namespace App\Identity;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use OverflowException;
use RuntimeException;

final class AccountCodeReservation
{
    public function reserve(string $namespace): string
    {
        if (! in_array($namespace, ['CR', 'HR', 'OWN'], true)) {
            throw new InvalidArgumentException('Unknown account code namespace.');
        }

        $database = DB::connection('mariadb');
        if ($database->getDriverName() !== 'mariadb') {
            throw new RuntimeException('Account codes require MariaDB.');
        }

        if ($database->transactionLevel() !== 0) {
            throw new RuntimeException('Reserve an account code before starting the account creation transaction.');
        }

        return $database->transaction(function () use ($database, $namespace): string {
            $row = $database->table('account_code_sequences')
                ->where('namespace', $namespace)
                ->lockForUpdate()
                ->first(['next_value']);

            if ($row === null) {
                throw new RuntimeException('Account code namespace has not been initialized.');
            }

            $nextNumber = (string) $row->next_value;
            if (strlen($nextNumber) > strlen((string) PHP_INT_MAX)
                || (strlen($nextNumber) === strlen((string) PHP_INT_MAX) && strcmp($nextNumber, (string) PHP_INT_MAX) >= 0)) {
                throw new OverflowException('Account code sequence cannot be advanced safely.');
            }

            $database->table('account_code_sequences')
                ->where('namespace', $namespace)
                ->update(['next_value' => (int) $nextNumber + 1, 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')]);

            return $namespace.'-'.str_pad($nextNumber, 4, '0', STR_PAD_LEFT);
        });
    }
}
