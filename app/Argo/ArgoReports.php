<?php

namespace App\Argo;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * CRM-V5-22: internal Argo reports of the RESERVATIONS employees, handled by the department's heads. Every read, command and
 * download is authorized by ArgoAccess on its request.
 *
 * - An employee submits and follows their own reports only; they see replies and the solution, never a head's private note.
 * - A head replies, notes or resolves. Submitting, reading, answering and resolving send no email: the other side learns of
 *   them through the CRM's own notifications.
 * - Escalating is the one way out: after a head reviewed an English title, description and the chosen files, one ordinary
 *   Argo ticket is opened for the report and sent by the existing flow. The original text, the replies and the notes never
 *   leave the CRM. A report has at most one ticket, so a repeated or concurrent escalation sends nothing.
 */
final class ArgoReports
{
    public const PER_PAGE = 25;

    public const REFERENCE = 'ARI-[A-HJ-NP-Z2-9]{8}';

    public const KINDS = ['argo_report_submitted', 'argo_report_updated'];

    public const RESPONSES = ['reply', 'note', 'solution'];

    public const BODY_MAX = 5000;

    public function __construct(
        private readonly ArgoAccess $access,
        private readonly ArgoTickets $tickets,
        private readonly ArgoDelivery $delivery,
        private readonly ArgoFiles $files,
    ) {}

    /**
     * Submits one internal report; the same form key returns the first one.
     *
     * @return array{reference: string, replayed: bool}
     */
    public function submit(Session $session, mixed $key, array $input, mixed $files): array
    {
        $key = $this->key($key);
        $fields = $this->tickets->fields($input);
        // Authorized, and a replay answered, before a byte of any file is read.
        $prior = $this->access->asEmployee($session, fn (object $employee): ?string => $this->prior($employee, $key));
        if ($prior !== null) {
            return ['reference' => $prior, 'replayed' => true];
        }
        $staged = $this->tickets->stage($files);
        try {
            $result = $this->access->asEmployee($session, function (object $employee) use ($key, $fields, $staged): array {
                $prior = $this->prior($employee, $key);
                if ($prior !== null) {
                    return ['reference' => $prior, 'replayed' => true];
                }
                $database = $this->database();
                $now = $this->now();
                $reference = 'ARI-'.ArgoTickets::code();
                $id = (int) $database->table('argo_reports')->insertGetId($fields + [
                    'reference' => $reference, 'department_id' => $employee->department_id, 'submitted_by_user_id' => $employee->id, 'idempotency_key' => $key,
                    'status' => 'submitted', 'submitted_at' => $now, 'updated_at' => $now,
                ]);
                foreach ($staged as $position => $file) {
                    $database->table('argo_report_attachments')->insert(['report_id' => $id, 'position' => $position + 1, 'original_name' => $file['original_name'],
                        'storage_key' => $file['key'], 'mime_type' => $file['mime_type'], 'size_bytes' => $file['size_bytes'], 'sha256' => $file['sha256']]);
                }
                $this->notify((object) ['id' => $id, 'reference' => $reference, 'department_id' => $employee->department_id], 'submitted', 'submitted',
                    $this->members($employee->department_id, 'department_head'), $now);
                $this->audit($employee, 'argo_report.submitted', $id, null, ['reference' => $reference, 'status' => 'submitted', 'attachments' => count($staged)], $now);

                return ['reference' => $reference, 'replayed' => false];
            });
        } catch (Throwable $error) {
            $this->tickets->discard($staged);

            throw $error;
        }
        if ($result['replayed']) {
            $this->tickets->discard($staged);
        }

        return $result;
    }

    /** The employee's own reports, newest first. */
    public function mine(Session $session, int $page): LengthAwarePaginator
    {
        return $this->access->asEmployee($session, fn (object $employee): LengthAwarePaginator => $this->own($employee)->orderByDesc('r.id')
            ->select(['r.reference', 'r.title', 'r.status', 'r.submitted_at', 'r.updated_at'])->paginate(self::PER_PAGE, ['*'], 'page', $page));
    }

    /** One own report with its files, replies and solution; opening it marks its own notices read. Null when not theirs. */
    public function mineOne(Session $session, string $reference): ?object
    {
        return $this->access->asEmployee($session, function (object $employee) use ($reference): ?object {
            $report = $this->own($employee)->where('r.reference', $reference)
                ->first(['r.id', 'r.reference', 'r.title', 'r.description', 'r.status', 'r.submitted_at', 'r.updated_at', 'r.escalated_at', 'r.resolved_at']);

            return $report === null ? null : $this->detail($report, $employee->id, ['reply', 'solution']);
        });
    }

    /** @return array{path: string, name: string, mime: string}|null an intact file of an own report */
    public function mineFile(Session $session, string $reference, int $id): ?array
    {
        return $this->access->asEmployee($session, fn (object $employee): ?array => $this->file($this->own($employee), $reference, $id));
    }

    /** The department's reports for its heads: those not resolved first, newest first within each. */
    public function inbox(Session $session, int $page): LengthAwarePaginator
    {
        return $this->access->asHead($session, fn (object $head): LengthAwarePaginator => $this->ofDepartment($head)
            ->join('users as s', 's.id', '=', 'r.submitted_by_user_id')->orderByRaw("r.status = 'resolved'")->orderByDesc('r.id')
            ->select(['r.reference', 'r.title', 'r.status', 'r.submitted_at', 's.display_name_ar as submitter_ar', 's.display_name_en as submitter_en'])
            ->paginate(self::PER_PAGE, ['*'], 'page', $page));
    }

    /** One report of the department with its files, every response and its ticket; opening it marks the head's own notice read. */
    public function handle(Session $session, string $reference): ?object
    {
        return $this->access->asHead($session, function (object $head) use ($reference): ?object {
            $report = $this->ofDepartment($head)->join('users as s', 's.id', '=', 'r.submitted_by_user_id')->leftJoin('argo_tickets as t', 't.id', '=', 'r.ticket_id')
                ->where('r.reference', $reference)->first(['r.id', 'r.reference', 'r.title', 'r.description', 'r.status', 'r.submitted_at', 'r.updated_at',
                    'r.escalated_at', 'r.resolved_at', 's.display_name_ar as submitter_ar', 's.display_name_en as submitter_en', 't.reference as ticket_reference']);

            return $report === null ? null : $this->detail($report, $head->id, self::RESPONSES);
        });
    }

    /** @return array{path: string, name: string, mime: string}|null an intact file of a report of the department */
    public function handlerFile(Session $session, string $reference, int $id): ?array
    {
        return $this->access->asHead($session, fn (object $head): ?array => $this->file($this->ofDepartment($head), $reference, $id));
    }

    /**
     * A head's reply, private note or solution. A reply or note takes a new report under review; the solution resolves it and
     * ends the conversation. The same form key answers once.
     *
     * @return string done or already
     */
    public function respond(Session $session, string $reference, mixed $kind, mixed $key, mixed $body): string
    {
        if (! is_string($kind) || ! in_array($kind, self::RESPONSES, true)) {
            throw ValidationException::withMessages(['kind' => __('argo_reports.kind_invalid')]);
        }
        $key = $this->key($key);
        $body = $this->body($body);

        return $this->access->asHead($session, function (object $head) use ($reference, $kind, $key, $body): string {
            $database = $this->database();
            $report = $this->locked($head, $reference);
            if ($database->table('argo_report_messages')->where('author_user_id', $head->id)->where('idempotency_key', $key)->lockForUpdate()->exists()) {
                return 'already';
            }
            if ($report->status === 'resolved') {
                throw ValidationException::withMessages(['body' => __('argo_reports.already_resolved')]);
            }
            $now = $this->now();
            $id = (int) $database->table('argo_report_messages')->insertGetId(['report_id' => $report->id, 'author_user_id' => $head->id, 'idempotency_key' => $key,
                'kind' => $kind, 'body' => $body, 'created_at' => $now]);
            $status = match (true) {
                $kind === 'solution' => 'resolved',
                $report->status === 'submitted' => 'under_review',
                default => $report->status,
            };
            $database->table('argo_reports')->where('id', $report->id)->update(['status' => $status, 'resolved_at' => $status === 'resolved' ? $now : null, 'updated_at' => $now]);
            if ($kind !== 'note') {
                $this->notify($report, 'message:'.$id, $kind, $this->members($report->department_id, 'employee', (int) $report->submitted_by_user_id), $now);
            }
            $this->audit($head, 'argo_report.'.$kind, (int) $report->id, ['status' => $report->status], ['status' => $status, 'message_id' => $id], $now);

            return 'done';
        });
    }

    /**
     * Opens and sends the report's one Argo ticket from the head's reviewed English copy and chosen files. A report that
     * already has its ticket returns it and sends nothing.
     *
     * @param  array{title?: mixed, description?: mixed}  $input
     * @return array{reference: string, replayed: bool} the ticket's reference
     */
    public function escalate(Session $session, string $reference, array $input, mixed $attachments, mixed $reviewed): array
    {
        $prior = $this->access->asHead($session, function (object $head) use ($reference): ?string {
            $ticket = $this->escalatable($this->locked($head, $reference));
            if ($ticket === null) {
                $this->tickets->requireReady($head);
            }

            return $ticket;
        });
        if ($prior !== null) {
            return ['reference' => $prior, 'replayed' => true];
        }
        $fields = $this->tickets->fields($input);
        $refused = [];
        foreach ($fields as $field => $text) {
            if (! ArgoEnglish::is($text)) {
                $refused[$field] = __('argo_reports.english_required');
            }
        }
        if ($reviewed !== '1') {
            $refused['reviewed'] = __('argo_reports.review_required');
        }
        if ($refused !== []) {
            throw ValidationException::withMessages($refused);
        }
        // The ticket gets its own copies, so its files and the report's stay independent.
        $staged = $this->copies($this->chosen($session, $reference, $attachments));
        try {
            [$id, $ticket, $sender] = $this->access->asHead($session, function (object $head) use ($reference, $fields, $staged): array {
                $report = $this->locked($head, $reference);
                $prior = $this->escalatable($report);
                if ($prior !== null) {
                    return [null, $prior, $head->id];
                }
                [$id, $ticket] = $this->tickets->open($head, sprintf('argo-report-%010d', $report->id), $fields, $staged);
                $now = $this->now();
                $this->database()->table('argo_reports')->where('id', $report->id)->update(['status' => 'escalated', 'ticket_id' => $id, 'escalated_at' => $now, 'updated_at' => $now]);
                $this->notify($report, 'escalated', 'escalated', $this->members($report->department_id, 'employee', (int) $report->submitted_by_user_id), $now);
                $this->audit($head, 'argo_report.escalated', (int) $report->id, ['status' => $report->status], ['status' => 'escalated', 'ticket' => $ticket, 'attachments' => count($staged)], $now);

                return [$id, $ticket, $head->id];
            });
        } catch (Throwable $error) {
            $this->tickets->discard($staged);

            throw $error;
        }
        if ($id === null) {
            $this->tickets->discard($staged);
        } else {
            $this->delivery->send($id, $sender);
        }

        return ['reference' => $ticket, 'replayed' => $id === null];
    }

    /** The heads' menu count: reports of the department nobody has taken yet; null for everyone else. */
    public function waiting(Session $session): ?int
    {
        try {
            return $this->access->asHead($session, fn (object $head): int => $this->ofDepartment($head)->where('r.status', 'submitted')->count());
        } catch (AuthorizationException) {
            return null;
        }
    }

    /** The employee's menu count: own reports with an unread reply, solution or escalation; null for everyone else. */
    public function updated(Session $session): ?int
    {
        try {
            return $this->access->asEmployee($session, fn (object $employee): int => $this->own($employee)->join('notification_events as e', 'e.argo_report_id', '=', 'r.id')
                ->join('user_notifications as n', 'n.notification_event_id', '=', 'e.id')->where('e.kind', 'argo_report_updated')
                ->where('n.recipient_user_id', $employee->id)->whereNull('n.read_at')->distinct()->count('r.id'));
        } catch (AuthorizationException) {
            return null;
        }
    }

    /** @param  list<string>  $kinds */
    private function detail(object $report, int $viewerId, array $kinds): object
    {
        $database = $this->database();
        $report->attachments = $database->table('argo_report_attachments')->where('report_id', $report->id)->orderBy('position')
            ->get(['id', 'original_name', 'size_bytes'])->all();
        $report->messages = $database->table('argo_report_messages as m')->join('users as a', 'a.id', '=', 'm.author_user_id')->where('m.report_id', $report->id)
            ->whereIn('m.kind', $kinds)->orderBy('m.id')->get(['m.kind', 'm.body', 'm.created_at', 'a.display_name_ar as author_ar', 'a.display_name_en as author_en'])->all();
        $database->table('user_notifications')->where('recipient_user_id', $viewerId)->whereNull('read_at')
            ->whereIn('notification_event_id', $database->table('notification_events')->where('argo_report_id', $report->id)->pluck('id')->all())
            ->update(['read_at' => DB::raw('GREATEST(created_at, UTC_TIMESTAMP(6))')]);

        return $report;
    }

    private function file(Builder $reports, string $reference, int $id): ?array
    {
        $file = $reports->join('argo_report_attachments as a', 'a.report_id', '=', 'r.id')->where('r.reference', $reference)->where('a.id', $id)
            ->first(['a.original_name', 'a.storage_key', 'a.mime_type', 'a.size_bytes', 'a.sha256']);
        if ($file === null) {
            return null;
        }
        try {
            return ['path' => $this->files->verified($file->storage_key, $file->sha256, (int) $file->size_bytes), 'name' => $file->original_name, 'mime' => $file->mime_type];
        } catch (Throwable) {
            return null;
        }
    }

    /** The existing ticket's reference, or null when the report may be escalated now. */
    private function escalatable(object $report): ?string
    {
        if ($report->ticket_id !== null) {
            return $this->database()->table('argo_tickets')->where('id', $report->ticket_id)->value('reference');
        }
        if ($report->status === 'resolved') {
            throw ValidationException::withMessages(['form' => __('argo_reports.already_resolved')]);
        }

        return null;
    }

    /** @return list<object> the chosen files of this report, in its order */
    private function chosen(Session $session, string $reference, mixed $attachments): array
    {
        $ids = $attachments ?? [];
        if (! is_array($ids) || count($ids) > ArgoTickets::MAX_FILES
            || array_filter($ids, fn (mixed $id): bool => ! is_string($id) || preg_match('/\A[1-9][0-9]{0,17}\z/', $id) !== 1) !== []) {
            throw ValidationException::withMessages(['attachments' => __('argo_reports.attachments_invalid')]);
        }
        $ids = array_values(array_unique(array_map(intval(...), $ids)));
        $files = $ids === [] ? [] : $this->access->asHead($session, fn (object $head): array => $this->ofDepartment($head)
            ->join('argo_report_attachments as a', 'a.report_id', '=', 'r.id')->where('r.reference', $reference)->whereIn('a.id', $ids)->orderBy('a.position')
            ->get(['a.original_name', 'a.storage_key', 'a.mime_type', 'a.size_bytes', 'a.sha256'])->all());
        if (count($files) !== count($ids)) {
            throw ValidationException::withMessages(['attachments' => __('argo_reports.attachments_invalid')]);
        }

        return $files;
    }

    /** @return list<array{key: string, original_name: string, mime_type: string, size_bytes: int, sha256: string}> */
    private function copies(array $files): array
    {
        $staged = [];
        try {
            foreach ($files as $index => $file) {
                $staged[] = ['key' => $this->files->stage($this->files->verified($file->storage_key, $file->sha256, (int) $file->size_bytes), $file->sha256),
                    'original_name' => ArgoEnglish::fileName($file->original_name, $index + 1), 'mime_type' => $file->mime_type,
                    'size_bytes' => (int) $file->size_bytes, 'sha256' => $file->sha256];
            }
        } catch (Throwable $error) {
            $this->tickets->discard($staged);

            throw $error;
        }

        return $staged;
    }

    private function own(object $employee): Builder
    {
        return $this->database()->table('argo_reports as r')->where('r.submitted_by_user_id', $employee->id)->where('r.department_id', $employee->department_id);
    }

    private function ofDepartment(object $head): Builder
    {
        return $this->database()->table('argo_reports as r')->where('r.department_id', $head->department_id);
    }

    private function locked(object $head, string $reference): object
    {
        return $this->ofDepartment($head)->where('r.reference', $reference)->lockForUpdate()
            ->first(['r.id', 'r.reference', 'r.department_id', 'r.submitted_by_user_id', 'r.status', 'r.ticket_id'])
            ?? throw new AuthorizationException(__('argo_reports.not_found'), 404);
    }

    private function prior(object $employee, string $key): ?string
    {
        return $this->database()->table('argo_reports')->where('submitted_by_user_id', $employee->id)->where('idempotency_key', $key)->lockForUpdate()->value('reference');
    }

    /** @return array<int, string> id => preferred locale of the department's active holders of a system role */
    private function members(int $departmentId, string $role, ?int $userId = null): array
    {
        return $this->database()->table('users as u')->join('roles as ro', 'ro.id', '=', 'u.current_role_id')->where('u.current_department_id', $departmentId)
            ->where('u.status', 'active')->where('ro.key', $role)->where('ro.is_system', 1)->when($userId !== null, fn (Builder $one) => $one->where('u.id', $userId))
            ->orderBy('u.id')->pluck('u.preferred_locale', 'u.id')->all();
    }

    /** One CRM notice per event; the stored text names the reference only, never the title or an answer. */
    private function notify(object $report, string $event, string $notice, array $recipients, string $now): void
    {
        if ($recipients === []) {
            return;
        }
        $submitted = $notice === 'submitted';
        $eventId = (int) $this->database()->table('notification_events')->insertGetId([
            'event_key' => 'argo_report:'.$report->id.':'.$event, 'kind' => $submitted ? 'argo_report_submitted' : 'argo_report_updated', 'source_module' => 'argo',
            'department_id' => $report->department_id, 'argo_report_id' => $report->id, 'state' => 'open', 'occurred_at' => $now,
        ]);
        $rows = [];
        foreach ($recipients as $userId => $locale) {
            $rows[] = ['notification_event_id' => $eventId, 'recipient_user_id' => (int) $userId, 'title_key' => 'argo_reports.notice_'.$notice,
                'safe_summary' => __('argo_reports.notice_summary', ['reference' => $report->reference], $locale === 'en' ? 'en' : 'ar'),
                'target_path' => '/staff/'.($submitted ? 'argo/reports' : 'argo-reports').'/'.$report->reference, 'priority' => 'normal', 'read_at' => null, 'created_at' => $now];
        }
        $this->database()->table('user_notifications')->insert($rows);
    }

    private function key(mixed $key): string
    {
        if (! is_string($key) || preg_match('/\A[A-Za-z0-9-]{16,64}\z/', $key) !== 1) {
            throw ValidationException::withMessages(['form' => __('argo.resubmit')]);
        }

        return $key;
    }

    private function body(mixed $body): string
    {
        $text = is_string($body) ? preg_replace(['/\r\n?/u', '/[^\P{C}\n]+/u'], ["\n", ' '], $body) : null;
        $text = is_string($text) ? trim($text) : '';
        if ($text === '' || mb_strlen($text) > self::BODY_MAX) {
            throw ValidationException::withMessages(['body' => __('argo_reports.body_invalid', ['max' => self::BODY_MAX])]);
        }

        return $text;
    }

    /** Transitions and counts only; the audit trail never repeats a title, a description or an answer. */
    private function audit(object $actor, string $event, int $id, ?array $before, array $after, string $now): void
    {
        $this->database()->table('audit_events')->insert([
            'event_type' => $event, 'actor_user_id' => $actor->id, 'actor_role_id' => $actor->role_id, 'actor_department_id' => $actor->department_id,
            'subject_type' => 'argo_report', 'subject_id' => $id, 'department_id' => $actor->department_id,
            'before_json' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR), 'after_json' => json_encode($after, JSON_THROW_ON_ERROR),
            'result' => 'success', 'occurred_at' => $now,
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
