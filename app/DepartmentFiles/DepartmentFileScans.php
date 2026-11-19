<?php

namespace App\DepartmentFiles;

use Illuminate\Support\Facades\DB;

/**
 * D-210 scan before access. Each pending version is read from the private disk, proven intact against its recorded hash and
 * handed to the bound scanner outside any transaction. A clean verdict makes it available and, when it is the newest clean
 * version, the file's current one; an infected or damaged copy is rejected. No verdict keeps it pending and unusable.
 */
final class DepartmentFileScans
{
    public function __construct(private readonly DepartmentFileScanner $scanner, private readonly DepartmentFileIntake $intake) {}

    /** @return array{available: int, rejected: int, pending: int} */
    public function run(int $limit): array
    {
        $database = DB::connection('mariadb');
        $counts = ['available' => 0, 'rejected' => 0, 'pending' => 0];
        $pending = $database->table('department_file_versions')->where('scan_status', 'pending_scan')->orderBy('created_at')->orderBy('id')->limit($limit)
            ->get(['id', 'department_file_id', 'storage_key', 'size_bytes', 'sha256']);
        foreach ($pending as $version) {
            $verdict = $this->intake->intact($version) ? $this->scanner->scan($this->intake->path($version->storage_key)) : 'damaged';
            if (! in_array($verdict, ['clean', 'infected', 'damaged'], true)) {
                $counts['pending']++;

                continue;
            }
            $result = $database->transaction(function () use ($database, $version, $verdict): ?string {
                $file = $database->table('department_files')->where('id', $version->department_file_id)->lockForUpdate()->first(['id', 'department_id', 'current_version_id']);
                $row = $database->table('department_file_versions')->where('id', $version->id)->lockForUpdate()->first();
                if ($row === null || $row->scan_status !== 'pending_scan') {
                    return null;
                }
                // The bytes are proven again under the lock: a copy changed after the scan is never published.
                $status = $verdict === 'clean' && $this->intake->intact($row) ? 'available' : 'rejected';
                $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
                $database->table('department_file_versions')->where('id', $row->id)->update(['scan_status' => $status, 'scanned_at' => $now]);
                $current = $file->current_version_id === null ? 0 : (int) $database->table('department_file_versions')->where('id', $file->current_version_id)->value('version_number');
                if ($status === 'available' && (int) $row->version_number > $current) {
                    $database->table('department_files')->where('id', $file->id)->update(['current_version_id' => $row->id]);
                }
                DepartmentFileAudit::record(null, 'version_scanned', (int) $file->id, (int) $file->department_id, [
                    'version' => (int) $row->version_number, 'result' => $status, ...($status === 'rejected' ? ['reason' => $verdict === 'infected' ? 'infected' : 'damaged'] : []),
                ], $now);

                return $status;
            }, 3);
            if ($result !== null) {
                $counts[$result]++;
            }
        }

        return $counts;
    }
}
