<?php

namespace App\Attendance\Exports;

use RuntimeException;

/** This attempt no longer holds its export request: another attempt claimed it, its lease ran out or the request moved on. */
final class AttendanceExportClaimLost extends RuntimeException {}
