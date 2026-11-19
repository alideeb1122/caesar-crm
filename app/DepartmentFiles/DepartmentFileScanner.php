<?php

namespace App\DepartmentFiles;

/**
 * The malware scan seam for administrative files (D-210). An implementation reads the private file at $path and returns
 * 'clean', 'infected', or null when no verdict is possible now (the file then stays pending_scan and unusable). No real
 * scanner is selected yet; the bound default never returns a verdict.
 */
interface DepartmentFileScanner
{
    public function scan(string $path): ?string;
}
