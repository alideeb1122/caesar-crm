<?php

namespace App\Finance;

use App\DepartmentFiles\DepartmentFileIntake;
use App\Identity\OwnerSessions;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * FIN-REPORTS official Finance reports, shared by the whole Finance group: every current Finance employee and head uploads,
 * reads the history and downloads; the Owner reads and downloads; nobody else reaches anything. This group sharing is
 * deliberately separate from the creator-only administrative files (D-280). A report is never replaced, edited or deleted: a
 * new upload for the same period is a new row, newest first. Content, type and size follow the administrative-file intake
 * (D-210 types, 10MB, real content); unlike administrative files there is no scan step and nothing is ever marked scanned.
 */
final class FinanceReports
{
    public const DISK = 'finance_reports';

    /** Report type => its fixed private directory. */
    public const DIRECTORIES = ['daily' => 'daily', 'weekly' => 'weekly', 'monthly' => 'monthly'];

    public const PER_PAGE = 25;

    public const LATEST = 5;

    private const COLUMNS = ['r.id', 'r.report_type', 'r.period_start', 'r.period_end', 'r.original_name', 'r.mime_type', 'r.size_bytes', 'r.created_at',
        'r.uploader_role_key', 'u.display_name_ar as uploader_name_ar', 'u.display_name_en as uploader_name_en'];

    public function __construct(
        private readonly FinanceWorkspaceAccess $access,
        private readonly OwnerSessions $owners,
        private readonly DepartmentFileIntake $intake,
    ) {}

    /**
     * Validated list filters: type ('' or a report type) and date (a Y-m-d date the report period must cover). An unusable
     * value falls back to its default and sets 'invalid'; the normalized period of a typed filter is returned for its label.
     */
    public static function filters(array $query): array
    {
        $filters = ['type' => '', 'date' => '', 'period' => null, 'page' => 1, 'invalid' => false];
        $type = $query['type'] ?? '';
        if ($type === '' || (is_string($type) && in_array($type, FinanceReportPeriod::TYPES, true))) {
            $filters['type'] = $type;
        } else {
            $filters['invalid'] = true;
        }
        $date = $query['date'] ?? '';
        if ($date === '' || FinanceReportPeriod::date($date) !== null) {
            $filters['date'] = $date;
        } else {
            $filters['invalid'] = true;
        }
        if ($filters['date'] !== '' && $filters['type'] !== '') {
            $filters['period'] = FinanceReportPeriod::normalize($filters['type'], $filters['date']);
        }
        $page = $query['page'] ?? '1';
        $filters['page'] = is_string($page) && preg_match('/\A[1-9][0-9]{0,8}\z/', $page) === 1 ? (int) $page : 1;

        return $filters;
    }

    public static function context(array $filters): array
    {
        return array_filter(['type' => $filters['type'], 'date' => $filters['date']], fn (string $value): bool => $value !== '');
    }

    /** @return array{viewer: object, latest: Collection, history: LengthAwarePaginator} */
    public function forStaff(Session $session, array $filters): array
    {
        return $this->access->asMember($session, fn (object $viewer): array => ['viewer' => $viewer] + $this->lists($filters));
    }

    /** @return array{latest: Collection, history: LengthAwarePaginator} */
    public function forOwner(Session $session, array $filters): array
    {
        return $this->owners->transactionAsCurrent($session, fn (): array => $this->lists($filters));
    }

    /**
     * One upload by the current Finance employee or head. The file is validated and written to its type's directory before
     * the transaction and removed again when the row is not saved, so a failure never leaves a stray file or row.
     *
     * @return array{id: int, type: string, start: string, end: string}
     */
    public function upload(Session $session, array $input, mixed $file): array
    {
        // Refuse any other account before its bytes are read or stored; the write transaction checks again under lock.
        $this->access->asMember($session, fn (): bool => true);
        $type = Validator::make($input, ['type' => ['required', 'string', 'in:'.implode(',', FinanceReportPeriod::TYPES)]], [], [
            'type' => __('finance_reports.type'),
        ])->validate()['type'];
        $period = FinanceReportPeriod::normalize($type, $input['period'] ?? null);
        if ($period === null) {
            throw ValidationException::withMessages(['period' => __('finance_reports.period_invalid')]);
        }
        if ($period['start'] > FinanceReportPeriod::today()) {
            throw ValidationException::withMessages(['period' => __('finance_reports.period_future')]);
        }
        $inspected = $this->intake->inspectUpload($file);
        $key = bin2hex(random_bytes(32));
        $path = self::DIRECTORIES[$type].'/'.$key;
        $this->store($inspected, $path);
        try {
            $id = $this->access->asMember($session, function (object $viewer) use ($type, $period, $inspected, $key): int {
                $database = DB::connection('mariadb');
                $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
                $id = (int) $database->table('finance_reports')->insertGetId([
                    'report_type' => $type, 'period_start' => $period['start'], 'period_end' => $period['end'], 'department_id' => $viewer->department_id,
                    'uploaded_by_user_id' => $viewer->id, 'uploader_role_key' => $viewer->role, 'storage_key' => $key,
                    'original_name' => $inspected['original_name'], 'mime_type' => $inspected['mime_type'], 'size_bytes' => $inspected['size_bytes'],
                    'sha256' => $inspected['sha256'], 'created_at' => $now,
                ]);
                $this->audit($viewer, 'uploaded', $id, $viewer->department_id, ['type' => $type, 'period_start' => $period['start'], 'period_end' => $period['end'],
                    'name' => $inspected['original_name'], 'size_bytes' => $inspected['size_bytes'], 'sha256' => $inspected['sha256']], $now);

                return $id;
            });
        } catch (Throwable $error) {
            $this->discard($path);

            throw $error;
        }

        return ['id' => $id, 'type' => $type] + $period;
    }

    /** One intact report for a current Finance member, after recording the access; null when unknown or damaged. */
    public function download(Session $session, int $id): ?object
    {
        return $this->access->asMember($session, fn (object $viewer): ?object => $this->servable($id, $viewer));
    }

    public function ownerDownload(Session $session, int $id): ?object
    {
        return $this->owners->transactionAsCurrent($session, fn (object $owner): ?object => $this->servable($id, (object) [
            'id' => (int) $owner->id, 'role_id' => (int) $owner->current_role_id,
            'department_id' => $owner->current_department_id === null ? null : (int) $owner->current_department_id,
        ]));
    }

    private function lists(array $filters): array
    {
        $history = $this->reports();
        if ($filters['type'] !== '') {
            $history->where('r.report_type', $filters['type']);
        }
        if ($filters['date'] !== '') {
            $history->where('r.period_start', '<=', $filters['date'])->where('r.period_end', '>=', $filters['date']);
        }

        return [
            'latest' => $this->reports()->limit(self::LATEST)->get(),
            'history' => $history->paginate(self::PER_PAGE, ['*'], 'page', $filters['page']),
        ];
    }

    /** Newest first; never a storage key or hash. */
    private function reports(): Builder
    {
        return DB::connection('mariadb')->table('finance_reports as r')->join('users as u', 'u.id', '=', 'r.uploaded_by_user_id')
            ->select(self::COLUMNS)->orderByDesc('r.created_at')->orderByDesc('r.id');
    }

    private function servable(int $id, object $actor): ?object
    {
        $database = DB::connection('mariadb');
        $report = $database->table('finance_reports')->where('id', $id)
            ->first(['id', 'report_type', 'department_id', 'storage_key', 'original_name', 'mime_type', 'size_bytes', 'sha256']);
        if ($report === null || ! isset(self::DIRECTORIES[$report->report_type])) {
            return null;
        }
        $path = $this->path($report->report_type, $report->storage_key);
        if (! is_file($path) || filesize($path) !== (int) $report->size_bytes || ! hash_equals($report->sha256, (string) hash_file('sha256', $path))) {
            // A missing or changed copy is never served; the row and history stay as they are.
            Log::warning('finance_report_copy_unusable', ['report' => (int) $report->id]);

            return null;
        }
        $this->audit($actor, 'downloaded', (int) $report->id, (int) $report->department_id, [], $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now);

        return (object) ['path' => $path, 'original_name' => $report->original_name, 'mime_type' => $report->mime_type];
    }

    /** The private path of a stored report, after proving the directory and key shapes. */
    private function path(string $type, string $key): string
    {
        if (! isset(self::DIRECTORIES[$type]) || preg_match('/\A[0-9a-f]{64}\z/', $key) !== 1) {
            throw new RuntimeException('Refusing a finance report path not produced by upload.');
        }

        return Storage::disk(self::DISK)->path(self::DIRECTORIES[$type].'/'.$key);
    }

    private function store(array $inspected, string $path): void
    {
        $disk = Storage::disk(self::DISK);
        try {
            $stream = fopen($inspected['path'], 'rb');
            if ($stream === false) {
                throw new RuntimeException('The uploaded report could not be read.');
            }
            try {
                $disk->writeStream($path, $stream);
            } finally {
                fclose($stream);
            }
            if (hash_file('sha256', $disk->path($path)) !== $inspected['sha256']) {
                throw new RuntimeException('The stored report changed during upload.');
            }
        } catch (Throwable $error) {
            $this->discard($path);

            throw $error;
        }
    }

    private function discard(string $path): void
    {
        try {
            $disk = Storage::disk(self::DISK);
            if ($disk->exists($path)) {
                $disk->delete($path);
            }
        } catch (Throwable $cleanup) {
            report($cleanup);
        }
    }

    private function audit(object $actor, string $event, int $id, int $departmentId, array $after, string $now): void
    {
        DB::connection('mariadb')->table('audit_events')->insert([
            'event_type' => 'finance_report.'.$event, 'actor_user_id' => $actor->id, 'actor_role_id' => $actor->role_id, 'actor_department_id' => $actor->department_id,
            'subject_type' => 'finance_report', 'subject_id' => $id, 'department_id' => $departmentId,
            'after_json' => json_encode($after === [] ? (object) [] : $after, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'result' => 'success', 'occurred_at' => $now,
        ]);
    }
}
