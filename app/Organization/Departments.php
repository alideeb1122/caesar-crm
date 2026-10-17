<?php

namespace App\Organization;

use App\Identity\OwnerSessions;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class Departments
{
    public function __construct(private readonly OwnerSessions $sessions) {}

    public function listForOwner(Session $session): LengthAwarePaginator
    {
        return $this->sessions->transactionAsCurrent($session, fn (): LengthAwarePaginator => DB::connection('mariadb')
            ->table('departments')->orderBy('display_order')->orderBy('id')->paginate(25)->withQueryString());
    }

    public function createForOwner(Session $session, array $input): int
    {
        $this->sessions->current($session);
        $department = $this->validatedDepartment($input);

        try {
            return $this->sessions->transactionAsCurrent($session, fn (object $owner): int => $this->insertWithAudit($owner, $department));
        } catch (QueryException $error) {
            if ((int) ($error->errorInfo[1] ?? 0) !== 1062 || ! str_contains($error->getMessage(), 'departments_code_unique')) {
                throw $error;
            }
            throw ValidationException::withMessages(['code' => __('owner_departments.duplicate')]);
        }
    }

    public function activateForOwner(Session $session, int $id, array $input): void
    {
        $this->sessions->current($session);
        $reason = Validator::make($input, ['reason' => ['required', 'string', 'max:1000']], [], [
            'reason' => __('owner_departments.reason'),
        ])->validate()['reason'];
        $reason = preg_replace('/\A\s+|\s+\z/u', '', $reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => __('owner_departments.reason_required')]);
        }
        $this->sessions->transactionAsCurrent($session, function (object $owner) use ($id, $reason): void {
            $database = DB::connection('mariadb');
            $department = $database->table('departments')->where('id', $id)->lockForUpdate()->first();
            if ($department === null || $department->status !== 'inactive') {
                throw ValidationException::withMessages(['department' => __('owner_departments.activation_unavailable')]);
            }
            $leaders = $database->table('users')->where('current_department_id', $id)->where('status', 'active')
                ->where('must_change_password', 0)->whereNotNull('password_changed_at')->whereNotNull('password_hash')
                ->whereNotNull('recovery_email')->whereNotNull('recovery_email_verified_at')
                ->whereExists(fn ($query) => $query->selectRaw('1')->from('roles')
                    ->whereColumn('roles.id', 'users.current_role_id')->where('roles.is_system', 1)
                    ->where('roles.key', $department->code === 'HR' ? 'hr' : 'department_head'))
                ->orderBy('id')->lockForUpdate()->get(['id']);
            if ($leaders->isEmpty()) {
                throw ValidationException::withMessages(['department' => __('owner_departments.leader_required')]);
            }
            $database->table('departments')->where('id', $id)->update([
                'status' => 'active', 'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
            ]);
            $database->table('audit_events')->insert([
                'event_type' => 'department.activated', 'actor_user_id' => $owner->id,
                'actor_role_id' => $owner->current_role_id, 'actor_department_id' => $owner->current_department_id,
                'subject_type' => 'department', 'subject_id' => $id, 'department_id' => $id, 'reason' => $reason,
                'before_json' => '{"status":"inactive"}', 'after_json' => '{"status":"active"}',
                'result' => 'success', 'occurred_at' => DB::raw('UTC_TIMESTAMP(6)'),
            ]);
        });
    }

    private function validatedDepartment(array $input): array
    {
        $attributes = [];
        foreach (['code', 'name_ar', 'name_en', 'display_order'] as $field) {
            $attributes[$field] = __('owner_departments.'.$field);
        }
        $department = Validator::make($input, [
            'code' => ['required', 'string', 'max:40', 'regex:/\A[A-Z0-9_]+\z/D'],
            'name_ar' => ['required', 'string', 'max:120'],
            'name_en' => ['required', 'string', 'max:120'],
            'display_order' => ['required', 'integer', 'between:0,65535'],
        ], ['code.regex' => __('owner_departments.code_help')], $attributes)->validate();
        foreach (['name_ar', 'name_en'] as $field) {
            $department[$field] = preg_replace('/\A\s+|\s+\z/u', '', $department[$field]);
            if ($department[$field] === '') {
                throw ValidationException::withMessages([$field => __('validation.required', ['attribute' => $attributes[$field]])]);
            }
        }

        $department['display_order'] = (int) $department['display_order'];

        return $department;
    }

    private function insertWithAudit(object $owner, array $department): int
    {
        $database = DB::connection('mariadb');
        $id = $database->table('departments')->insertGetId([
            ...$department, 'status' => 'inactive',
            'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
        $database->table('audit_events')->insert([
            'event_type' => 'department.created', 'actor_user_id' => $owner->id,
            'actor_role_id' => $owner->current_role_id, 'actor_department_id' => $owner->current_department_id,
            'subject_type' => 'department', 'subject_id' => $id, 'department_id' => $id,
            'after_json' => json_encode([...$department, 'status' => 'inactive'], JSON_THROW_ON_ERROR),
            'result' => 'success', 'occurred_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);

        return $id;
    }
}
