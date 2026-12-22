<?php

namespace App\Argo;

use App\DepartmentFiles\DepartmentFileIntake;
use App\Reservations\TicketPendingUploads;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Argo incident tickets of the RESERVATIONS heads (D-288). Every read and command runs through ArgoAccess in the locked
 * current session, scoped to the head's own department; a ticket of another department reads exactly like an unknown one.
 *
 * - The list and detail are shared by the department's heads: reference, title, submitter, time and status, with the
 *   SMTP and Sent-copy outcomes of the ticket's email kept apart from the ticket itself.
 * - Reporting is explicit and sends at once: it is refused before any file is stored unless mail is enabled, the head's
 *   verified corporate email is linked to their mailbox and the department has an Argo recipient. Files follow the
 *   administrative-file intake (D-210 types by content, 10MB each) up to the ticket-attachment count; they are stored
 *   privately before the transaction and removed again when no new ticket takes them. The same form key never creates a
 *   second ticket or a second email. The email itself is ArgoDelivery's, after the commit.
 * - Status (open, under review, closed) is set by hand by any head of the department and audited. Argo's answers arrive by
 *   email outside the CRM.
 */
final class ArgoTickets
{
    public const PER_PAGE = 25;

    public const STATUSES = ['open', 'under_review', 'closed'];

    public const FOLLOW_UP = ['open', 'under_review'];

    public const FOLLOW_UP_HOURS = 24;

    public const REFERENCE = 'ARG-[A-HJ-NP-Z2-9]{8}';

    public const TITLE_MAX = 200;

    public const DESCRIPTION_MAX = 10000;

    public const MAX_FILES = TicketPendingUploads::MAX_FILES;

    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    private const TIMEZONE = 'Asia/Damascus';

    public function __construct(
        private readonly ArgoAccess $access,
        private readonly ArgoMailboxes $mailboxes,
        private readonly ArgoRecipients $recipients,
        private readonly ArgoDelivery $delivery,
        private readonly ArgoFiles $files,
        private readonly DepartmentFileIntake $intake,
    ) {}

    public static function local(string $utc): string
    {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(self::TIMEZONE))->format('Y-m-d H:i');
    }

    /** The department's tickets, newest first, each with its follow-up flag and mail outcomes. */
    public function list(Session $session, int $page): LengthAwarePaginator
    {
        return $this->access->asHead($session, function (object $head) use ($page): LengthAwarePaginator {
            $items = $this->rows($head->department_id)->orderByDesc('t.id')->paginate(self::PER_PAGE, ['*'], 'page', $page);
            $items->setCollection($items->getCollection()->map(fn (object $row): object => $this->present($row)));

            return $items;
        });
    }

    /**
     * What the compose form needs: whether a ticket can be sent now, and why not.
     *
     * @return array{ready: bool, reasons: list<string>, recipients: list<string>, mailbox: array}
     */
    public function readiness(Session $session): array
    {
        return $this->access->asHead($session, fn (object $head): array => $this->ready($head));
    }

    /**
     * Reports one ticket and sends its email; a repeated submission of the same form returns the first ticket and sends
     * nothing.
     *
     * @return array{reference: string, replayed: bool}
     */
    public function create(Session $session, mixed $key, array $input, mixed $files): array
    {
        if (! is_string($key) || preg_match('/\A[A-Za-z0-9-]{16,64}\z/', $key) !== 1) {
            throw ValidationException::withMessages(['form' => __('argo.resubmit')]);
        }
        $fields = $this->fields($input);
        // A replay needs nothing else; a new ticket is refused before a byte is read when it could not be sent.
        $prior = $this->access->asHead($session, function (object $head) use ($key): ?string {
            $reference = $this->prior($head, $key);
            if ($reference === null) {
                $this->requireReady($head);
            }

            return $reference;
        });
        if ($prior !== null) {
            return ['reference' => $prior, 'replayed' => true];
        }
        $staged = $this->stage($files);
        try {
            [$id, $reference, $sender, $replayed] = $this->access->asHead($session, function (object $head) use ($key, $fields, $staged): array {
                $prior = $this->prior($head, $key);
                if ($prior !== null) {
                    return [null, $prior, $head->id, true];
                }
                [$id, $reference] = $this->open($head, $key, $fields, $staged);

                return [$id, $reference, $head->id, false];
            });
        } catch (Throwable $error) {
            $this->discard($staged);

            throw $error;
        }
        if ($replayed) {
            $this->discard($staged);
        } else {
            $this->delivery->send($id, $sender);
        }

        return ['reference' => $reference, 'replayed' => $replayed];
    }

    /**
     * Opens one ticket with its staged files and pending email inside the caller's asHead transaction, refused unless it can
     * be sent. The caller sends through ArgoDelivery only after the commit, and discards the files when it does not commit.
     *
     * @param  array{title: string, description: string}  $fields
     * @return array{0: int, 1: string} the ticket's id and reference
     */
    public function open(object $head, string $key, array $fields, array $staged): array
    {
        $this->requireReady($head);
        $database = $this->database();
        $now = $this->now();
        $reference = 'ARG-'.self::code();
        $id = (int) $database->table('argo_tickets')->insertGetId($fields + [
            'reference' => $reference, 'department_id' => $head->department_id, 'status' => 'open', 'submitted_by_user_id' => $head->id,
            'idempotency_key' => $key, 'submitted_at' => $now, 'updated_at' => $now,
        ]);
        foreach ($staged as $position => $file) {
            $database->table('argo_ticket_attachments')->insert(['ticket_id' => $id, 'position' => $position + 1, 'original_name' => $file['original_name'],
                'storage_key' => $file['key'], 'mime_type' => $file['mime_type'], 'size_bytes' => $file['size_bytes'], 'sha256' => $file['sha256']]);
        }
        $database->table('argo_ticket_deliveries')->insert(['ticket_id' => $id, 'sender_user_id' => $head->id, 'smtp_state' => 'pending', 'smtp_attempts' => 0,
            'copy_attempts' => 0, 'created_at' => $now, 'updated_at' => $now]);
        $this->audit($head, 'argo_ticket.reported', $id, null, ['reference' => $reference, 'status' => 'open', 'attachments' => count($staged)], $now);

        return [$id, $reference];
    }

    /** One ticket of the department with its files, status trail and mail outcomes; null when unknown here. */
    public function show(Session $session, string $reference): ?object
    {
        return $this->access->asHead($session, function (object $head) use ($reference): ?object {
            $row = $this->rows($head->department_id)->leftJoin('users as c', 'c.id', '=', 't.status_changed_by_user_id')->where('t.reference', $reference)
                ->addSelect(['t.description', 'c.display_name_ar as changed_ar', 'c.display_name_en as changed_en', 'd.sender_email', 'd.recipients_json',
                    'd.smtp_attempts', 'd.smtp_completed_at', 'd.copy_attempts', 'd.copy_completed_at'])->first();
            if ($row === null) {
                return null;
            }
            $row = $this->present($row);
            $row->attachments = $this->database()->table('argo_ticket_attachments')->where('ticket_id', $row->id)->orderBy('position')
                ->get(['id', 'original_name', 'mime_type', 'size_bytes'])->all();
            $row->recipients = $row->recipients_json === null ? [] : json_decode($row->recipients_json, true, 4, JSON_THROW_ON_ERROR);
            $row->mine = (int) $row->sender_user_id === $head->id;
            $row->can_resend = $row->mine && in_array($row->smtp, ['pending', 'failed'], true);
            $row->can_save_copy = $row->mine && $row->smtp === 'accepted' && in_array($row->copy, ['pending', 'failed', 'unknown'], true);

            return $row;
        });
    }

    /** Sets the status by hand; the same status again changes nothing. @return string done or already */
    public function status(Session $session, string $reference, mixed $status): string
    {
        if (! is_string($status) || ! in_array($status, self::STATUSES, true)) {
            throw ValidationException::withMessages(['status' => __('argo.status_invalid')]);
        }

        return $this->access->asHead($session, function (object $head) use ($reference, $status): string {
            $database = $this->database();
            $row = $database->table('argo_tickets')->where('reference', $reference)->where('department_id', $head->department_id)->lockForUpdate()->first(['id', 'status']);
            if ($row === null) {
                throw new AuthorizationException(__('argo.not_found'), 404);
            }
            if ($row->status === $status) {
                return 'already';
            }
            $now = $this->now();
            $database->table('argo_tickets')->where('id', $row->id)->update(['status' => $status, 'status_changed_at' => $now, 'status_changed_by_user_id' => $head->id,
                'closed_at' => $status === 'closed' ? $now : null, 'updated_at' => $now]);
            $this->audit($head, 'argo_ticket.status_changed', (int) $row->id, ['status' => $row->status], ['status' => $status], $now);

            return 'done';
        });
    }

    /**
     * An intact attachment of a ticket of the department, served under its own sanitized name.
     *
     * @return array{path: string, name: string, mime: string}|null
     */
    public function attachment(Session $session, string $reference, int $id): ?array
    {
        return $this->access->asHead($session, function (object $head) use ($reference, $id): ?array {
            $file = $this->database()->table('argo_ticket_attachments as a')->join('argo_tickets as t', 't.id', '=', 'a.ticket_id')
                ->where('t.reference', $reference)->where('t.department_id', $head->department_id)->where('a.id', $id)
                ->first(['a.original_name', 'a.storage_key', 'a.mime_type', 'a.size_bytes', 'a.sha256']);
            if ($file === null) {
                return null;
            }
            try {
                return ['path' => $this->files->verified($file->storage_key, $file->sha256, (int) $file->size_bytes), 'name' => $file->original_name, 'mime' => $file->mime_type];
            } catch (Throwable) {
                return null;
            }
        });
    }

    /**
     * The sender's deliberate new SMTP attempt for a message that certainly was not sent; an accepted, in-flight or
     * uncertain message is refused, so nothing is sent twice knowingly.
     */
    public function resend(Session $session, string $reference): void
    {
        $ticket = $this->owned($session, $reference, function (object $row): void {
            if (! in_array(ArgoDelivery::states($row)['smtp'], ['pending', 'failed'], true)) {
                throw ValidationException::withMessages(['mail' => __('argo.refused.not_resendable')]);
            }
        });
        $this->delivery->send($ticket['id'], $ticket['sender']);
    }

    /** The sender's new attempt at the Sent copy of an accepted message; SMTP is never used again. */
    public function saveCopy(Session $session, string $reference): void
    {
        $ticket = $this->owned($session, $reference, function (object $row): void {
            $states = ArgoDelivery::states($row);
            if ($states['smtp'] !== 'accepted' || ! in_array($states['copy'], ['pending', 'failed', 'unknown'], true)) {
                throw ValidationException::withMessages(['mail' => __('argo.refused.not_copyable')]);
            }
        });
        $this->delivery->saveCopy($ticket['id'], $ticket['sender']);
    }

    /**
     * Open and under-review tickets of the department submitted at least FOLLOW_UP_HOURS ago, oldest first, read inside the
     * caller's authorized transaction. Closed tickets never appear.
     *
     * @return list<object>
     */
    public function overdue(int $departmentId, int $limit): array
    {
        return $this->database()->table('argo_tickets')->where('department_id', $departmentId)->whereIn('status', self::FOLLOW_UP)
            ->whereRaw('submitted_at <= UTC_TIMESTAMP(6) - INTERVAL '.self::FOLLOW_UP_HOURS.' HOUR')->orderBy('submitted_at')->orderBy('id')->limit($limit)
            ->get(['reference', 'title', 'status', 'submitted_at'])->all();
    }

    public function overdueCount(int $departmentId): int
    {
        return $this->database()->table('argo_tickets')->where('department_id', $departmentId)->whereIn('status', self::FOLLOW_UP)
            ->whereRaw('submitted_at <= UTC_TIMESTAMP(6) - INTERVAL '.self::FOLLOW_UP_HOURS.' HOUR')->count();
    }

    /**
     * Inside an authorized transaction.
     *
     * @return array{ready: bool, reasons: list<string>, recipients: list<string>, mailbox: array}
     */
    private function ready(object $head): array
    {
        $mailbox = $this->mailboxes->describe($head);
        $recipients = array_map(fn (object $row): string => $row->email_address, $this->recipients->open($head->department_id));
        $reasons = [];
        if (! $mailbox['enabled']) {
            $reasons[] = 'transport_disabled';
        }
        if (! $mailbox['corporate']) {
            $reasons[] = 'identity_missing';
        } elseif ($mailbox['linked'] === null) {
            $reasons[] = 'mailbox_missing';
        } elseif (! $mailbox['usable']) {
            $reasons[] = 'identity_changed';
        }
        if ($recipients === []) {
            $reasons[] = 'no_recipients';
        }

        return ['ready' => $reasons === [], 'reasons' => $reasons, 'recipients' => $recipients, 'mailbox' => $mailbox];
    }

    /** Refuses unless a new ticket could be sent now; inside an authorized transaction. */
    public function requireReady(object $head): void
    {
        $ready = $this->ready($head);
        if (! $ready['ready']) {
            throw ValidationException::withMessages(['send' => array_map(fn (string $reason): string => __('argo.not_ready.'.$reason, ['domain' => config('argo.mail.domain')]), $ready['reasons'])]);
        }
    }

    private function prior(object $head, string $key): ?string
    {
        return $this->database()->table('argo_tickets')->where('submitted_by_user_id', $head->id)->where('idempotency_key', $key)->lockForUpdate()->value('reference');
    }

    /**
     * The sender's own ticket of the department with its delivery row, checked by $check inside the authorized transaction.
     *
     * @return array{id: int, sender: int}
     */
    private function owned(Session $session, string $reference, callable $check): array
    {
        return $this->access->asHead($session, function (object $head) use ($reference, $check): array {
            $row = $this->database()->table('argo_tickets as t')->join('argo_ticket_deliveries as d', 'd.ticket_id', '=', 't.id')
                ->where('t.reference', $reference)->where('t.department_id', $head->department_id)
                ->select(['t.id', 'd.sender_user_id', 'd.smtp_state', 'd.copy_state'])->selectRaw(ArgoDelivery::lapsedColumns())->first();
            if ($row === null) {
                throw new AuthorizationException(__('argo.not_found'), 404);
            }
            if ((int) $row->sender_user_id !== $head->id) {
                throw ValidationException::withMessages(['mail' => __('argo.refused.not_sender')]);
            }
            $check($row);

            return ['id' => (int) $row->id, 'sender' => $head->id];
        });
    }

    /** Ticket rows of one department with the submitter's names, the follow-up flag and the delivery columns. */
    private function rows(int $departmentId): Builder
    {
        return $this->database()->table('argo_tickets as t')->join('users as s', 's.id', '=', 't.submitted_by_user_id')
            ->leftJoin('argo_ticket_deliveries as d', 'd.ticket_id', '=', 't.id')->where('t.department_id', $departmentId)
            ->select(['t.id', 't.reference', 't.title', 't.status', 't.submitted_at', 't.status_changed_at', 't.closed_at', 't.submitted_by_user_id',
                's.display_name_ar as submitter_ar', 's.display_name_en as submitter_en', 'd.sender_user_id', 'd.smtp_state', 'd.smtp_error', 'd.copy_state', 'd.copy_error'])
            ->selectRaw("(t.status IN ('open', 'under_review') AND t.submitted_at <= UTC_TIMESTAMP(6) - INTERVAL ".self::FOLLOW_UP_HOURS.' HOUR) AS overdue')
            ->selectRaw(ArgoDelivery::lapsedColumns());
    }

    private function present(object $row): object
    {
        $states = $row->smtp_state === null ? ['smtp' => null, 'copy' => null] : ArgoDelivery::states($row);
        $row->smtp = $states['smtp'];
        $row->copy = $states['copy'];
        $row->overdue = (int) $row->overdue === 1;

        return $row;
    }

    /**
     * The validated, cleaned text of a ticket or an internal report.
     *
     * @return array{title: string, description: string}
     */
    public function fields(array $input): array
    {
        $labels = ['title' => __('argo.fields.title'), 'description' => __('argo.fields.description')];
        $data = Validator::make($input, [
            'title' => ['required', 'string', 'max:'.self::TITLE_MAX], 'description' => ['required', 'string', 'max:'.self::DESCRIPTION_MAX],
        ], [], $labels)->validate();
        $title = preg_replace('/[\p{C}]+/u', ' ', $data['title']);
        $title = is_string($title) ? trim((string) preg_replace('/\s+/u', ' ', $title)) : '';
        $description = preg_replace(['/\r\n?/u', '/[^\P{C}\n]+/u'], ["\n", ' '], $data['description']);
        $description = is_string($description) ? trim((string) preg_replace('/[ \t]+\n/u', "\n", $description)) : '';
        foreach (['title' => $title, 'description' => $description] as $field => $value) {
            if ($value === '') {
                throw ValidationException::withMessages([$field => __('validation.required', ['attribute' => $labels[$field]])]);
            }
        }

        return ['title' => $title, 'description' => $description];
    }

    /**
     * The optional uploads, each inspected by the administrative-file intake and copied to the private disk.
     *
     * @return list<array{key: string, original_name: string, mime_type: string, size_bytes: int, sha256: string}>
     */
    public function stage(mixed $files): array
    {
        if ($files === null || $files === '' || $files === []) {
            return [];
        }
        if ($files instanceof UploadedFile) {
            $files = [$files];
        }
        // A multiple file field submitted without a choice arrives as [null].
        $files = is_array($files) ? array_values(array_filter($files, fn (mixed $file): bool => $file !== null && $file !== '')) : $files;
        if ($files === []) {
            return [];
        }
        if (! is_array($files) || count($files) > self::MAX_FILES) {
            throw ValidationException::withMessages(['attachments' => __('argo.attachments_count', ['max' => self::MAX_FILES])]);
        }
        $inspected = [];
        foreach ($files as $file) {
            $inspected[] = $this->intake->inspectUpload($file, 'attachments');
        }
        $staged = [];
        try {
            foreach ($inspected as $file) {
                $staged[] = ['key' => $this->files->stage($file['path'], $file['sha256']), 'original_name' => $file['original_name'], 'mime_type' => $file['mime_type'],
                    'size_bytes' => $file['size_bytes'], 'sha256' => $file['sha256']];
            }
        } catch (Throwable $error) {
            $this->discard($staged);

            throw $error;
        }

        return $staged;
    }

    public function discard(array $staged): void
    {
        foreach ($staged as $file) {
            $this->files->discard($file['key']);
        }
    }

    private function audit(object $head, string $event, int $id, ?array $before, array $after, string $now): void
    {
        $this->database()->table('audit_events')->insert([
            'event_type' => $event, 'actor_user_id' => $head->id, 'actor_role_id' => $head->role_id, 'actor_department_id' => $head->department_id,
            'subject_type' => 'argo_ticket', 'subject_id' => $id, 'department_id' => $head->department_id,
            'before_json' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'after_json' => json_encode($after, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), 'result' => 'success', 'occurred_at' => $now,
        ]);
    }

    /** The random part of a ticket's or a report's reference. */
    public static function code(): string
    {
        $code = '';
        for ($i = 0; $i < 8; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $code;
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
