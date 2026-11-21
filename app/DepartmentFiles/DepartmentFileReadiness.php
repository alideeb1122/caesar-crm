<?php

namespace App\DepartmentFiles;

use Illuminate\Database\Query\Builder;

/**
 * Whether an administrative file version may be used now (D-210 scan before access, D-282 Staging exception). A version is
 * usable when a scanner made it available, or, only while the exception is active, when it was stored under the exception
 * (unscanned_at) and still waits for a scan. The exception needs exactly the "staging" environment and the boolean
 * department_files.unscanned_staging; Production never accepts an unscanned version whatever the flag or stored rows say.
 * Rejected versions and versions stored without the exception are never usable through it, and nothing here is a verdict:
 * an unscanned version stays pending_scan and is always labelled unscanned. Callers still prove the bytes (size and hash).
 */
final class DepartmentFileReadiness
{
    public function unscannedActive(): bool
    {
        return app()->environment() === 'staging' && config('department_files.unscanned_staging') === true;
    }

    public function usable(object $version): bool
    {
        return $version->scan_status === 'available' || $this->unscanned($version);
    }

    /** A version usable only through the active exception: stored under it and still without any scan verdict. */
    public function unscanned(object $version): bool
    {
        return $this->unscannedActive() && $version->scan_status === 'pending_scan' && ($version->unscanned_at ?? null) !== null;
    }

    /** available, unscanned, pending_scan (waiting for a scan) or rejected, for display. */
    public function state(object $version): string
    {
        return $this->unscanned($version) ? 'unscanned' : (string) $version->scan_status;
    }

    /** Restricts a department_file_versions query (alias $alias) to the versions usable now. */
    public function whereUsable(Builder $versions, string $alias): Builder
    {
        return $versions->where(function (Builder $query) use ($alias): void {
            $query->where($alias.'.scan_status', 'available');
            if ($this->unscannedActive()) {
                $query->orWhere(fn (Builder $unscanned) => $unscanned->where($alias.'.scan_status', 'pending_scan')->whereNotNull($alias.'.unscanned_at'));
            }
        });
    }
}
