<?php

namespace App\Complaints;

use App\Reservations\GroundReminders;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * EMP-COMPLAINTS first slice: an employee submits a text complaint to HR and follows only their own; HR alone lists, reads,
 * acknowledges, answers once and closes. Every read and command runs through ComplaintAccess in the locked staff session.
 *
 * Privacy rules this class keeps: the submitting account is written only to employee_complaint_submitters, which is read
 * only by the submitter's own queries; HR reads select named columns of employee_complaints alone, show the submission date
 * without its time, and show a name only for an identified complaint (the submitter's own account, never a typed name).
 * Nothing here writes the shared audit, command or notification tables, which would tie an account to a complaint for other
 * readers; the HR handling trail is kept on the complaint row. Subject, body and reply are never logged. The identity
 * choice cannot change after submission, and there is no editing, forwarding or attachment in this slice.
 */
final class EmployeeComplaints
{
    public const PER_PAGE = 25;

    public const STATUSES = ['submitted', 'acknowledged', 'responded', 'closed'];

    public const IDENTITIES = ['anonymous', 'identified'];

    /** Command => statuses it may start from. */
    public const COMMANDS = ['acknowledge' => ['submitted'], 'respond' => ['submitted', 'acknowledged'], 'close' => ['submitted', 'acknowledged', 'responded']];

    public const REFERENCE = 'CMP-[A-HJ-NP-Z2-9]{10}';

    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function __construct(private readonly ComplaintAccess $access) {}

    /** The submitter's own complaints, newest first. */
    public function mine(Session $session, int $page): LengthAwarePaginator
    {
        return $this->access->asSubmitter($session, fn (object $viewer): LengthAwarePaginator => $this->own($viewer)
            ->orderByDesc('c.id')->paginate(self::PER_PAGE, ['c.reference', 'c.subject', 'c.status', 'c.identity_mode', 'c.submitted_at', 'c.responded_at'], 'page', $page));
    }

    /** One of the submitter's own complaints with HR's reply; anyone else's or an unknown reference is null, alike. */
    public function mineOne(Session $session, string $reference): ?object
    {
        return $this->access->asSubmitter($session, fn (object $viewer): ?object => $this->own($viewer)->where('c.reference', $reference)
            ->first(['c.reference', 'c.subject', 'c.body', 'c.status', 'c.identity_mode', 'c.submitted_at', 'c.acknowledged_at', 'c.hr_reply', 'c.responded_at', 'c.closed_at']));
    }

    /** Submits one complaint; a repeated submission of the same form returns the first complaint's reference. */
    public function submit(Session $session, mixed $key, array $input): string
    {
        if (! is_string($key) || preg_match('/\A[A-Za-z0-9-]{16,64}\z/', $key) !== 1) {
            throw ValidationException::withMessages(['form' => __('complaints.resubmit')]);
        }
        $data = Validator::make($input, [
            'subject' => ['required', 'string', 'max:190'], 'body' => ['required', 'string', 'max:5000'],
            'identity' => ['nullable', 'string', 'in:'.implode(',', self::IDENTITIES)],
        ], [], [
            'subject' => __('complaints.field_subject'), 'body' => __('complaints.field_body'), 'identity' => __('complaints.field_identity'),
        ])->validate();
        $subject = $this->clean($data['subject'], 'subject', 'complaints.field_subject', false);
        $body = $this->clean($data['body'], 'body', 'complaints.field_body', true);
        $identity = ($data['identity'] ?? null) === 'identified' ? 'identified' : 'anonymous';

        return $this->access->asSubmitter($session, function (object $viewer) use ($key, $subject, $body, $identity): string {
            $database = $this->database();
            $prior = $database->table('employee_complaint_submitters as s')->join('employee_complaints as c', 'c.id', '=', 's.complaint_id')
                ->where('s.submitter_user_id', $viewer->id)->where('s.idempotency_key', $key)->lockForUpdate()->value('c.reference');
            if ($prior !== null) {
                return $prior;
            }
            $now = $this->now();
            $reference = $this->reference();
            $id = (int) $database->table('employee_complaints')->insertGetId([
                'reference' => $reference, 'identity_mode' => $identity, 'identified_user_id' => $identity === 'identified' ? $viewer->id : null,
                'subject' => $subject, 'body' => $body, 'status' => 'submitted', 'submitted_at' => $now, 'updated_at' => $now,
            ]);
            $database->table('employee_complaint_submitters')->insert(['complaint_id' => $id, 'submitter_user_id' => $viewer->id, 'idempotency_key' => $key]);

            return $reference;
        });
    }

    /**
     * HR's list of every complaint, newest first, optionally one status. Rows carry the reference, subject, status, identity
     * choice and submission date only.
     */
    public function inbox(Session $session, ?string $status, int $page): LengthAwarePaginator
    {
        return $this->access->asHandler($session, function () use ($status, $page): LengthAwarePaginator {
            $items = $this->database()->table('employee_complaints as c')
                ->when($status !== null, fn (Builder $query) => $query->where('c.status', $status))
                ->orderByDesc('c.id')->paginate(self::PER_PAGE, ['c.reference', 'c.subject', 'c.status', 'c.identity_mode', 'c.submitted_at'], 'page', $page);
            $items->setCollection($items->getCollection()->map(fn (object $row): object => $this->dated($row)));

            return $items;
        });
    }

    /**
     * HR's view of one complaint: content, identity choice, the submitter's name only when they chose to show it, the
     * submission date, the handling steps and the reply. Null for an unknown reference.
     */
    public function handle(Session $session, string $reference): ?object
    {
        return $this->access->asHandler($session, function () use ($reference): ?object {
            $row = $this->database()->table('employee_complaints as c')
                ->leftJoin('users as i', fn (JoinClause $join) => $join->on('i.id', '=', 'c.identified_user_id')->where('c.identity_mode', '=', 'identified'))
                ->leftJoin('users as a', 'a.id', '=', 'c.acknowledged_by_user_id')->leftJoin('users as r', 'r.id', '=', 'c.responded_by_user_id')
                ->leftJoin('users as x', 'x.id', '=', 'c.closed_by_user_id')->where('c.reference', $reference)
                ->first(['c.reference', 'c.subject', 'c.body', 'c.status', 'c.identity_mode', 'c.submitted_at', 'c.acknowledged_at', 'c.hr_reply',
                    'c.responded_at', 'c.closed_at', 'i.display_name_ar as identified_name_ar', 'i.display_name_en as identified_name_en',
                    'a.display_name_ar as acknowledged_by_ar', 'a.display_name_en as acknowledged_by_en', 'r.display_name_ar as responded_by_ar',
                    'r.display_name_en as responded_by_en', 'x.display_name_ar as closed_by_ar', 'x.display_name_en as closed_by_en']);

            return $row === null ? null : $this->dated($row);
        });
    }

    /** The number of complaints HR has not acknowledged yet; null for anyone who does not handle complaints. */
    public function waiting(Session $session): ?int
    {
        try {
            return $this->access->asHandler($session, fn (): int => $this->database()->table('employee_complaints')->where('status', 'submitted')->count());
        } catch (AuthorizationException) {
            return null;
        }
    }

    /**
     * One HR step on a complaint. A step the complaint is already past changes nothing.
     *
     * @return string done or already
     */
    public function command(Session $session, string $reference, string $command, array $input): string
    {
        if (! array_key_exists($command, self::COMMANDS)) {
            throw new NotFoundHttpException;
        }
        $reply = null;
        if ($command === 'respond') {
            $data = Validator::make($input, ['reply' => ['required', 'string', 'max:5000']], [], ['reply' => __('complaints.field_reply')])->validate();
            $reply = $this->clean($data['reply'], 'reply', 'complaints.field_reply', true);
        }

        return $this->access->asHandler($session, function (object $viewer) use ($reference, $command, $reply): string {
            $database = $this->database();
            $status = $database->table('employee_complaints')->where('reference', $reference)->lockForUpdate()->value('status');
            if ($status === null) {
                throw new NotFoundHttpException;
            }
            if (! in_array($status, self::COMMANDS[$command], true)) {
                return 'already';
            }
            $now = $this->now();
            $database->table('employee_complaints')->where('reference', $reference)->where('status', $status)->update(match ($command) {
                'acknowledge' => ['status' => 'acknowledged', 'acknowledged_at' => $now, 'acknowledged_by_user_id' => $viewer->id],
                'respond' => ['status' => 'responded', 'hr_reply' => $reply, 'responded_at' => $now, 'responded_by_user_id' => $viewer->id],
                'close' => ['status' => 'closed', 'closed_at' => $now, 'closed_by_user_id' => $viewer->id],
            } + ['updated_at' => $now]);

            return 'done';
        });
    }

    /** The private submitter link, read only for the submitter themself. */
    private function own(object $viewer): Builder
    {
        return $this->database()->table('employee_complaints as c')->join('employee_complaint_submitters as s', 's.complaint_id', '=', 'c.id')
            ->where('s.submitter_user_id', $viewer->id);
    }

    /** HR sees the Damascus submission date, never its time, so the moment of submission is not a clue to who sent it. */
    private function dated(object $row): object
    {
        $values = (array) $row;
        $values['submitted_on'] = substr(GroundReminders::local($row->submitted_at), 0, 10);
        unset($values['submitted_at']);

        return (object) $values;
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
