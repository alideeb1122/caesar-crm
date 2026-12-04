<?php

namespace App\Complaints;

use App\DepartmentFiles\DepartmentFileIntake;
use App\Reservations\GroundReminders;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Employee complaints (EMP-COMPLAINTS, reworked by HR-WORKSPACE). An employee submits a categorised complaint to HR, with
 * at most one private attachment, and follows only their own; HR alone takes ownership, asks for clarification, keeps
 * internal notes and closes with an outcome the employee sees; the Owner reads everything HR reads and changes nothing
 * (D-283). Every read and command runs through ComplaintAccess in the locked current session.
 *
 * Privacy rules this class keeps: the submitting account is written only to employee_complaint_submitters, which is read
 * only by the submitter's own queries; HR and Owner reads select named columns of the complaint tables alone and never join
 * it. They show the submission date without its time, an employee reply's date without its time, and a name only for an
 * identified complaint (the submitter's own account, never a typed name). An attachment row has no uploader, name or time,
 * and its download name is the complaint reference. Nothing here writes the shared audit, command or notification tables,
 * which would tie an account to a complaint for other readers; the handling trail is kept on the complaint and its
 * messages. Subjects, bodies and messages are never logged. Complaints from before the rework keep their status, reply
 * and history; they simply have no category.
 */
final class EmployeeComplaints
{
    public const PER_PAGE = 25;

    public const STATUSES = ['submitted', 'acknowledged', 'clarification', 'responded', 'closed'];

    public const CATEGORIES = ['conduct', 'workload', 'schedule', 'pay', 'environment', 'other'];

    public const IDENTITIES = ['anonymous', 'identified'];

    private const OPEN = ['submitted', 'acknowledged', 'clarification', 'responded'];

    /** HR command => statuses it may start from; nothing changes a closed complaint except an internal note. */
    public const COMMANDS = ['take' => self::OPEN, 'clarify' => self::OPEN, 'note' => self::STATUSES, 'close' => self::OPEN];

    public const REFERENCE = 'CMP-[A-HJ-NP-Z2-9]{10}';

    public const DISK = 'complaint_attachments';

    /** Stored attachment type => download extension; office files are refused, they carry author data too easily. */
    public const ATTACHMENT_TYPES = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];

    public const ATTACHMENT_MAX_BYTES = 10485760;

    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function __construct(private readonly ComplaintAccess $access, private readonly DepartmentFileIntake $intake) {}

    /** The submitter's own complaints, newest first. */
    public function mine(Session $session, int $page): LengthAwarePaginator
    {
        return $this->access->asSubmitter($session, fn (object $viewer): LengthAwarePaginator => $this->own($viewer)->orderByDesc('c.id')
            ->paginate(self::PER_PAGE, ['c.reference', 'c.category', 'c.subject', 'c.status', 'c.identity_mode', 'c.submitted_at', 'c.responded_at', 'c.closed_at'], 'page', $page));
    }

    /**
     * One of the submitter's own complaints with what HR shared: clarification questions, the employee's own replies, the
     * outcome and any legacy reply. Internal notes and HR names are never part of it. Anyone else's or an unknown
     * reference is null, alike.
     */
    public function mineOne(Session $session, string $reference): ?object
    {
        return $this->access->asSubmitter($session, function (object $viewer) use ($reference): ?object {
            $row = $this->own($viewer)->where('c.reference', $reference)->first(['c.id', 'c.reference', 'c.category', 'c.subject', 'c.body', 'c.status',
                'c.identity_mode', 'c.submitted_at', 'c.acknowledged_at', 'c.hr_reply', 'c.responded_at', 'c.closed_at', 'c.outcome']);
            if ($row === null) {
                return null;
            }
            $row->messages = $this->database()->table('employee_complaint_messages')->where('complaint_id', $row->id)
                ->whereIn('kind', ['clarification', 'employee_reply'])->orderBy('id')->get(['kind', 'body', 'created_at'])->all();
            $row->attachment = $this->attachmentMeta((int) $row->id);
            unset($row->id);

            return $row;
        });
    }

    /** How many of the submitter's own complaints wait for their clarification; null for anyone who cannot submit. */
    public function awaitingMe(Session $session): ?int
    {
        try {
            return $this->access->asSubmitter($session, fn (object $viewer): int => $this->own($viewer)->where('c.status', 'clarification')->count());
        } catch (AuthorizationException) {
            return null;
        }
    }

    /**
     * Submits one complaint; a repeated submission of the same form returns the first complaint's reference. The optional
     * attachment is inspected (real PDF, JPEG or PNG content, 10MB) and stored privately before the transaction, and removed
     * again when no new complaint row takes it.
     */
    public function submit(Session $session, mixed $key, array $input, mixed $file = null): string
    {
        if (! is_string($key) || preg_match('/\A[A-Za-z0-9-]{16,64}\z/', $key) !== 1) {
            throw ValidationException::withMessages(['form' => __('complaints.resubmit')]);
        }
        $data = Validator::make($input, [
            'category' => ['required', 'string', 'in:'.implode(',', self::CATEGORIES)],
            'subject' => ['required', 'string', 'max:190'], 'body' => ['required', 'string', 'max:5000'],
            'identity' => ['nullable', 'string', 'in:'.implode(',', self::IDENTITIES)],
        ], [], [
            'category' => __('complaints.field_category'), 'subject' => __('complaints.field_subject'), 'body' => __('complaints.field_body'),
            'identity' => __('complaints.field_identity'),
        ])->validate();
        $subject = $this->clean($data['subject'], 'subject', 'complaints.field_subject', false);
        $body = $this->clean($data['body'], 'body', 'complaints.field_body', true);
        $identity = ($data['identity'] ?? null) === 'identified' ? 'identified' : 'anonymous';
        // Refuse any other account before a byte is read or stored; the write transaction checks again under lock.
        $this->access->asSubmitter($session, fn (): bool => true);
        $staged = $this->stage($file);
        try {
            [$reference, $replayed] = $this->access->asSubmitter($session, function (object $viewer) use ($key, $data, $subject, $body, $identity, $staged): array {
                $database = $this->database();
                $prior = $database->table('employee_complaint_submitters as s')->join('employee_complaints as c', 'c.id', '=', 's.complaint_id')
                    ->where('s.submitter_user_id', $viewer->id)->where('s.idempotency_key', $key)->lockForUpdate()->value('c.reference');
                if ($prior !== null) {
                    return [$prior, true];
                }
                $now = $this->now();
                $reference = $this->reference();
                $id = (int) $database->table('employee_complaints')->insertGetId([
                    'reference' => $reference, 'category' => $data['category'], 'identity_mode' => $identity,
                    'identified_user_id' => $identity === 'identified' ? $viewer->id : null,
                    'subject' => $subject, 'body' => $body, 'status' => 'submitted', 'submitted_at' => $now, 'updated_at' => $now,
                ]);
                $database->table('employee_complaint_submitters')->insert(['complaint_id' => $id, 'submitter_user_id' => $viewer->id, 'idempotency_key' => $key]);
                if ($staged !== null) {
                    $database->table('employee_complaint_attachments')->insert(['complaint_id' => $id, 'storage_key' => $staged['key'],
                        'mime_type' => $staged['mime_type'], 'size_bytes' => $staged['size_bytes'], 'sha256' => $staged['sha256']]);
                }

                return [$reference, false];
            });
        } catch (Throwable $error) {
            $this->discard($staged);

            throw $error;
        }
        if ($replayed) {
            $this->discard($staged);
        }

        return $reference;
    }

    /** The submitter answers HR's clarification request; the complaint returns to HR's review. */
    public function reply(Session $session, string $reference, array $input): string
    {
        $message = $this->message($input);

        return $this->access->asSubmitter($session, function (object $viewer) use ($reference, $message): string {
            $row = $this->own($viewer)->where('c.reference', $reference)->lockForUpdate()->first(['c.id', 'c.status']);
            if ($row === null) {
                throw new NotFoundHttpException;
            }
            if ($row->status !== 'clarification') {
                return 'already';
            }
            $now = $this->now();
            $this->database()->table('employee_complaint_messages')->insert(['complaint_id' => $row->id, 'kind' => 'employee_reply', 'body' => $message,
                'author_user_id' => null, 'created_at' => $now]);
            $this->database()->table('employee_complaints')->where('id', $row->id)->where('status', 'clarification')
                ->update(['status' => 'acknowledged', 'updated_at' => $now]);

            return 'done';
        });
    }

    /** HR's list of every complaint, newest first, optionally one status; no sender data. */
    public function inbox(Session $session, ?string $status, int $page): LengthAwarePaginator
    {
        return $this->access->asHandler($session, fn (): LengthAwarePaginator => $this->list($status, $page));
    }

    /** The Owner's read-only list: exactly HR's list. */
    public function ownerInbox(Session $session, ?string $status, int $page): LengthAwarePaginator
    {
        return $this->access->asOwner($session, fn (): LengthAwarePaginator => $this->list($status, $page));
    }

    /** HR's view of one complaint with its whole handling trail, internal notes included. Null for an unknown reference. */
    public function handle(Session $session, string $reference): ?object
    {
        return $this->access->asHandler($session, fn (): ?object => $this->detail($reference));
    }

    /** The Owner's read-only view of one complaint: exactly HR's view. */
    public function ownerOne(Session $session, string $reference): ?object
    {
        return $this->access->asOwner($session, fn (): ?object => $this->detail($reference));
    }

    /** The number of complaints HR has not taken yet; null for anyone who does not handle complaints. */
    public function waiting(Session $session): ?int
    {
        try {
            return $this->access->asHandler($session, fn (): int => $this->database()->table('employee_complaints')->where('status', 'submitted')->count());
        } catch (AuthorizationException) {
            return null;
        }
    }

    /**
     * One HR step on a complaint. take makes the current HR account the responsible reviewer; clarify asks the employee a
     * question they see; note adds an internal note only HR and the Owner read; close records the outcome the employee sees.
     * A step the complaint is already past changes nothing.
     *
     * @return string done or already
     */
    public function command(Session $session, string $reference, string $command, array $input): string
    {
        if (! array_key_exists($command, self::COMMANDS)) {
            throw new NotFoundHttpException;
        }
        $text = match ($command) {
            'clarify', 'note' => $this->message($input),
            'close' => $this->outcome($input),
            default => null,
        };

        return $this->access->asHandler($session, function (object $viewer) use ($reference, $command, $text): string {
            $database = $this->database();
            $row = $database->table('employee_complaints')->where('reference', $reference)->lockForUpdate()
                ->first(['id', 'status', 'assignee_user_id', 'acknowledged_at']);
            if ($row === null) {
                throw new NotFoundHttpException;
            }
            $mine = $row->assignee_user_id !== null && (int) $row->assignee_user_id === $viewer->id;
            if (! in_array($row->status, self::COMMANDS[$command], true) || ($command === 'take' && $mine && $row->status !== 'submitted')) {
                return 'already';
            }
            $now = $this->now();
            $assign = $mine ? [] : ['assignee_user_id' => $viewer->id, 'assigned_at' => $now];
            $review = $row->acknowledged_at === null ? ['acknowledged_at' => $now, 'acknowledged_by_user_id' => $viewer->id] : [];
            $keep = $row->assignee_user_id === null ? $assign : [];
            $changes = match ($command) {
                'take' => $assign + $review + ($row->status === 'submitted' ? ['status' => 'acknowledged'] : []),
                'clarify' => ['status' => 'clarification'] + $review + $keep,
                'note' => [],
                'close' => ['status' => 'closed', 'closed_at' => $now, 'closed_by_user_id' => $viewer->id, 'outcome' => $text] + $keep,
            };
            if (in_array($command, ['clarify', 'note'], true)) {
                $database->table('employee_complaint_messages')->insert(['complaint_id' => $row->id, 'kind' => $command === 'clarify' ? 'clarification' : 'internal_note',
                    'body' => $text, 'author_user_id' => $viewer->id, 'created_at' => $now]);
            }
            $database->table('employee_complaints')->where('id', $row->id)->where('status', $row->status)->update($changes + ['updated_at' => $now]);

            return 'done';
        });
    }

    /**
     * The intact attachment of one complaint for its submitter, HR or the Owner ($as), named after the reference only.
     * An unknown reference, a complaint without a file or another person's complaint is null, alike; a missing or changed
     * copy is never served.
     *
     * @return array{path: string, name: string, mime: string}|null
     */
    public function attachment(Session $session, string $reference, string $as): ?array
    {
        $read = function (?object $viewer) use ($reference): ?array {
            $query = $viewer === null ? $this->database()->table('employee_complaints as c') : $this->own($viewer);
            $row = $query->join('employee_complaint_attachments as a', 'a.complaint_id', '=', 'c.id')->where('c.reference', $reference)
                ->first(['c.reference', 'a.storage_key', 'a.mime_type', 'a.size_bytes', 'a.sha256']);
            if ($row === null || ! isset(self::ATTACHMENT_TYPES[$row->mime_type]) || preg_match('/\A[0-9a-f]{64}\z/', $row->storage_key) !== 1) {
                return null;
            }
            $path = Storage::disk(self::DISK)->path($row->storage_key);
            if (! is_file($path) || filesize($path) !== (int) $row->size_bytes || ! hash_equals($row->sha256, (string) hash_file('sha256', $path))) {
                return null;
            }

            return ['path' => $path, 'name' => $row->reference.'-attachment.'.self::ATTACHMENT_TYPES[$row->mime_type], 'mime' => $row->mime_type];
        };

        return match ($as) {
            'submitter' => $this->access->asSubmitter($session, fn (object $viewer): ?array => $read($viewer)),
            'handler' => $this->access->asHandler($session, fn (): ?array => $read(null)),
            'owner' => $this->access->asOwner($session, fn (): ?array => $read(null)),
        };
    }

    /** HR's and the Owner's list: reference, category, subject, status, identity choice, reviewer and submission date only. */
    private function list(?string $status, int $page): LengthAwarePaginator
    {
        $items = $this->database()->table('employee_complaints as c')->leftJoin('users as o', 'o.id', '=', DB::raw('COALESCE(c.assignee_user_id, c.acknowledged_by_user_id)'))
            ->when($status !== null, fn (Builder $query) => $query->where('c.status', $status))
            ->select(['c.reference', 'c.category', 'c.subject', 'c.status', 'c.identity_mode', 'c.submitted_at', 'o.display_name_ar as reviewer_ar', 'o.display_name_en as reviewer_en'])
            ->selectSub(fn (Builder $last) => $last->from('employee_complaint_messages as m')->whereColumn('m.complaint_id', 'c.id')
                ->where('m.kind', '<>', 'internal_note')->orderByDesc('m.id')->limit(1)->select('m.kind'), 'last_kind')
            ->orderByDesc('c.id')->paginate(self::PER_PAGE, ['*'], 'page', $page);
        $items->setCollection($items->getCollection()->map(fn (object $row): object => $this->dated($row)));

        return $items;
    }

    /**
     * One complaint as HR and the Owner read it: content, category, identity choice, the submitter's name only when they
     * chose to show it, the submission date, the responsible reviewer, every handling step and message, the outcome and
     * the attachment's type and size.
     */
    private function detail(string $reference): ?object
    {
        $row = $this->database()->table('employee_complaints as c')
            ->leftJoin('users as i', fn (JoinClause $join) => $join->on('i.id', '=', 'c.identified_user_id')->where('c.identity_mode', '=', 'identified'))
            ->leftJoin('users as o', 'o.id', '=', DB::raw('COALESCE(c.assignee_user_id, c.acknowledged_by_user_id)'))
            ->leftJoin('users as a', 'a.id', '=', 'c.acknowledged_by_user_id')->leftJoin('users as r', 'r.id', '=', 'c.responded_by_user_id')
            ->leftJoin('users as x', 'x.id', '=', 'c.closed_by_user_id')->where('c.reference', $reference)
            ->first(['c.id', 'c.reference', 'c.category', 'c.subject', 'c.body', 'c.status', 'c.identity_mode', 'c.submitted_at', 'c.acknowledged_at', 'c.hr_reply',
                'c.responded_at', 'c.closed_at', 'c.outcome', 'c.assigned_at', 'c.assignee_user_id', 'i.display_name_ar as identified_name_ar', 'i.display_name_en as identified_name_en',
                'o.display_name_ar as reviewer_ar', 'o.display_name_en as reviewer_en', 'a.display_name_ar as acknowledged_by_ar', 'a.display_name_en as acknowledged_by_en',
                'r.display_name_ar as responded_by_ar', 'r.display_name_en as responded_by_en', 'x.display_name_ar as closed_by_ar', 'x.display_name_en as closed_by_en']);
        if ($row === null) {
            return null;
        }
        $row->messages = $this->database()->table('employee_complaint_messages as m')->leftJoin('users as u', 'u.id', '=', 'm.author_user_id')
            ->where('m.complaint_id', $row->id)->orderBy('m.id')->get(['m.kind', 'm.body', 'm.created_at', 'u.display_name_ar as author_ar', 'u.display_name_en as author_en'])
            // An employee reply shows its date only, like the submission, so its moment is not a clue to who sent it.
            ->map(function (object $message): object {
                $message->created_on = substr(GroundReminders::local($message->created_at), 0, 10);
                if ($message->kind === 'employee_reply') {
                    unset($message->created_at);
                }

                return $message;
            })->all();
        $row->attachment = $this->attachmentMeta((int) $row->id);
        $row->assignee_user_id = $row->assignee_user_id === null ? null : (int) $row->assignee_user_id;
        unset($row->id);

        return $this->dated($row);
    }

    private function attachmentMeta(int $complaintId): ?object
    {
        return $this->database()->table('employee_complaint_attachments')->where('complaint_id', $complaintId)->first(['mime_type', 'size_bytes']);
    }

    /** The private submitter link, read only for the submitter themself. */
    private function own(object $viewer): Builder
    {
        return $this->database()->table('employee_complaints as c')->join('employee_complaint_submitters as s', 's.complaint_id', '=', 'c.id')
            ->where('s.submitter_user_id', $viewer->id);
    }

    /** HR and the Owner see the Damascus submission date, never its time, so the moment of submission is not a clue to who sent it. */
    private function dated(object $row): object
    {
        $values = (array) $row;
        $values['submitted_on'] = substr(GroundReminders::local($row->submitted_at), 0, 10);
        unset($values['submitted_at']);

        return (object) $values;
    }

    /**
     * The optional upload, inspected and copied to the private complaint disk under a fresh server key; null when none.
     *
     * @return array{key: string, mime_type: string, size_bytes: int, sha256: string}|null
     */
    private function stage(mixed $file): ?array
    {
        if ($file === null || $file === '' || $file === []) {
            return null;
        }
        $invalid = fn (): ValidationException => ValidationException::withMessages(['attachment' => __('complaints.attachment_invalid')]);
        if (! $file instanceof UploadedFile) {
            throw $invalid();
        }
        try {
            $inspected = $this->intake->inspectUpload($file, 'attachment');
        } catch (ValidationException) {
            throw $invalid();
        }
        if (! isset(self::ATTACHMENT_TYPES[$inspected['mime_type']]) || $inspected['size_bytes'] > self::ATTACHMENT_MAX_BYTES) {
            throw $invalid();
        }
        $disk = Storage::disk(self::DISK);
        $key = bin2hex(random_bytes(32));
        try {
            $stream = fopen($inspected['path'], 'rb');
            if ($stream === false) {
                throw new RuntimeException('The complaint attachment could not be read.');
            }
            try {
                $disk->writeStream($key, $stream);
            } finally {
                fclose($stream);
            }
            if (hash_file('sha256', $disk->path($key)) !== $inspected['sha256']) {
                throw new RuntimeException('The stored complaint attachment changed during upload.');
            }
        } catch (Throwable $error) {
            $this->discard(['key' => $key]);

            throw $error;
        }

        return ['key' => $key, 'mime_type' => $inspected['mime_type'], 'size_bytes' => $inspected['size_bytes'], 'sha256' => $inspected['sha256']];
    }

    /** Removes a staged file no complaint row took; a cleanup failure is reported, never thrown over the original outcome. */
    private function discard(?array $staged): void
    {
        if ($staged === null) {
            return;
        }
        try {
            $disk = Storage::disk(self::DISK);
            if (preg_match('/\A[0-9a-f]{64}\z/', $staged['key']) === 1 && $disk->exists($staged['key'])) {
                $disk->delete($staged['key']);
            }
        } catch (Throwable $cleanup) {
            report($cleanup);
        }
    }

    private function message(array $input): string
    {
        $data = Validator::make($input, ['message' => ['required', 'string', 'max:5000']], [], ['message' => __('complaints.field_message')])->validate();

        return $this->clean($data['message'], 'message', 'complaints.field_message', true);
    }

    private function outcome(array $input): string
    {
        $data = Validator::make($input, ['outcome' => ['required', 'string', 'max:5000']], [], ['outcome' => __('complaints.field_outcome')])->validate();

        return $this->clean($data['outcome'], 'outcome', 'complaints.field_outcome', true);
    }

    private function reference(): string
    {
        $code = '';
        for ($i = 0; $i < 10; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return 'CMP-'.$code;
    }

    /** Text without control characters; multiline text keeps its line breaks. */
    private function clean(string $value, string $field, string $label, bool $multiline): string
    {
        if ($multiline) {
            $value = preg_replace(['/\r\n?/u', '/[^\P{C}\n]+/u'], ["\n", ' '], $value);
            $value = is_string($value) ? trim(preg_replace('/[ \t]+\n/u', "\n", $value)) : '';
        } else {
            $value = preg_replace('/[\p{C}]+/u', ' ', $value);
            $value = is_string($value) ? trim(preg_replace('/\s+/u', ' ', $value)) : '';
        }
        if ($value === '') {
            throw ValidationException::withMessages([$field => __('validation.required', ['attribute' => __($label)])]);
        }

        return $value;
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
