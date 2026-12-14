<?php

namespace App\Argo;

use App\Identity\UserSessionRows;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Effective-dated Argo recipient addresses of the heads' department (D-288), after FinanceRoutes' pattern but in their own
 * table: an Argo address is never a finance recipient and finance settings never send Argo tickets. Settings only; nothing
 * here sends mail. A change takes effect at the database's current UTC time and never rewrites an earlier period.
 * Every command: fresh head check with the department row locked -> scoped lookup -> command ledger (same key and payload
 * replays, a different payload is refused) -> validation -> write -> audit, all in one transaction.
 */
final class ArgoRecipients
{
    public const PER_PAGE = [10, 25, 50, 100];

    public function __construct(private readonly ArgoAccess $access, private readonly UserSessionRows $digests) {}

    /** The department's open addresses, oldest first. */
    public function current(Session $session): array
    {
        return $this->access->asHead($session, fn (object $head): array => $this->open($head->department_id));
    }

    /** Every period of the department, newest first. */
    public function history(Session $session, int $perPage): LengthAwarePaginator
    {
        $perPage = in_array($perPage, self::PER_PAGE, true) ? $perPage : 25;

        return $this->access->asHead($session, fn (object $head): LengthAwarePaginator => $this->rows()
            ->where('r.department_id', $head->department_id)->orderByDesc('r.effective_from')->orderByDesc('r.id')->paginate($perPage));
    }

    /**
     * The open addresses of a department, read inside the caller's authorized transaction.
     *
     * @return list<object>
     */
    public function open(int $departmentId): array
    {
        return $this->rows()->where('r.department_id', $departmentId)->whereNull('r.effective_until')->orderBy('r.effective_from')->orderBy('r.id')->get()->all();
    }

    /** Head: {email} opens a period for the department now. Returns [id, replayed]. */
    public function add(Session $session, string $key, array $input): array
    {
        return $this->access->asHead($session, function (object $head) use ($key, $input): array {
            $email = $this->input($input);

            return $this->command($head, 'argo_recipient.add', 'department:'.$head->department_id, $key, ['department' => $head->department_id, 'email' => $email],
                function (string $now) use ($head, $email): int {
                    $database = DB::connection('mariadb');
                    if ($database->table('argo_recipients')->where('department_id', $head->department_id)->where('email_address', $email)
                        ->whereNull('effective_until')->lockForUpdate()->exists()) {
                        throw ValidationException::withMessages(['email' => [__('argo.recipients.duplicate')]]);
                    }
                    $id = (int) $database->table('argo_recipients')->insertGetId([
                        'department_id' => $head->department_id, 'email_address' => $email, 'effective_from' => $now, 'created_by_user_id' => $head->id,
                    ]);
                    $this->audit($head, 'argo_recipient.added', $id, null, $this->period($id), $now);

                    return $id;
                });
        }, true);
    }

    /** Head: ends one open period of the department now. Returns [id, replayed]; an ended period is never reopened. */
    public function end(Session $session, string $key, int $recipientId): array
    {
        return $this->access->asHead($session, function (object $head) use ($key, $recipientId): array {
            // Scope before anything else: a period of another department is simply not found.
            $row = DB::connection('mariadb')->table('argo_recipients')->where('id', $recipientId)->where('department_id', $head->department_id)
                ->lockForUpdate()->first(['id', 'effective_until']);
            if ($row === null) {
                throw new AuthorizationException(__('argo.recipients.not_found'), 404);
            }

            return $this->command($head, 'argo_recipient.end', 'argo_recipient:'.$row->id, $key, ['recipient' => (int) $row->id],
                function (string $now) use ($head, $row): int {
                    if ($row->effective_until !== null) {
                        throw ValidationException::withMessages(['recipient' => [__('argo.recipients.already_ended')]]);
                    }
                    $before = $this->period((int) $row->id);
                    DB::connection('mariadb')->table('argo_recipients')->where('id', $row->id)->update(['effective_until' => $now, 'ended_by_user_id' => $head->id]);
                    $this->audit($head, 'argo_recipient.ended', (int) $row->id, $before, $this->period((int) $row->id), $now);

                    return (int) $row->id;
                });
        }, true);
    }

    /**
     * Shared command ledger, as FinanceRoutes: only a keyed digest of the canonical payload is stored.
     *
     * @param  Closure(string): int  $apply  performs the new command at $now and returns the recipient ID
     */
    private function command(object $head, string $type, string $scope, string $key, array $payload, Closure $apply): array
    {
        if (preg_match('/\A[A-Za-z0-9-]{16,64}\z/', $key) !== 1) {
            throw ValidationException::withMessages(['idempotency_key' => [__('argo.recipients.idempotency_key')]]);
        }
        $database = DB::connection('mariadb');
        $hash = $this->digests->digest('caesar:command:'.$type.':v1', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $attempt = $database->table('command_attempts')->where('actor_user_id', $head->id)->where('command_type', $type)
            ->where('scope_key', $scope)->where('idempotency_key', $key)->lockForUpdate()->first();
        if ($attempt !== null) {
            if (! hash_equals($attempt->payload_hash, $hash)) {
                throw ValidationException::withMessages(['idempotency_key' => [__('argo.recipients.idempotency_conflict')]]);
            }
            if ($attempt->state !== 'completed' || $attempt->result_kind !== 'argo_recipient') {
                throw new RuntimeException('Argo recipient command result is inconsistent.');
            }

            return ['id' => (int) $attempt->result_id, 'replayed' => true];
        }
        $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
        $id = $apply($now);
        $database->table('command_attempts')->insert([
            'actor_user_id' => $head->id, 'command_type' => $type, 'scope_key' => $scope, 'idempotency_key' => $key, 'payload_hash' => $hash,
            'state' => 'completed', 'result_kind' => 'argo_recipient', 'result_id' => $id, 'created_at' => $now, 'completed_at' => $now,
        ]);

        return ['id' => $id, 'replayed' => false];
    }

    /** Exactly {email}: one safe ASCII address, trimmed and lowercased like the finance recipients. */
    private function input(array $input): string
    {
        $errors = [];
        foreach (array_diff(array_map('strval', array_keys($input)), ['email']) as $unknown) {
            $errors[$unknown] = [__('argo.recipients.unknown_field')];
        }
        $email = $input['email'] ?? null;
        $email = is_string($email) ? strtolower(trim($email)) : '';
        if ($email === '') {
            $errors['email'] = [__('argo.recipients.email_required')];
        } elseif (! ArgoMailboxes::safeAddress($email)) {
            $errors['email'] = [__('argo.recipients.email_invalid')];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $email;
    }

    private function rows(): Builder
    {
        return DB::connection('mariadb')->table('argo_recipients as r')
            ->leftJoin('users as c', 'c.id', '=', 'r.created_by_user_id')->leftJoin('users as e', 'e.id', '=', 'r.ended_by_user_id')
            ->select(['r.id', 'r.department_id', 'r.email_address', 'r.effective_from', 'r.effective_until',
                'c.display_name_ar as created_name_ar', 'c.display_name_en as created_name_en', 'e.display_name_ar as ended_name_ar', 'e.display_name_en as ended_name_en']);
    }

    private function period(int $id): array
    {
        $row = DB::connection('mariadb')->table('argo_recipients')->where('id', $id)->first(['email_address', 'effective_from', 'effective_until']);

        return ['email' => $row->email_address, 'effective_from' => $row->effective_from, 'effective_until' => $row->effective_until];
    }

    private function audit(object $head, string $event, int $id, ?array $before, array $after, string $now): void
    {
        DB::connection('mariadb')->table('audit_events')->insert([
            'event_type' => $event, 'actor_user_id' => $head->id, 'actor_role_id' => $head->role_id, 'actor_department_id' => $head->department_id,
            'subject_type' => 'argo_recipient', 'subject_id' => $id, 'department_id' => $head->department_id,
            'before_json' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'after_json' => json_encode($after, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), 'result' => 'success', 'occurred_at' => $now,
        ]);
    }
}
