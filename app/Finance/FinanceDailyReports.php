<?php

namespace App\Finance;

use App\DepartmentFiles\DepartmentFileAudit;
use App\DepartmentFiles\DepartmentFileIntake;
use App\DepartmentFiles\DepartmentFileReadiness;
use App\DepartmentFiles\DepartmentFiles;
use App\Identity\OwnerSessions;
use DateTimeImmutable;
use DateTimeZone;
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
 * FIN-DAILY-REPORT: one comprehensive report workbook per Damascus business date, shared by the Finance group and read by the
 * Owner. The workbook is a Finance administrative file started from the approved template, so its versions, editor sessions,
 * scan readiness and saves follow the existing administrative-file and ONLYOFFICE rules; this class adds the date, the group
 * grant and the headline figures. Figures come only from the newest persisted editor save of a report: read once per saved
 * version under the reader contract and frozen, never from unsaved edits and never recalculated. A report that is not saved,
 * not usable, not approved for figures or unreadable shows its state, never a number; amounts stay in their own currency.
 *
 * FIN-ANNUAL-WORKBOOK: a date on or after its year's annual cutover (FinanceDailyReportTemplates::annualFor) is opened in the
 * year's shared workbook (FinanceAnnualReports) instead; every other date, and every daily report already started, keeps this
 * class's daily path unchanged. The headline and the Owner's list read both, and compare a day with the calendar day before
 * it wherever that day's report lives, so the cutover and the year rollover need no special case.
 */
final class FinanceDailyReports
{
    public const PER_PAGE = 25;

    public const RECENT = 7;

    private const ROW = ['r.id', 'r.business_date', 'r.department_id', 'r.department_file_id', 'r.template_id', 'r.created_at',
        's.display_name_ar as starter_name_ar', 's.display_name_en as starter_name_en', 'v.id as version_id', 'v.version_number', 'v.source',
        'v.scan_status', 'v.unscanned_at', 'v.created_at as version_created_at', 'vu.display_name_ar as saver_name_ar', 'vu.display_name_en as saver_name_en'];

    public function __construct(
        private readonly FinanceWorkspaceAccess $access,
        private readonly OwnerSessions $owners,
        private readonly FinanceDailyReportTemplates $templates,
        private readonly FinanceDailyReportWorkbook $workbook,
        private readonly DepartmentFiles $files,
        private readonly DepartmentFileIntake $intake,
        private readonly DepartmentFileReadiness $readiness,
        private readonly FinanceAnnualReports $annual,
    ) {}

    /** The Finance home: today's report state, the headline figures and whether a template exists. */
    public function home(Session $session): array
    {
        return $this->access->asMember($session, function (object $viewer): array {
            $today = FinanceReportPeriod::today();

            return ['viewer' => $viewer, 'today' => $today, 'report' => $this->todayRow($today), 'template' => $this->templateState($today),
                'annualYear' => $this->templates->annualFor($today)?->business_year, 'headline' => $this->headline($today)];
        });
    }

    /**
     * The Finance group's report history, newest business date first, with today's report and the headline figures; the days
     * opened in annual workbooks are listed separately ('days', page $daysPage).
     */
    public function index(Session $session, int $page, int $daysPage = 1): array
    {
        return $this->access->asMember($session, function (object $viewer) use ($page, $daysPage): array {
            $today = FinanceReportPeriod::today();

            return ['viewer' => $viewer, 'today' => $today, 'report' => $this->todayRow($today), 'template' => $this->templateState($today),
                'annualYear' => $this->templates->annualFor($today)?->business_year, 'headline' => $this->headline($today), 'reports' => $this->history($page),
                'days' => $this->annual->days($daysPage)];
        });
    }

    private function todayRow(string $today): ?object
    {
        $row = $this->rows()->where('r.business_date', $today)->first();
        if ($row === null) {
            return $this->annual->day($today);
        }
        $row->state = $this->state($row);

        return $row;
    }

    /** The Owner's matching read-only section: the same headline figures and the latest reports. */
    public function forOwner(Session $session): array
    {
        return $this->owners->transactionAsCurrent($session, function (): array {
            $today = FinanceReportPeriod::today();

            $recent = $this->rows()->limit(self::RECENT)->get()->each(fn (object $row) => $row->state = $this->state($row))->all();
            $recent = [...$recent, ...$this->annual->recent(self::RECENT)];
            usort($recent, fn (object $a, object $b): int => strcmp($b->business_date, $a->business_date));

            return ['today' => $today, 'headline' => $this->headline($today), 'recent' => array_slice($recent, 0, self::RECENT)];
        });
    }

    /**
     * Starts the report of a business date from the current template, or returns the existing one untouched: a repeated or
     * concurrent start of the same date never creates a second workbook or replaces the first. Returns the Y-m-d date.
     */
    public function start(Session $session, mixed $date): string
    {
        $day = $this->businessDate($date);
        $route = $this->access->asMember($session, fn (): string|object => $this->route($day));
        if (is_object($route)) {
            $this->annual->open($session, $day, $route);

            return $day;
        }
        if ($route === 'daily_exists') {
            return $day;
        }
        $template = $this->templates->current();
        if ($template === null) {
            throw ValidationException::withMessages(['date' => __('finance_daily.template_missing')]);
        }
        $title = trans('finance_daily.file_title', ['date' => $day], 'ar');
        $inspected = $this->intake->intact($template)
            ? $this->intake->inspectPath($this->intake->path($template->storage_key), $title.'.xlsx', DepartmentFileIntake::XLSX) : null;
        if ($inspected === null) {
            Log::warning('finance_daily_report_template_unusable', ['template' => (int) $template->id]);
            throw ValidationException::withMessages(['date' => __('finance_daily.template_unusable')]);
        }
        $key = $this->intake->stage($inspected);
        try {
            $created = $this->access->asMember($session, function (object $viewer) use ($day, $template, $title, $inspected, $key): bool {
                $database = $this->database();
                if ($database->table('finance_daily_reports')->where('business_date', $day)->lockForUpdate()->exists()) {
                    return false;
                }
                $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
                // The workbook's folder exists only to satisfy the file's ownership keys; it is hidden from the administrative screens.
                $folder = (int) $database->table('department_file_folders')->insertGetId([
                    'department_id' => $viewer->department_id, 'owner_user_id' => $viewer->id, 'parent_id' => null,
                    'name' => 'finance-daily-report-'.$day.'-'.bin2hex(random_bytes(4)), 'created_at' => $now, 'updated_at' => $now,
                ]);
                $fileId = (int) $database->table('department_files')->insertGetId([
                    'department_id' => $viewer->department_id, 'owner_user_id' => $viewer->id, 'folder_id' => $folder, 'title' => $title,
                    'creator_role_key' => $viewer->role, 'current_version_id' => null, 'created_at' => $now, 'updated_at' => $now,
                ]);
                $reportId = (int) $database->table('finance_daily_reports')->insertGetId([
                    'business_date' => $day, 'department_id' => $viewer->department_id, 'department_file_id' => $fileId, 'template_id' => $template->id,
                    'started_by_user_id' => $viewer->id, 'created_at' => $now,
                ]);
                DepartmentFileAudit::record($viewer, 'created', $fileId, $viewer->department_id, ['title' => $title, 'folder_id' => $folder, 'source' => 'finance_daily_template'], $now);
                $this->files->addVersion($viewer, $database->table('department_files')->where('id', $fileId)->first(), 1, $inspected, $key, 'blank', null);
                $this->audit($viewer, 'started', $reportId, $viewer->department_id, ['date' => $day, 'template_id' => (int) $template->id], $now);

                return true;
            });
        } catch (QueryException $error) {
            // Another member started the same date first: their report is the one, and this copy is discarded.
            if ((int) ($error->errorInfo[1] ?? 0) === 1062 && str_contains($error->getMessage(), 'finance_daily_reports_date_unique')) {
                $this->intake->discard($key);

                return $day;
            }
            $this->intake->discardAfterFailure($key, $error);
        } catch (Throwable $error) {
            $this->intake->discardAfterFailure($key, $error);
        }
        if (! $created) {
            $this->intake->discard($key);
        }

        return $day;
    }

    /**
     * Which report a date belongs to: 'daily_exists' (its daily report, kept as it is), the covering annual template, or
     * 'daily'. A year without an annual template after an earlier annual cutover is refused rather than silently started as
     * a daily report.
     */
    private function route(string $day): string|object
    {
        if ($this->database()->table('finance_daily_reports')->where('business_date', $day)->exists()) {
            return 'daily_exists';
        }
        $annual = $this->templates->annualFor($day);
        if ($annual === null && $this->templates->annualBefore((int) substr($day, 0, 4))) {
            throw ValidationException::withMessages(['date' => __('finance_daily.annual_template_missing', ['year' => substr($day, 0, 4)])]);
        }

        return $annual ?? 'daily';
    }

    /**
     * The workbook file of a date's report for the editor, or null when there is none: ['file' => id, 'annual' => null] for a
     * daily report, or 'annual' => [year, sheet, row] locating the day in its year's shared workbook. OnlyOfficeEditor authorizes again.
     */
    public function fileFor(Session $session, mixed $date): ?array
    {
        $day = FinanceReportPeriod::date($date)?->format('Y-m-d');
        if ($day === null) {
            return null;
        }
        $daily = $this->access->asMember($session, fn (): mixed => $this->database()->table('finance_daily_reports')->where('business_date', $day)->value('department_file_id'));
        if ($daily !== null) {
            return ['file' => (int) $daily, 'annual' => null];
        }
        $annual = $this->annual->fileFor($session, $day);

        return $annual === null ? null : ['file' => $annual['file'], 'annual' => $annual];
    }

    /** FIN-ANNUAL-WORKBOOK: submits an opened annual day with the save the member confirmed (FinanceAnnualReports::submit). Returns the date. */
    public function submit(Session $session, mixed $date, mixed $version): string
    {
        $day = FinanceReportPeriod::date($date)?->format('Y-m-d') ?? throw ValidationException::withMessages(['submit' => __('finance_daily.date_invalid')]);
        $this->annual->submit($session, $day, $version);

        return $day;
    }

    /** The newest usable, intact version of a date's report for a Finance member, after recording the access; null otherwise. */
    public function download(Session $session, mixed $date): ?object
    {
        return $this->access->asMember($session, fn (object $viewer): ?object => $this->servable($date, $viewer, 'downloaded'));
    }

    public function ownerDownload(Session $session, mixed $date): ?object
    {
        return $this->owners->transactionAsCurrent($session, fn (object $owner): ?object => $this->servable($date, $this->ownerActor($owner), 'downloaded', true));
    }

    /** The saved version the Owner reads in the read-only viewer, after recording the access; null when there is nothing saved and usable. */
    public function ownerView(Session $session, mixed $date): ?object
    {
        return $this->owners->transactionAsCurrent($session, fn (object $owner): ?object => $this->servable($date, $this->ownerActor($owner), 'viewed', true));
    }

    /**
     * The display state of a report row's newest version: not_saved (still the template copy), saved, unscanned (saved, usable
     * under the Staging exception), pending_scan or rejected.
     */
    public function state(object $row): string
    {
        return self::versionState($this->readiness->state((object) ['scan_status' => $row->scan_status, 'unscanned_at' => $row->unscanned_at]), $row->source);
    }

    /** The display state of a version from its readiness state and source; shared with the annual workbook. */
    public static function versionState(string $readiness, string $source): string
    {
        if ($source !== 'onlyoffice') {
            return in_array($readiness, ['available', 'unscanned'], true) ? 'not_saved' : $readiness;
        }

        return $readiness === 'available' ? 'saved' : $readiness;
    }

    /** Whether a row's newest version may be opened, downloaded or read for figures now. */
    public static function usable(string $state): bool
    {
        return in_array($state, ['not_saved', 'saved', 'unscanned'], true);
    }

    /**
     * The headline figures: the newest business date up to $today whose report has a persisted editor save, compared in each
     * currency with the report of the calendar day before it. 'date' is null when no report was ever saved.
     */
    private function headline(string $today): array
    {
        $daily = $this->rows()->where('v.source', 'onlyoffice')->where('r.business_date', '<=', $today)
            ->select('r.business_date')->value('r.business_date');
        $annual = $this->annual->newestSaved($today);
        $date = max((string) $daily, (string) $annual);
        if ($date === '') {
            return ['date' => null, 'today' => $today];
        }
        $current = $this->dayFigures($date);
        $previousDate = (new DateTimeImmutable($date, new DateTimeZone(FinanceReportPeriod::TIMEZONE)))->modify('-1 day')->format('Y-m-d');
        $previous = $this->dayFigures($previousDate) ?? ['state' => 'missing', 'values' => []];
        $metrics = [];
        foreach (array_keys(FinanceDailyReportWorkbook::METRICS) as $metric) {
            foreach ($current['values'][$metric] ?? [] as $currency => $value) {
                $before = $previous['values'][$metric][$currency] ?? null;
                $metrics[$metric][$currency] = $value + [
                    'previous' => ($before['state'] ?? null) === 'ok' ? $before['value'] : null,
                    'difference' => $value['state'] === 'ok' && ($before['state'] ?? null) === 'ok' ? self::difference($value['value'], $before['value']) : null,
                ];
            }
        }
        // Revenue is dated the day before by contract and shown with that date; a change between two revenue days means nothing.
        foreach (array_keys(FinanceDailyReportWorkbook::OPTIONAL_METRICS) as $metric) {
            foreach ($current['values'][$metric] ?? [] as $currency => $value) {
                $metrics[$metric][$currency] = $value + ['previous' => null, 'difference' => null];
            }
        }

        return ['date' => $date, 'today' => $today, 'previous_date' => $previousDate, 'previous_state' => $previous['state']] + $current + ['metrics' => $metrics];
    }

    /** One date's figures from its daily report or its opened annual day, or null when the date has neither. */
    private function dayFigures(string $date): ?array
    {
        $row = $this->rows()->where('r.business_date', $date)->first();
        if ($row !== null) {
            return $this->figures($row);
        }
        $day = $this->annual->day($date);

        return $day === null ? null : $this->annual->figures($day);
    }

    /**
     * One report's figures from its newest version: 'values' (with per-currency outcomes), or not_saved, not_usable,
     * not_approved, unavailable (with the frozen workbook reason) or read_failed (this read only; the next read tries again).
     */
    private function figures(object $row): array
    {
        $figures = ['state' => 'values', 'reason' => null, 'values' => [], 'version' => (int) $row->version_number, 'saved_at' => $row->version_created_at,
            'saved_by_ar' => $row->saver_name_ar, 'saved_by_en' => $row->saver_name_en, 'saved' => $row->source === 'onlyoffice'];
        $state = $this->state($row);
        if ($row->source !== 'onlyoffice') {
            return ['state' => 'not_saved'] + $figures;
        }
        if (! self::usable($state)) {
            return ['state' => 'not_usable', 'reason' => $state] + $figures;
        }
        $approved = FinanceDailyReportTemplates::approved($this->database()->table('finance_daily_report_templates')->where('id', $row->template_id)->first());
        if ($approved === null) {
            return ['state' => 'not_approved'] + $figures;
        }
        $stored = $this->stored((int) $row->version_id) ?? $this->project($row, $approved);
        if ($stored === null) {
            return ['state' => 'read_failed'] + $figures;
        }
        if ($stored->outcome !== 'values') {
            return ['state' => 'unavailable', 'reason' => $stored->reason] + $figures;
        }

        return ['values' => json_decode($stored->values_json, true, 8, JSON_THROW_ON_ERROR)] + $figures;
    }

    /**
     * Reads one persisted version once and freezes the result. A copy that no longer matches its recorded size and hash is a
     * read failure that is not frozen; any outcome of reading proven bytes is, since the same bytes always read the same.
     * A concurrent read of the same version keeps the first frozen row.
     */
    private function project(object $row, array $approved): ?object
    {
        $version = $this->database()->table('department_file_versions')->where('id', $row->version_id)->first(['id', 'storage_key', 'size_bytes', 'sha256']);
        try {
            if ($version === null || ! $this->intake->intact($version)) {
                Log::warning('finance_daily_report_copy_unusable', ['version' => (int) $row->version_id]);

                return null;
            }
            $result = $this->workbook->read($this->intake->path($version->storage_key), $approved, $row->business_date);
        } catch (Throwable $error) {
            Log::warning('finance_daily_report_read_failed', ['version' => (int) $row->version_id, 'exception' => $error::class]);

            return null;
        }
        $values = $result['outcome'] === 'values';
        $this->database()->table('finance_daily_report_metrics')->insertOrIgnore([
            'finance_daily_report_id' => $row->id, 'department_file_version_id' => $row->version_id, 'contract_version' => FinanceDailyReportWorkbook::CONTRACT_VERSION,
            'outcome' => $values ? 'values' : 'unavailable', 'reason' => $values ? null : $result['reason'],
            'values_json' => $values ? json_encode($result['values'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : null,
            'computed_at' => $this->database()->raw('UTC_TIMESTAMP(6)'),
        ]);

        return $this->stored((int) $row->version_id);
    }

    private function stored(int $versionId): ?object
    {
        return $this->database()->table('finance_daily_report_metrics')->where('department_file_version_id', $versionId)
            ->where('contract_version', FinanceDailyReportWorkbook::CONTRACT_VERSION)->first(['outcome', 'reason', 'values_json']);
    }

    /** A stored UTC instant as Damascus wall time for display. */
    public static function local(?string $utc): string
    {
        return $utc === null ? '' : (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(FinanceReportPeriod::TIMEZONE))->format('Y-m-d H:i');
    }

    /** current - previous in the same currency, exact to the cent, signed ("+12.50", "-3.00", "0.00"). */
    public static function difference(string $current, string $previous): string
    {
        $cents = self::cents($current) - self::cents($previous);
        $text = intdiv(abs($cents), 100).'.'.str_pad((string) (abs($cents) % 100), 2, '0', STR_PAD_LEFT);

        return ($cents > 0 ? '+' : ($cents < 0 ? '-' : '')).$text;
    }

    private static function cents(string $value): int
    {
        [$whole, $fraction] = array_pad(explode('.', ltrim($value, '-')), 2, '0');
        $cents = (int) $whole * 100 + (int) str_pad(substr($fraction, 0, 2), 2, '0');

        return str_starts_with($value, '-') ? -$cents : $cents;
    }

    private function history(int $page): LengthAwarePaginator
    {
        $reports = $this->rows()->paginate(self::PER_PAGE, ['*'], 'page', $page);
        $reports->getCollection()->each(fn (object $row) => $row->state = $this->state($row));

        return $reports;
    }

    /** Report rows with their starter and newest version (and its author), newest business date first; never a storage key. */
    private function rows(): Builder
    {
        return $this->database()->table('finance_daily_reports as r')->join('users as s', 's.id', '=', 'r.started_by_user_id')
            ->join('department_file_versions as v', 'v.id', '=', DB::raw('(SELECT lv.id FROM department_file_versions lv WHERE lv.department_file_id = r.department_file_id ORDER BY lv.version_number DESC LIMIT 1)'))
            ->join('users as vu', 'vu.id', '=', 'v.created_by_user_id')
            ->select(self::ROW)->orderByDesc('r.business_date');
    }

    /**
     * For $today: none (nothing provisioned), unapproved (reports work, no figures) or approved; of the annual template when
     * today is covered by one, otherwise of the daily template.
     */
    private function templateState(string $today): string
    {
        $template = $this->templates->annualFor($today) ?? $this->templates->current();

        return $template === null ? 'none' : ($template->metrics_approved_at === null ? 'unapproved' : 'approved');
    }

    /**
     * The newest usable, intact version of a date's report (or of the annual workbook holding that opened day); $savedOnly
     * (the Owner) refuses a report that was never saved.
     */
    private function servable(mixed $date, object $actor, string $event, bool $savedOnly = false): ?object
    {
        $day = FinanceReportPeriod::date($date)?->format('Y-m-d');
        $row = $day === null ? null : $this->rows()->where('r.business_date', $day)->first();
        if ($row === null && $day !== null) {
            return $this->annual->servable($day, $actor, $event, $savedOnly);
        }
        if ($row === null || ! self::usable($this->state($row)) || ($savedOnly && $row->source !== 'onlyoffice')) {
            return null;
        }
        $version = $this->database()->table('department_file_versions')->where('id', $row->version_id)
            ->first(['id', 'version_number', 'storage_key', 'original_name', 'mime_type', 'size_bytes', 'sha256', 'scan_status', 'unscanned_at']);
        if (! $this->intake->intact($version)) {
            Log::warning('finance_daily_report_copy_unusable', ['version' => (int) $version->id]);

            return null;
        }
        $unscanned = $this->readiness->unscanned($version);
        $this->audit($actor, $event, (int) $row->id, (int) $row->department_id, ['date' => $day, 'version' => (int) $version->version_number,
            ...($unscanned ? ['unscanned' => true] : [])], $this->database()->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now);
        $version->path = $this->intake->path($version->storage_key);
        $version->unscanned = $unscanned;
        $version->title = trans('finance_daily.file_title', ['date' => $day], 'ar');
        unset($version->storage_key);

        return $version;
    }

    private function businessDate(mixed $date): string
    {
        $day = FinanceReportPeriod::date($date)?->format('Y-m-d');
        if ($day === null) {
            throw ValidationException::withMessages(['date' => __('finance_daily.date_invalid')]);
        }
        if ($day > FinanceReportPeriod::today()) {
            throw ValidationException::withMessages(['date' => __('finance_daily.date_future')]);
        }

        return $day;
    }

    private function ownerActor(object $owner): object
    {
        return (object) ['id' => (int) $owner->id, 'role_id' => (int) $owner->current_role_id,
            'department_id' => $owner->current_department_id === null ? null : (int) $owner->current_department_id];
    }

    private function audit(object $actor, string $event, int $id, int $departmentId, array $after, string $now): void
    {
        $this->database()->table('audit_events')->insert([
            'event_type' => 'finance_daily_report.'.$event, 'actor_user_id' => $actor->id, 'actor_role_id' => $actor->role_id, 'actor_department_id' => $actor->department_id,
            'subject_type' => 'finance_daily_report', 'subject_id' => $id, 'department_id' => $departmentId,
            'after_json' => json_encode($after, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'result' => 'success', 'occurred_at' => $now,
        ]);
    }

    private function database(): ConnectionInterface
    {
        return DB::connection('mariadb');
    }
}
