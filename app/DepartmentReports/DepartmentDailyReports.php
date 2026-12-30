<?php

namespace App\DepartmentReports;

use App\Attendance\AttendanceToday;
use App\Finance\FinanceReportPeriod;
use App\Finance\FinanceWorkbookReports;
use App\Identity\IdentityEmailTransport;
use App\ReportRecipients\ReportCopies;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * DEPARTMENT-DAILY-REPORTS "my daily report": one report per department and Damascus business date (the civil date of the
 * server instant, D-044), written by the department's writers (DepartmentReportAccess) and sent once to the Owner.
 *
 * - A draft is the department's own text (title, narrative, optional obstacles) with an optimistic lock_version, so two
 *   writers never overwrite each other silently. Drafts are never shown to the Owner.
 * - Preview composes exactly what sending would freeze now: the saved text, the writer and department, and the facts read
 *   on the server for that department (DepartmentReportFacts). Sending composes the same, renders the Word document (and
 *   the spreadsheet when there are detail rows) into private files, then in one writer transaction freezes the payload and
 *   the files on the row if it is still the same draft of the same day. The unique day row is the idempotency: a double
 *   click, a second writer or a retry finds the report already sent and creates nothing; files of a losing attempt are
 *   removed. A sent report is never written again; there is no correction or revision in this slice.
 * - After the commit the stored files are mailed once to the Owner (DepartmentReportMail) under a pending -> sending claim,
 *   as AttendanceDaySummaries does; a claim abandoned mid-send reads as unknown after the identity lease. Only a failed (or a
 *   never attempted) delivery may be tried again, deliberately, with the same files. The Owner's additional recipients then
 *   get their own private copies (ReportCopies), only when the Owner has a verified address; their outcome never changes the Owner's.
 * - FIN-V5-29: a FINANCE writer may choose own workspace workbooks with the draft; sending copies them as they are then and
 *   freezes the copies with the report (FinanceWorkbookReports). They are read on the report's pages, not mailed.
 * - The Owner reads every sent report by date and department, with the departments that have not sent; writers read their
 *   own current department's sent reports. Everything else is refused like an unknown report.
 */
final class DepartmentDailyReports
{
    public const RECENT = 10;

    public const TITLE_MAX = 200;

    public const SUMMARY_MAX = 10000;

    public const OBSTACLES_MAX = 5000;

    private const DEPARTMENT = '/\A[A-Z][A-Z0-9_]{0,31}\z/D';

    public function __construct(
        private readonly DepartmentReportAccess $access,
        private readonly DepartmentReportFacts $facts,
        private readonly DepartmentReportFiles $files,
        private readonly DepartmentReportDocument $document,
        private readonly DepartmentReportWorkbook $workbook,
        private readonly DepartmentReportMail $mail,
        private readonly AttendanceToday $today,
        private readonly ReportCopies $copies,
        private readonly FinanceWorkbookReports $workbooks,
    ) {}

    /** The writer's page: today's draft or sent report, a suggested title and the department's latest sent reports. */
    public function page(Session $session, string $locale): array
    {
        return $this->access->asWriter($session, function (object $writer) use ($locale): array {
            $date = DepartmentReportFacts::reportDate($this->now());
            $report = $this->day($writer->department_id, $date);

            return ['writer' => $writer, 'date' => $date, 'report' => $report === null ? null : $this->summary($report), 'provider' => DepartmentReportFacts::provider($writer->department_code),
                'title' => trans('department_reports.default_title', ['department' => AttendanceToday::name((array) $writer, 'department', $locale), 'date' => $date], $locale),
                'recent' => $this->summaries($this->rows()->where('department_id', $writer->department_id)->where('status', 'submitted')
                    ->orderByDesc('report_date')->limit(self::RECENT)->get()->all()),
                'workbooks' => $report === null || $report->status === 'draft' ? $this->workbooks->choices($writer, $report?->id === null ? null : (int) $report->id) : null];
        });
    }

    /** @return array{date: string, state: 'none'|'draft'|'submitted'} the home entry's state of today's report */
    public function entry(Session $session): array
    {
        return $this->access->asWriter($session, function (object $writer): array {
            $date = DepartmentReportFacts::reportDate($this->now());
            $status = $this->database()->table('department_daily_reports')->where('department_id', $writer->department_id)->where('report_date', $date)->value('status');

            return ['date' => $date, 'state' => $status ?? 'none'];
        });
    }

    /**
     * Creates or updates today's draft. lock_version is the version the form was opened with (0 for a new draft).
     *
     * @return array{id: int, lock_version: int}
     */
    public function save(Session $session, array $input): array
    {
        $fields = $this->fields($input);
        $expected = $this->version($input['lock_version'] ?? null);
        // FIN-V5-29: present only when the form showed the workbook choice, so another form never clears it.
        $picks = array_key_exists('finance_workbooks', $input) ? ['ids' => $input['finance_workbooks']] : null;
        try {
            return $this->access->asWriter($session, function (object $writer) use ($fields, $expected, $picks): array {
                $database = $this->database();
                $now = $this->now();
                $date = DepartmentReportFacts::reportDate($now);
                $row = $database->table('department_daily_reports')->where('department_id', $writer->department_id)->where('report_date', $date)->lockForUpdate()->first();
                if ($row === null) {
                    if ($expected !== 0) {
                        throw $this->refusal('stale');
                    }
                    $id = (int) $database->table('department_daily_reports')->insertGetId($fields + [
                        'department_id' => $writer->department_id, 'report_date' => $date, 'status' => 'draft', 'lock_version' => 1,
                        'created_by_user_id' => $writer->id, 'updated_by_user_id' => $writer->id, 'delivery_attempts' => 0, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                    if ($picks !== null) {
                        $this->workbooks->pick($writer, $id, $picks['ids']);
                    }

                    return ['id' => $id, 'lock_version' => 1];
                }
                if ($row->status !== 'draft') {
                    throw $this->refusal('already_sent');
                }
                if ((int) $row->lock_version !== $expected) {
                    throw $this->refusal('stale');
                }
                $database->table('department_daily_reports')->where('id', $row->id)->update($fields + ['lock_version' => $expected + 1,
                    'updated_by_user_id' => $writer->id, 'updated_at' => $now]);
                if ($picks !== null) {
                    $this->workbooks->pick($writer, (int) $row->id, $picks['ids']);
                }

                return ['id' => (int) $row->id, 'lock_version' => $expected + 1];
            });
        } catch (UniqueConstraintViolationException) {
            // Another writer of the department created today's draft at the same moment.
            throw $this->refusal('stale');
        } catch (QueryException $error) {
            // Two first saves of the same day can also meet as a deadlock on the day's index gap; the later one reloads.
            if ((int) ($error->errorInfo[1] ?? 0) === 1213) {
                throw $this->refusal('stale');
            }
            throw $error;
        }
    }

    /** What sending would freeze now, with the saved draft's version; no draft yet is refused. */
    public function preview(Session $session): array
    {
        $composed = $this->compose($session);
        if ($composed['draft'] === null || $composed['draft']->status !== 'draft') {
            throw $this->refusal($composed['draft'] === null ? 'no_draft' : 'already_sent');
        }

        return ['payload' => $composed['payload'], 'lock_version' => (int) $composed['draft']->lock_version, 'ready' => $this->sendable($composed['draft']),
            'workbooks' => $composed['workbooks']];
    }

    /**
     * Freezes and sends today's draft opened at $lockVersion, or returns the report already sent today without sending again.
     *
     * @return array{id: int, replayed: bool, state: string, error: ?string}
     */
    public function send(Session $session, mixed $lockVersion): array
    {
        $expected = $this->version($lockVersion);
        $composed = $this->compose($session);
        $draft = $composed['draft'];
        if ($draft === null) {
            throw $this->refusal('no_draft');
        }
        if ($draft->status === 'submitted') {
            return $this->outcome((int) $draft->id, true);
        }
        if ((int) $draft->lock_version !== $expected) {
            throw $this->refusal('stale');
        }
        if (! $this->sendable($draft)) {
            throw ValidationException::withMessages(['summary' => __('department_reports.validation.summary_required')]);
        }
        $payload = $composed['payload'];
        $files = $this->render($payload);
        $workbooks = [];
        try {
            $workbooks = $this->access->asWriter($session, fn (object $writer): array => $this->workbooks->prepare($writer, (int) $draft->id));
            $result = $this->access->asWriter($session, fn (object $writer): array => $this->freeze($writer, (int) $draft->id, $expected, $payload, $files, $workbooks));
        } catch (Throwable $error) {
            $this->discard($files);
            $this->workbooks->discard($workbooks);
            throw $error;
        }
        if ($result['replayed']) {
            $this->discard($files);
            $this->workbooks->discard($workbooks);
        } else {
            $this->deliver($result['id']);
        }

        return $this->outcome($result['id'], $result['replayed']);
    }

    /**
     * A deliberate new attempt for a report of the writer's department whose mail to the Owner or to an additional recipient
     * certainly failed (or never started), with the same stored files; delivered, in-flight and uncertain deliveries are refused, so nothing is sent twice knowingly.
     *
     * @return array{id: int, replayed: bool, state: string, error: ?string}
     */
    public function retry(Session $session, int $id): array
    {
        $this->access->asWriter($session, function (object $writer) use ($id): void {
            $row = $this->rows()->where('id', $id)->where('department_id', $writer->department_id)->where('status', 'submitted')->first();
            if ($row === null) {
                throw new AuthorizationException(__('department_reports.forbidden'));
            }
            if (! in_array($this->state($row), ['failed', 'pending'], true) && ($this->copies->counts(ReportCopies::DEPARTMENT_REPORT, [$id])[$id]['retryable'] ?? 0) === 0) {
                throw $this->refusal('not_retryable');
            }
            $this->copies->auditRetry(ReportCopies::DEPARTMENT_REPORT, $id, $writer->id);
        });
        $this->deliver($id);

        return $this->outcome($id, false);
    }

    /** A sent report of the writer's current department, with its frozen payload and any Finance workbook copies. */
    public function writerReport(Session $session, int $id): object
    {
        return $this->access->asWriter($session, fn (object $writer): object => $this->withWorkbooks($this->sent($id, $writer->department_id)));
    }

    /** @return array{copy: array, snapshot: string} a Finance workbook copy sent with a report of the writer's department */
    public function writerWorkbook(Session $session, int $id, int $copy): array
    {
        return $this->access->asWriter($session, fn (object $writer): array => $this->workbooks->copy((int) $this->sent($id, $writer->department_id)->id, $copy));
    }

    /** @return array{path: string, name: string, mime: string} a stored file of a sent report of the writer's department */
    public function writerFile(Session $session, int $id, string $kind): array
    {
        return $this->file($this->access->asWriter($session, fn (object $writer): object => $this->sent($id, $writer->department_id)), $kind);
    }

    /**
     * The Owner's day: every active department (and any other that sent on that date) with its sent report or none, for
     * one Damascus date (today by default) and optionally one department. Drafts never appear.
     */
    public function ownerDay(Session $session, mixed $date, mixed $department): array
    {
        $date = $date === null || $date === '' ? null : (FinanceReportPeriod::date($date)?->format('Y-m-d') ?? throw ValidationException::withMessages(['date' => __('department_reports.owner.invalid_date')]));
        if ($department !== null && $department !== '' && (! is_string($department) || preg_match(self::DEPARTMENT, $department) !== 1)) {
            throw ValidationException::withMessages(['department' => __('department_reports.owner.invalid_department')]);
        }
        $department = $department === '' ? null : $department;

        return $this->access->asOwner($session, function () use ($date, $department): array {
            $database = $this->database();
            $today = DepartmentReportFacts::reportDate($this->now());
            $date ??= $today;
            $sent = $this->rows()->where('report_date', $date)->where('status', 'submitted')->get()->keyBy('department_id');
            $all = $database->table('departments')->orderBy('display_order')->orderBy('id')->get(['id', 'code', 'name_ar', 'name_en', 'status']);
            $listed = $all->filter(fn (object $row): bool => $row->status === 'active' || $sent->has($row->id))
                ->when($department !== null, fn ($rows) => $rows->where('code', $department));
            $reports = collect($this->summaries($sent->whereIn('department_id', $listed->pluck('id'))->values()->all()))->keyBy('department_id');
            $rows = $listed->map(fn (object $row): array => ['department' => $row, 'report' => $reports->get($row->id)])->values()->all();

            return ['date' => $date, 'today' => $today, 'department' => $department, 'departments' => $all->all(), 'rows' => $rows,
                'sent' => count(array_filter($rows, fn (array $row): bool => $row['report'] !== null)),
                'missing' => count(array_filter($rows, fn (array $row): bool => $row['report'] === null))];
        });
    }

    public function ownerReport(Session $session, int $id): object
    {
        return $this->access->asOwner($session, fn (): object => $this->withWorkbooks($this->sent($id, null)));
    }

    /** @return array{copy: array, snapshot: string} a Finance workbook copy sent with any report, for the Owner */
    public function ownerWorkbook(Session $session, int $id, int $copy): array
    {
        return $this->access->asOwner($session, fn (): array => $this->workbooks->copy((int) $this->sent($id, null)->id, $copy));
    }

    /** @return array{path: string, name: string, mime: string} */
    public function ownerFile(Session $session, int $id, string $kind): array
    {
        return $this->file($this->access->asOwner($session, fn (): object => $this->sent($id, null)), $kind);
    }

    /**
     * The writer's draft and the payload sending would freeze now. The visa and reservations facts are read in the same
     * authorized transaction as the draft; HR's come from AttendanceToday's own capture right after, as HR's home does.
     */
    private function compose(Session $session): array
    {
        $context = $this->access->asWriter($session, function (object $writer): array {
            $now = $this->now();
            $date = DepartmentReportFacts::reportDate($now);
            $provider = DepartmentReportFacts::provider($writer->department_code);
            $facts = match ($provider) {
                'visa', 'reservations' => $this->read($provider, fn (): array => $this->facts->operations($provider, $writer->department_id, $date)),
                'hr' => null,
                default => DepartmentReportFacts::none(),
            };

            $draft = $this->day($writer->department_id, $date);

            return ['writer' => $writer, 'now' => $now, 'date' => $date, 'draft' => $draft, 'facts' => $facts,
                'workbooks' => $draft === null ? null : $this->workbooks->picked($writer, (int) $draft->id)];
        });
        $context['facts'] ??= $this->read('hr', fn (): array => DepartmentReportFacts::attendance($this->today->forHr($session)));
        $writer = $context['writer'];
        $draft = $context['draft'];
        $context['payload'] = $draft === null ? null : [
            'version' => DepartmentReportPayload::VERSION, 'report_date' => $context['date'], 'submitted_at' => $context['now'],
            'title' => $draft->title, 'summary' => (string) $draft->summary_text, 'obstacles' => $draft->obstacles_text,
            'department' => ['code' => $writer->department_code, 'name_ar' => $writer->department_ar, 'name_en' => $writer->department_en],
            'submitter' => ['account_code' => $writer->account_code, 'name_ar' => $writer->name_ar, 'name_en' => $writer->name_en, 'role' => $writer->role],
            'facts' => $context['facts'],
        ];

        return $context;
    }

    /** A provider's facts, or unavailable when its source cannot be read; a session or permission failure is not hidden. */
    private function read(string $provider, callable $read): array
    {
        try {
            return $read();
        } catch (ValidationException|AuthorizationException $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('department_report_facts_unavailable', ['provider' => $provider, 'exception' => $error::class]);

            return DepartmentReportFacts::unavailable($provider);
        }
    }

    /** Inside the writer transaction: the same draft of the same day becomes the sent report, or the sent one is returned. */
    private function freeze(object $writer, int $id, int $expected, array $payload, array $files, array $workbooks = []): array
    {
        $database = $this->database();
        $row = $database->table('department_daily_reports')->where('id', $id)->lockForUpdate()->first();
        if ($row === null || (int) $row->department_id !== $writer->department_id) {
            throw new AuthorizationException(__('department_reports.forbidden'));
        }
        if ($row->status === 'submitted') {
            return ['id' => $id, 'replayed' => true];
        }
        if ((int) $row->lock_version !== $expected) {
            throw $this->refusal('stale');
        }
        $now = $this->now();
        if (DepartmentReportFacts::reportDate($now) !== $payload['report_date'] || $row->report_date !== $payload['report_date']) {
            throw $this->refusal('day_changed');
        }
        $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $updated = $database->table('department_daily_reports')->where('id', $id)->where('status', 'draft')->where('lock_version', $expected)->update([
            'status' => 'submitted', 'lock_version' => $expected + 1, 'submitted_by_user_id' => $writer->id, 'submitted_at' => $payload['submitted_at'],
            'payload_json' => $json, 'payload_sha256' => hash('sha256', $json),
            'docx_key' => $files['docx']['key'], 'docx_sha256' => $files['docx']['sha256'], 'docx_size' => $files['docx']['size'],
            'xlsx_key' => $files['xlsx']['key'] ?? null, 'xlsx_sha256' => $files['xlsx']['sha256'] ?? null, 'xlsx_size' => $files['xlsx']['size'] ?? null,
            'delivery_state' => 'pending', 'updated_by_user_id' => $writer->id, 'updated_at' => $now,
        ]);
        if ($updated !== 1) {
            throw new RuntimeException('A locked department report draft did not change.');
        }
        $this->workbooks->freeze($id, $workbooks, $now);
        $this->copies->freeze(ReportCopies::DEPARTMENT_REPORT, $id);

        return ['id' => $id, 'replayed' => false];
    }

    /**
     * The Word document always and the spreadsheet only with detail rows, both in Arabic (the official language of the
     * company's reports), each a new private file; a failure leaves none behind.
     *
     * @return array{docx: array{key: string, path: string, sha256: string, size: int}, xlsx: ?array{key: string, path: string, sha256: string, size: int}}
     */
    private function render(array $payload): array
    {
        $made = ['docx' => null, 'xlsx' => null];
        try {
            $docx = $this->files->reserve('docx');
            $made['docx'] = $docx;
            $this->document->render($payload, 'ar', $docx['path']);
            $made['docx'] += $this->files->fingerprint($docx['path']);
            if (DepartmentReportFacts::hasRows($payload['facts'])) {
                $xlsx = $this->files->reserve('xlsx');
                $made['xlsx'] = $xlsx;
                $this->workbook->render($payload, 'ar', $xlsx['path'], $this->files->scratch());
                $made['xlsx'] += $this->files->fingerprint($xlsx['path']);
            }

            return $made;
        } catch (Throwable $error) {
            $this->discard($made);
            throw $error;
        }
    }

    private function discard(array $files): void
    {
        foreach ($files as $file) {
            if ($file !== null) {
                try {
                    $this->files->discard($file['path']);
                } catch (Throwable $cleanup) {
                    report($cleanup);
                }
            }
        }
    }

    /** The Owner's mail, then the additional recipients' copies; without a verified Owner address nobody receives the report. */
    private function deliver(int $id): void
    {
        $this->deliverToOwner($id);
        if ($this->database()->table('department_daily_reports')->where('id', $id)->value('delivery_error') === 'recipient_unavailable') {
            return;
        }
        $ready = null;
        $this->copies->deliver(ReportCopies::DEPARTMENT_REPORT, $id, function (string $address, callable $claimed) use ($id, &$ready): array {
            $ready ??= $this->ready($this->database()->table('department_daily_reports')->where('id', $id)->first());

            return $ready === [] ? ['failed', 'message_unavailable', null] : $this->mail->send($id, $ready[0], $ready[1], $claimed, $address);
        });
    }

    /** One mail attempt under the claim from failed or pending to sending; only this request can finish it. */
    private function deliverToOwner(int $id): void
    {
        $database = $this->database();
        if ($database->table('department_daily_reports')->where('id', $id)->where('status', 'submitted')->whereIn('delivery_state', ['pending', 'failed'])
            ->update(['delivery_state' => 'sending', 'attempted_at' => DB::raw('UTC_TIMESTAMP(6)'), 'completed_at' => null, 'delivery_error' => null,
                'delivery_attempts' => DB::raw('delivery_attempts + 1')]) !== 1) {
            return;
        }
        $row = $database->table('department_daily_reports')->where('id', $id)->first();
        $claimed = fn (): bool => $database->table('department_daily_reports')->where('id', $id)->where('delivery_state', 'sending')
            ->where('attempted_at', $row->attempted_at)->exists();
        $ready = $this->ready($row);
        if ($ready === []) {
            [$state, $error, $recipient] = ['failed', 'message_unavailable', null];
        } else {
            try {
                [$state, $error, $recipient] = $this->mail->send($id, $ready[0], $ready[1], $claimed);
            } catch (Throwable) {
                [$state, $error, $recipient] = ['unknown', 'delivery_interrupted', null];
            }
        }
        $database->table('department_daily_reports')->where('id', $id)->where('delivery_state', 'sending')->where('attempted_at', $row->attempted_at)
            ->update(['delivery_state' => $state, 'delivery_error' => $error, 'recipient_user_id' => $recipient ?? $row->recipient_user_id,
                'completed_at' => DB::raw('UTC_TIMESTAMP(6)')]);
    }

    /** @return array{}|array{0: array, 1: list<array{0: string, 1: string, 2: string}>} the frozen payload and its verified files, or nothing usable */
    private function ready(object $row): array
    {
        try {
            $payload = $this->decode($row);
            $attachments = [[$this->files->verified($row->docx_key, 'docx', $row->docx_sha256, (int) $row->docx_size),
                DepartmentReportPayload::filename($payload, 'docx'), DepartmentReportDocument::MIME]];
            if ($row->xlsx_key !== null) {
                $attachments[] = [$this->files->verified($row->xlsx_key, 'xlsx', $row->xlsx_sha256, (int) $row->xlsx_size),
                    DepartmentReportPayload::filename($payload, 'xlsx'), DepartmentReportWorkbook::MIME];
            }

            return [$payload, $attachments];
        } catch (Throwable $error) {
            Log::warning('department_report_files_unavailable', ['exception' => $error::class]);

            return [];
        }
    }

    /** @return array{id: int, replayed: bool, state: string, error: ?string, copies: ?array} */
    private function outcome(int $id, bool $replayed): array
    {
        $row = $this->rows()->where('id', $id)->first();

        return ['id' => $id, 'replayed' => $replayed, 'state' => $this->state($row), 'error' => $row->delivery_error,
            'copies' => $this->copies->counts(ReportCopies::DEPARTMENT_REPORT, [$id])[$id] ?? null];
    }

    /** A sent report with its verified payload; a draft, another department's report or an unknown one is refused alike. */
    private function sent(int $id, ?int $departmentId): object
    {
        $row = $this->rows()->where('id', $id)->where('status', 'submitted')->when($departmentId !== null, fn ($query) => $query->where('department_id', $departmentId))->first();
        if ($row === null) {
            throw new AuthorizationException(__('department_reports.forbidden'));
        }

        return $this->summary($row);
    }

    /** @return array{path: string, name: string, mime: string} a verified stored file, served as it was sent */
    private function file(object $report, string $kind): array
    {
        if (! in_array($kind, DepartmentReportFiles::EXTENSIONS, true) || $report->{$kind.'_key'} === null) {
            throw new AuthorizationException(__('department_reports.forbidden'));
        }

        return ['path' => $this->files->verified($report->{$kind.'_key'}, $kind, $report->{$kind.'_sha256'}, (int) $report->{$kind.'_size'}),
            'name' => DepartmentReportPayload::filename($report->payload, $kind), 'mime' => $kind === 'docx' ? DepartmentReportDocument::MIME : DepartmentReportWorkbook::MIME];
    }

    private function withWorkbooks(object $report): object
    {
        $report->workbooks = $this->workbooks->copies((int) $report->id);

        return $report;
    }

    /** A row with its read delivery state and, once sent, its verified payload; a draft has neither. */
    private function summary(object $row): object
    {
        return $this->summaries([$row])[0];
    }

    /** The same for a page of rows, with their additional copies' counts read once. */
    private function summaries(array $rows): array
    {
        $copies = $this->copies->counts(ReportCopies::DEPARTMENT_REPORT, array_map(fn (object $row): int => (int) $row->id, $rows));
        foreach ($rows as $row) {
            $row->state = $row->status === 'submitted' ? $this->state($row) : null;
            $row->payload = $row->status === 'submitted' ? $this->decode($row) : null;
            $row->copies = $copies[(int) $row->id] ?? null;
        }

        return $rows;
    }

    private function day(int $departmentId, string $date): ?object
    {
        return $this->rows()->where('department_id', $departmentId)->where('report_date', $date)->first();
    }

    private function rows(): Builder
    {
        return $this->database()->table('department_daily_reports')->select('department_daily_reports.*')
            ->selectRaw('(attempted_at IS NOT NULL AND attempted_at <= UTC_TIMESTAMP(6) - INTERVAL '.IdentityEmailTransport::LEASE_SECONDS.' SECOND) AS lease_expired');
    }

    /** A claim left in flight past the identity lease may or may not have been accepted: it reads as unknown, never as sent. */
    private function state(object $row): string
    {
        return $row->delivery_state === 'sending' && (int) $row->lease_expired === 1 ? 'unknown' : (string) $row->delivery_state;
    }

    private function decode(object $row): array
    {
        if ($row->payload_json === null || ! hash_equals((string) $row->payload_sha256, hash('sha256', $row->payload_json))) {
            throw new RuntimeException('A stored department report does not match its fingerprint.');
        }

        return json_decode($row->payload_json, true, 512, JSON_THROW_ON_ERROR);
    }

    private function sendable(object $draft): bool
    {
        return trim((string) $draft->summary_text) !== '';
    }

    /** @return array{title: string, summary_text: ?string, obstacles_text: ?string} */
    private function fields(array $input): array
    {
        $labels = ['title' => __('department_reports.fields.title'), 'summary' => __('department_reports.fields.summary'), 'obstacles' => __('department_reports.fields.obstacles')];
        $valid = Validator::make($input, [
            'title' => ['required', 'string', 'max:'.self::TITLE_MAX],
            'summary' => ['nullable', 'string', 'max:'.self::SUMMARY_MAX],
            'obstacles' => ['nullable', 'string', 'max:'.self::OBSTACLES_MAX],
        ], [], $labels)->validate();
        $text = fn (?string $value): ?string => ($value = trim(str_replace(["\r\n", "\r"], "\n", (string) $value))) === '' ? null : $value;
        $title = $text($valid['title']);
        if ($title === null) {
            throw ValidationException::withMessages(['title' => __('validation.required', ['attribute' => $labels['title']])]);
        }

        return ['title' => $title, 'summary_text' => $text($valid['summary'] ?? null), 'obstacles_text' => $text($valid['obstacles'] ?? null)];
    }

    private function version(mixed $value): int
    {
        if (! is_string($value) || preg_match('/\A(0|[1-9][0-9]{0,8})\z/', $value) !== 1) {
            throw $this->refusal('stale');
        }

        return (int) $value;
    }

    private function refusal(string $reason): ValidationException
    {
        return ValidationException::withMessages(['report' => __('department_reports.refused.'.$reason)]);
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
