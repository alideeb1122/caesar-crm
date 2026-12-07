<?php

namespace App\Finance;

use App\DepartmentFiles\DepartmentFileAudit;
use App\DepartmentFiles\DepartmentFileIntake;
use App\DepartmentFiles\DepartmentFileReadiness;
use App\DepartmentFiles\DepartmentFiles;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * FIN-ANNUAL-WORKBOOK: one shared comprehensive workbook per business year, started from the year's annual template on the
 * first opened day and then reused for every day and every Finance member through the existing administrative-file editor
 * (co-editing, versions, scan readiness, callback). FinanceDailyReports decides which dates belong here and authorizes nothing
 * on its behalf: every member method runs in the Finance member transaction, and the read methods without a session are only
 * called from inside one (member or Owner).
 *
 * A day's identity is the date a member explicitly opened (a finance_annual_days row) and, for figures, the workbook's own
 * date on that day's row (FinanceDailyReportWorkbook::readDay); never a save time, the active sheet or the largest date.
 * Figures are read once per saved version and day and frozen. Submitting a day copies the figures of the save the member
 * confirmed onto the day; later saves never replace them, and a later difference is shown, not applied.
 */
final class FinanceAnnualReports
{
    public const PER_PAGE = 25;

    private const ROW = ['d.id', 'd.business_date', 'd.opened_at', 'd.submitted_at', 'd.submitted_version_id', 'd.submitted_values_json',
        'w.id as workbook_id', 'w.business_year', 'w.department_id', 'w.department_file_id', 'w.template_id',
        'o.display_name_ar as starter_name_ar', 'o.display_name_en as starter_name_en', 'sv.version_number as submitted_version_number',
        'su.display_name_ar as submitter_name_ar', 'su.display_name_en as submitter_name_en',
        'v.id as version_id', 'v.version_number', 'v.source', 'v.scan_status', 'v.unscanned_at', 'v.created_at as version_created_at',
        'vu.display_name_ar as saver_name_ar', 'vu.display_name_en as saver_name_en'];

    public function __construct(
        private readonly FinanceWorkspaceAccess $access,
        private readonly FinanceDailyReportWorkbook $workbook,
        private readonly DepartmentFiles $files,
        private readonly DepartmentFileIntake $intake,
        private readonly DepartmentFileReadiness $readiness,
    ) {}

    /**
     * Opens $day (an accepted Y-m-d business date) in its year's workbook, creating the workbook from $template the first
     * time: a repeated or concurrent first open never creates a second workbook, and opening another day never changes the
     * file, its versions or an open editor session. The day is recorded once, with who opened it first.
     */
    public function open(Session $session, string $day, object $template): void
    {
        $year = (int) substr($day, 0, 4);
        if ($this->access->asMember($session, fn (object $viewer): bool => $this->recordDay($viewer, $year, $day))) {
            return;
        }
        $title = trans('finance_daily.annual_file_title', ['year' => $year], 'ar');
        $inspected = $this->intake->intact($template)
            ? $this->intake->inspectPath($this->intake->path($template->storage_key), $title.'.xlsx', DepartmentFileIntake::XLSX) : null;
        if ($inspected === null) {
            Log::warning('finance_annual_template_unusable', ['template' => (int) $template->id]);
            throw ValidationException::withMessages(['date' => __('finance_daily.template_unusable')]);
        }
        $key = $this->intake->stage($inspected);
        try {
            $created = $this->access->asMember($session, function (object $viewer) use ($year, $day, $template, $title, $inspected, $key): bool {
                $database = $this->database();
                if ($database->table('finance_annual_workbooks')->where('business_year', $year)->lockForUpdate()->exists()) {
                    $this->recordDay($viewer, $year, $day);

                    return false;
                }
                $now = $this->now();
                // As for the daily reports, the folder exists only for the file's ownership keys and stays off the administrative screens.
                $folder = (int) $database->table('department_file_folders')->insertGetId([
                    'department_id' => $viewer->department_id, 'owner_user_id' => $viewer->id, 'parent_id' => null,
                    'name' => 'finance-annual-workbook-'.$year.'-'.bin2hex(random_bytes(4)), 'created_at' => $now, 'updated_at' => $now,
                ]);
                $fileId = (int) $database->table('department_files')->insertGetId([
                    'department_id' => $viewer->department_id, 'owner_user_id' => $viewer->id, 'folder_id' => $folder, 'title' => $title,
                    'creator_role_key' => $viewer->role, 'current_version_id' => null, 'created_at' => $now, 'updated_at' => $now,
                ]);
                $workbookId = (int) $database->table('finance_annual_workbooks')->insertGetId([
                    'business_year' => $year, 'department_id' => $viewer->department_id, 'department_file_id' => $fileId, 'template_id' => $template->id,
                    'started_by_user_id' => $viewer->id, 'created_at' => $now,
                ]);
                DepartmentFileAudit::record($viewer, 'created', $fileId, $viewer->department_id, ['title' => $title, 'folder_id' => $folder, 'source' => 'finance_annual_template'], $now);
                $this->files->addVersion($viewer, $database->table('department_files')->where('id', $fileId)->first(), 1, $inspected, $key, 'blank', null);
                $this->audit($viewer, 'started', 'finance_annual_workbook', $workbookId, $viewer->department_id, ['year' => $year, 'template_id' => (int) $template->id], $now);
                $this->recordDay($viewer, $year, $day);

                return true;
            });
        } catch (QueryException $error) {
            // Another member started the year first: their workbook is the one, and this copy is discarded.
            if ((int) ($error->errorInfo[1] ?? 0) === 1062 && str_contains($error->getMessage(), 'finance_annual_workbooks_year_unique')) {
                $this->intake->discard($key);
                $this->access->asMember($session, fn (object $viewer): bool => $this->recordDay($viewer, $year, $day));

                return;
            }
            $this->intake->discardAfterFailure($key, $error);
        } catch (Throwable $error) {
            $this->intake->discardAfterFailure($key, $error);
        }
        if (! $created) {
            $this->intake->discard($key);
        }
    }

    /**
     * The year's workbook file and where $day sits in it, for the editor: ['file', 'year', 'sheet', 'row'], or null when the day
     * was never opened. OnlyOfficeEditor authorizes the file again.
     */
    public function fileFor(Session $session, string $day): ?array
    {
        return $this->access->asMember($session, function () use ($day): ?array {
            $row = $this->database()->table('finance_annual_days as d')->join('finance_annual_workbooks as w', 'w.id', '=', 'd.finance_annual_workbook_id')
                ->join('finance_annual_templates as t', 't.id', '=', 'w.template_id')->where('d.business_date', $day)
                ->first(['w.department_file_id', 'w.business_year', 't.day_sheet', 't.day_row']);

            return $row === null ? null : ['file' => (int) $row->department_file_id, 'year' => (int) $row->business_year, 'sheet' => $row->day_sheet,
                'row' => (int) $row->day_row + (int) FinanceReportPeriod::date($day)->format('z')];
        });
    }

    /**
     * Submits $day with the figures of the save the member saw ($version, its number). Refused, changing nothing, when the
     * day is not opened or already submitted, a newer save exists, the newest version is not a usable editor save, someone
     * is still editing (their changes are not saved yet), the template's figures are not approved, or the figures of that
     * save cannot be trusted. The business date, the save time and the submission time stay three separate facts.
     */
    public function submit(Session $session, string $day, mixed $version): void
    {
        $number = is_string($version) && preg_match('/\A[1-9][0-9]{0,8}\z/', $version) === 1 ? (int) $version : null;
        $this->access->asMember($session, function (object $viewer) use ($day, $number): void {
            $database = $this->database();
            $row = $this->rows()->where('d.business_date', $day)->where('w.department_id', $viewer->department_id)->first();
            if ($row === null) {
                throw ValidationException::withMessages(['submit' => __('finance_daily.submit_errors.not_opened')]);
            }
            $database->table('department_files')->where('id', $row->department_file_id)->lockForUpdate()->first(['id']);
            $locked = $database->table('finance_annual_days')->where('id', $row->id)->lockForUpdate()->first(['submitted_at']);
            $newest = $database->table('department_file_versions')->where('department_file_id', $row->department_file_id)->max('version_number');
            $now = $this->now();
            $refusal = match (true) {
                $locked->submitted_at !== null => 'already',
                $number === null || (int) $newest !== $number || (int) $row->version_number !== $number => 'version_changed',
                $row->source !== 'onlyoffice' || ! FinanceDailyReports::usable($this->state($row)) => 'not_saved',
                $database->table('department_file_edit_sessions')->where('department_file_id', $row->department_file_id)->where('state', 'active')
                    ->where('expires_at', '>', $now)->exists() => 'editing',
                default => null,
            };
            $figures = $refusal === null ? $this->draft($row) : null;
            $refusal ??= match ($figures['state']) {
                'values' => null,
                'not_approved' => 'not_approved',
                'unavailable' => 'unavailable',
                default => 'read_failed',
            };
            if ($refusal !== null) {
                throw ValidationException::withMessages(['submit' => __('finance_daily.submit_errors.'.$refusal, ['date' => $day, 'reason' => isset($figures['reason'])
                    ? __('finance_daily.reasons.'.$figures['reason']) : ''])]);
            }
            $database->table('finance_annual_days')->where('id', $row->id)->whereNull('submitted_at')->update([
                'submitted_version_id' => $row->version_id, 'submitted_by_user_id' => $viewer->id, 'submitted_at' => $now,
                'submitted_values_json' => json_encode($figures['values'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ]);
            $this->audit($viewer, 'day_submitted', 'finance_annual_day', (int) $row->id, (int) $row->department_id, ['date' => $day,
                'version' => (int) $row->version_number, 'submitted_at' => $now], $now);
        });
    }

    /** One opened day with its workbook's newest version and its submission, or null; callers are inside a member or Owner transaction. */
    public function day(string $day): ?object
    {
        $row = $this->rows()->where('d.business_date', $day)->first();

        return $row === null ? null : $this->present($row);
    }

    /** Opened days, newest business date first. */
    public function days(int $page, string $pageName = 'days'): LengthAwarePaginator
    {
        $days = $this->rows()->paginate(self::PER_PAGE, ['*'], $pageName, $page);
        $days->getCollection()->transform(fn (object $row): object => $this->present($row));

        return $days;
    }

    /** The newest opened days, for the Owner's recent list. */
    public function recent(int $limit): array
    {
        return $this->rows()->limit($limit)->get()->map(fn (object $row): object => $this->present($row))->all();
    }

    /** The newest opened day up to $today whose workbook has an editor save, or null. */
    public function newestSaved(string $today): ?string
    {
        return $this->rows()->where('v.source', 'onlyoffice')->where('d.business_date', '<=', $today)
            ->select('d.business_date')->value('d.business_date');
    }

    /**
     * One day's figures in the headline shape of FinanceDailyReports::figures, plus 'submission' (null, or when, by whom and
     * from which version) and 'changed' (a newer save reads differently for this day, or cannot be read). A submitted day
     * always shows its submitted figures.
     */
    public function figures(object $row): array
    {
        if ($row->submitted_at === null) {
            return $this->draft($row) + ['submission' => null, 'changed' => false];
        }
        $values = json_decode((string) $row->submitted_values_json, true, 8, JSON_THROW_ON_ERROR);
        $changed = false;
        if ((int) $row->version_id !== (int) $row->submitted_version_id) {
            $latest = $this->draft($row);
            $changed = $latest['state'] !== 'values' || $latest['values'] !== $values;
        }

        return ['state' => 'values', 'reason' => null, 'values' => $values, 'changed' => $changed,
            'submission' => ['at' => $row->submitted_at, 'by_ar' => $row->submitter_name_ar, 'by_en' => $row->submitter_name_en, 'version' => (int) $row->submitted_version_number],
        ] + $this->saved($row);
    }

    /**
     * The newest usable, intact version of the workbook that holds $day, after recording the access; $savedOnly (the Owner)
     * refuses a workbook never saved from the editor. Null otherwise.
     */
    public function servable(string $day, object $actor, string $event, bool $savedOnly): ?object
    {
        $row = $this->rows()->where('d.business_date', $day)->first();
        if ($row === null || ! FinanceDailyReports::usable($this->state($row)) || ($savedOnly && $row->source !== 'onlyoffice')) {
            return null;
        }
        $version = $this->database()->table('department_file_versions')->where('id', $row->version_id)
            ->first(['id', 'version_number', 'storage_key', 'original_name', 'mime_type', 'size_bytes', 'sha256', 'scan_status', 'unscanned_at']);
        if (! $this->intake->intact($version)) {
            Log::warning('finance_annual_workbook_copy_unusable', ['version' => (int) $version->id]);

            return null;
        }
        $unscanned = $this->readiness->unscanned($version);
        $this->audit($actor, $event, 'finance_annual_workbook', (int) $row->workbook_id, (int) $row->department_id, ['date' => $day,
            'version' => (int) $version->version_number, ...($unscanned ? ['unscanned' => true] : [])], $this->now());
        $version->path = $this->intake->path($version->storage_key);
        $version->unscanned = $unscanned;
        $version->title = trans('finance_daily.annual_file_title', ['year' => (int) $row->business_year], 'ar');
        unset($version->storage_key);

        return $version;
    }

    /** The year's workbook exists: records $day (once) and returns true; otherwise false. */
    private function recordDay(object $viewer, int $year, string $day): bool
    {
        $database = $this->database();
        $workbook = $database->table('finance_annual_workbooks')->where('business_year', $year)->first(['id', 'department_id']);
        if ($workbook === null) {
            return false;
        }
        $now = $this->now();
        $inserted = $database->table('finance_annual_days')->insertOrIgnore([
            'finance_annual_workbook_id' => $workbook->id, 'business_date' => $day, 'opened_by_user_id' => $viewer->id, 'opened_at' => $now,
        ]);
        if ($inserted === 1) {
            $this->audit($viewer, 'day_opened', 'finance_annual_day', (int) $database->table('finance_annual_days')->where('business_date', $day)->value('id'),
                (int) $workbook->department_id, ['date' => $day, 'year' => $year], $now);
        }

        return true;
    }

    /** A day row as the screens use it: the version state, the annual marker and the submission state. */
    private function present(object $row): object
    {
        $row->annual = true;
        $row->state = $this->state($row);
        $row->submission_state = $row->submitted_at === null ? 'draft' : 'submitted';

        return $row;
    }

    private function state(object $row): string
    {
        return FinanceDailyReports::versionState($this->readiness->state((object) ['scan_status' => $row->scan_status, 'unscanned_at' => $row->unscanned_at]), $row->source);
    }

    /** The day's figures from the newest version, as for a daily report: values, not_saved, not_usable, not_approved, unavailable or read_failed. */
    private function draft(object $row): array
    {
        $figures = $this->saved($row) + ['state' => 'values', 'reason' => null, 'values' => []];
        if ($row->source !== 'onlyoffice') {
            return ['state' => 'not_saved'] + $figures;
        }
        $state = $this->state($row);
        if (! FinanceDailyReports::usable($state)) {
            return ['state' => 'not_usable', 'reason' => $state] + $figures;
        }
        $approved = FinanceDailyReportTemplates::approved($this->database()->table('finance_annual_templates')->where('id', $row->template_id)->first());
        if ($approved === null) {
            return ['state' => 'not_approved'] + $figures;
        }
        $stored = $this->stored((int) $row->id, (int) $row->version_id) ?? $this->project($row, $approved);
        if ($stored === null) {
            return ['state' => 'read_failed'] + $figures;
        }
        if ($stored->outcome !== 'values') {
            return ['state' => 'unavailable', 'reason' => $stored->reason] + $figures;
        }

        return ['values' => json_decode($stored->values_json, true, 8, JSON_THROW_ON_ERROR)] + $figures;
    }

    private function saved(object $row): array
    {
        return ['version' => (int) $row->version_number, 'saved_at' => $row->version_created_at, 'saved_by_ar' => $row->saver_name_ar,
            'saved_by_en' => $row->saver_name_en, 'saved' => $row->source === 'onlyoffice', 'annual' => true, 'year' => (int) $row->business_year];
    }

    /**
     * Reads the day's row of one persisted version once and freezes the result; as FinanceDailyReports::project, a copy that
     * no longer matches its size and hash is a read failure that is not frozen.
     */
    private function project(object $row, array $approved): ?object
    {
        $version = $this->database()->table('department_file_versions')->where('id', $row->version_id)->first(['id', 'storage_key', 'size_bytes', 'sha256']);
        try {
            if ($version === null || ! $this->intake->intact($version)) {
                Log::warning('finance_annual_workbook_copy_unusable', ['version' => (int) $row->version_id]);

                return null;
            }
            $result = $this->workbook->readDay($this->intake->path($version->storage_key), $approved, $row->business_date);
        } catch (Throwable $error) {
            Log::warning('finance_annual_workbook_read_failed', ['version' => (int) $row->version_id, 'exception' => $error::class]);

            return null;
        }
        $values = $result['outcome'] === 'values';
        $this->database()->table('finance_annual_day_metrics')->insertOrIgnore([
            'finance_annual_day_id' => $row->id, 'department_file_version_id' => $row->version_id, 'contract_version' => FinanceDailyReportWorkbook::CONTRACT_VERSION,
            'outcome' => $values ? 'values' : 'unavailable', 'reason' => $values ? null : $result['reason'],
            'values_json' => $values ? json_encode($result['values'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : null,
            'computed_at' => $this->database()->raw('UTC_TIMESTAMP(6)'),
        ]);

        return $this->stored((int) $row->id, (int) $row->version_id);
    }

    private function stored(int $dayId, int $versionId): ?object
    {
        return $this->database()->table('finance_annual_day_metrics')->where('finance_annual_day_id', $dayId)->where('department_file_version_id', $versionId)
            ->where('contract_version', FinanceDailyReportWorkbook::CONTRACT_VERSION)->first(['outcome', 'reason', 'values_json']);
    }

    /** Opened days with their workbook's newest version (and its author) and their submission, newest business date first; never a storage key. */
    private function rows(): Builder
    {
        return $this->database()->table('finance_annual_days as d')->join('finance_annual_workbooks as w', 'w.id', '=', 'd.finance_annual_workbook_id')
            ->join('users as o', 'o.id', '=', 'd.opened_by_user_id')
            ->leftJoin('users as su', 'su.id', '=', 'd.submitted_by_user_id')
            ->leftJoin('department_file_versions as sv', 'sv.id', '=', 'd.submitted_version_id')
            ->join('department_file_versions as v', 'v.id', '=', DB::raw('(SELECT lv.id FROM department_file_versions lv WHERE lv.department_file_id = w.department_file_id ORDER BY lv.version_number DESC LIMIT 1)'))
            ->join('users as vu', 'vu.id', '=', 'v.created_by_user_id')
            ->select(self::ROW)->orderByDesc('d.business_date');
    }

    private function audit(object $actor, string $event, string $subject, int $id, int $departmentId, array $after, string $now): void
    {
        $this->database()->table('audit_events')->insert([
            'event_type' => 'finance_annual_workbook.'.$event, 'actor_user_id' => $actor->id, 'actor_role_id' => $actor->role_id, 'actor_department_id' => $actor->department_id,
            'subject_type' => $subject, 'subject_id' => $id, 'department_id' => $departmentId,
            'after_json' => json_encode($after, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'result' => 'success', 'occurred_at' => $now,
        ]);
    }

    private function now(): string
    {
        return $this->database()->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
    }

    private function database(): ConnectionInterface
    {
        return DB::connection('mariadb');
    }
}
