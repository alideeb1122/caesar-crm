<?php

namespace App\Finance;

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
 * Effective-dated finance recipient settings (D-087, VISA_WORKFLOW_SPEC 259). Settings only: nothing here creates a
 * finance notification, snapshot, outbox row or mail. A change takes effect at the database's current UTC time and never
 * rewrites an earlier period; changing an address means ending its period and adding a new one.
 * Every command: fresh head/department check with the department row locked -> scoped lookup -> command ledger (same key
 * and payload replays, a different payload is refused) -> validation -> write -> audit, all in one transaction.
 */
final class FinanceRoutes
{
    /** Server-side finance event kinds (D-164); addresses are kept per kind. */
    public const EVENTS = ['request', 'approved_change', 'administrative_correction', 'void'];

    public const PER_PAGE = [10, 25, 50, 100];

    public function __construct(private readonly FinanceRouteAccess $access, private readonly UserSessionRows $digests) {}

    /** The head's department and its open addresses per event kind, in a fixed event order. */
    public function current(Session $session): array
    {
        return $this->access->asHead($session, false, function (object $user, object $department): array {
            $open = array_fill_keys(self::EVENTS, []);
            foreach ($this->rows()->where('r.department_id', $department->id)->whereNull('r.effective_until')
                ->orderBy('r.effective_from')->orderBy('r.id')->get() as $row) {
                $open[$row->event_type][] = $row;
            }

            return $open;
        });
    }

    /** Every period of the head's department, newest first (D-094 page sizes). */
    public function history(Session $session, int $perPage): LengthAwarePaginator
    {
        $perPage = in_array($perPage, self::PER_PAGE, true) ? $perPage : 25;

        return $this->access->asHead($session, false, fn (object $user, object $department): LengthAwarePaginator => $this->rows()
            ->where('r.department_id', $department->id)->orderByDesc('r.effective_from')->orderByDesc('r.id')->paginate($perPage));
    }

    /** Owner read-only view of every department's periods, newest first. */
    public function forOwner(Session $session, int $perPage): LengthAwarePaginator
    {
        $perPage = in_array($perPage, self::PER_PAGE, true) ? $perPage : 25;

        return $this->access->asOwner($session, fn (): LengthAwarePaginator => $this->rows()
            ->join('departments as d', 'd.id', '=', 'r.department_id')->addSelect(['d.name_ar as department_name_ar', 'd.name_en as department_name_en'])
            ->orderByDesc('r.effective_from')->orderByDesc('r.id')->paginate($perPage));
    }

    /** Head: {event_type, email} opens a period for this department now. Returns [id, replayed]. */
    public function add(Session $session, string $key, array $input): array
    {
        return $this->access->asHead($session, true, function (object $user, object $department) use ($key, $input): array {
            $values = $this->input($input);

            return $this->command($user, 'finance_route.add', 'department:'.$department->id, $key, ['department' => (int) $department->id] + $values,
                function (string $now) use ($user, $department, $values): int {
                    $database = DB::connection('mariadb');
                    $duplicate = $database->table('finance_routes')->where('department_id', $department->id)->where('event_type', $values['event_type'])
                        ->where('email_address', $values['email'])->whereNull('effective_until')->lockForUpdate()->exists();
                    if ($duplicate) {
                        throw ValidationException::withMessages(['email' => [__('finance_recipients.duplicate')]]);
                    }
                    $id = (int) $database->table('finance_routes')->insertGetId([
                        'department_id' => $department->id, 'event_type' => $values['event_type'], 'email_address' => $values['email'],
                        'effective_from' => $now, 'created_by_user_id' => $user->id,
                    ]);
                    $this->audit($user, $department, 'finance_route.added', $id, null, $this->period($id), $now);

                    return $id;
                });
        });
    }

    /** Head: ends one open period of this department now. Returns [id, replayed]; an ended period is never reopened. */
    public function end(Session $session, string $key, int $routeId): array
    {
        return $this->access->asHead($session, true, function (object $user, object $department) use ($key, $routeId): array {
            // Scope before anything private: a period of another department is simply not found.
            $route = DB::connection('mariadb')->table('finance_routes')->where('id', $routeId)->where('department_id', $department->id)
                ->lockForUpdate()->first(['id', 'effective_until']);
            if ($route === null) {
                throw new AuthorizationException(__('finance_recipients.not_found'), 404);
            }

            return $this->command($user, 'finance_route.end', 'finance_route:'.$route->id, $key, ['route' => (int) $route->id],
                function (string $now) use ($user, $department, $route): int {
                    if ($route->effective_until !== null) {
                        throw ValidationException::withMessages(['route' => [__('finance_recipients.already_ended')]]);
                    }
                    $before = $this->period((int) $route->id);
                    DB::connection('mariadb')->table('finance_routes')->where('id', $route->id)
                        ->update(['effective_until' => $now, 'ended_by_user_id' => $user->id]);
                    $this->audit($user, $department, 'finance_route.ended', (int) $route->id, $before, $this->period((int) $route->id), $now);

                    return (int) $route->id;
                });
        });
    }

    /**
     * Shared command ledger: only a keyed digest of the canonical payload is stored. A completed same-key command is
     * replayed when the payload matches (even after the period has ended) and refused otherwise.
     *
     * @param  Closure(string): int  $apply  performs the new command at $now and returns the route ID
     */
    private function command(object $user, string $type, string $scope, string $key, array $payload, Closure $apply): array
    {
        if (preg_match('/\A[A-Za-z0-9-]{16,64}\z/', $key) !== 1) {
            throw ValidationException::withMessages(['idempotency_key' => [__('finance_recipients.idempotency_key')]]);
        }
        $database = DB::connection('mariadb');
        $hash = $this->digests->digest('caesar:command:'.$type.':v1', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $attempt = $database->table('command_attempts')->where('actor_user_id', $user->id)->where('command_type', $type)
            ->where('scope_key', $scope)->where('idempotency_key', $key)->lockForUpdate()->first();
        if ($attempt !== null) {
            if (! hash_equals($attempt->payload_hash, $hash)) {
                throw ValidationException::withMessages(['idempotency_key' => [__('finance_recipients.idempotency_conflict')]]);
            }
            if ($attempt->state !== 'completed' || $attempt->result_kind !== 'finance_route') {
                throw new RuntimeException('Finance route command result is inconsistent.');
            }

            return ['id' => (int) $attempt->result_id, 'replayed' => true];
        }
        $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
        $id = $apply($now);
        $database->table('command_attempts')->insert([
            'actor_user_id' => $user->id, 'command_type' => $type, 'scope_key' => $scope, 'idempotency_key' => $key, 'payload_hash' => $hash,
            'state' => 'completed', 'result_kind' => 'finance_route', 'result_id' => $id, 'created_at' => $now, 'completed_at' => $now,
        ]);

        return ['id' => $id, 'replayed' => false];
    }

    /** Exactly {event_type, email}: a known event kind and one safe ASCII address, trimmed and lowercased like recovery emails. */
    private function input(array $input): array
    {
        $errors = [];
        foreach (array_diff(array_map('strval', array_keys($input)), ['event_type', 'email']) as $unknown) {
            $errors[$unknown] = [__('finance_recipients.unknown_field')];
        }
        $event = $input['event_type'] ?? null;
        if (! is_string($event) || ! in_array($event, self::EVENTS, true)) {
            $errors['event_type'] = [__('finance_recipients.event_invalid')];
        }
        $email = $input['email'] ?? null;
        $email = is_string($email) ? strtolower(trim($email)) : '';
        if ($email === '') {
            $errors['email'] = [__('finance_recipients.email_required')];
        } elseif (strlen($email) > 254 || preg_match('/[^\x21-\x7e]/', $email) === 1 || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            // Printable ASCII only: no spaces, line breaks or other characters that could reach a mail header.
            $errors['email'] = [__('finance_recipients.email_invalid')];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return ['event_type' => $event, 'email' => $email];
    }

    /** Period rows with the names of who opened and who ended them. */
    private function rows(): Builder
    {
        return DB::connection('mariadb')->table('finance_routes as r')
            ->leftJoin('users as c', 'c.id', '=', 'r.created_by_user_id')->leftJoin('users as e', 'e.id', '=', 'r.ended_by_user_id')
            ->select(['r.id', 'r.department_id', 'r.event_type', 'r.email_address', 'r.effective_from', 'r.effective_until',
                'c.display_name_ar as created_name_ar', 'c.display_name_en as created_name_en', 'e.display_name_ar as ended_name_ar', 'e.display_name_en as ended_name_en']);
    }

    /** The audited period values: event kind, address and the period bounds. */
    private function period(int $id): array
    {
        $row = DB::connection('mariadb')->table('finance_routes')->where('id', $id)->first(['event_type', 'email_address', 'effective_from', 'effective_until']);

        return ['event_type' => $row->event_type, 'email' => $row->email_address, 'effective_from' => $row->effective_from, 'effective_until' => $row->effective_until];
    }

    private function audit(object $user, object $department, string $event, int $routeId, ?array $before, array $after, string $now): void
    {
        DB::connection('mariadb')->table('audit_events')->insert([
            'event_type' => $event, 'actor_user_id' => $user->id, 'actor_role_id' => $user->current_role_id,
            'actor_department_id' => $user->current_department_id, 'subject_type' => 'finance_route', 'subject_id' => $routeId,
            'department_id' => $department->id,
            'before_json' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'after_json' => json_encode($after, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'result' => 'success', 'occurred_at' => $now,
        ]);
    }
}
