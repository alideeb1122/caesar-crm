<?php

namespace App\Attendance\Exports;

use RuntimeException;

/** The requester's export has no downloadable file: not ready yet or failed ('not_ready'), or its bytes expired ('expired'). */
final class AttendanceExportUnavailable extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('The attendance export file is not available.');
    }
}
