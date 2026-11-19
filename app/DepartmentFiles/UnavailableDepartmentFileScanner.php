<?php

namespace App\DepartmentFiles;

/** The default while no scanner is configured: no verdict, so every stored version stays pending_scan and unusable. */
final class UnavailableDepartmentFileScanner implements DepartmentFileScanner
{
    public function scan(string $path): ?string
    {
        return null;
    }
}
