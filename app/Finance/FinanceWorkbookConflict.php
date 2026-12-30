<?php

namespace App\Finance;

use RuntimeException;

/** FIN-V5-29: a save started from an older revision than the stored one; nothing was written. */
final class FinanceWorkbookConflict extends RuntimeException
{
    public function __construct(public readonly int $revision, public readonly string $updatedAt)
    {
        parent::__construct('The Finance workbook was saved elsewhere first.');
    }
}
