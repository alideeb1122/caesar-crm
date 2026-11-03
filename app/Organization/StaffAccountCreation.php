<?php

namespace App\Organization;

use App\Identity\AccountCodeReservation;
use App\Identity\EligibilityHistory;
use App\Identity\OwnerSessions;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use SensitiveParameter;

final class StaffAccountCreation
{
    public function __construct(
        private readonly OwnerSessions $sessions,
        private readonly AccountCodeReservation $codes,
        private readonly StaffAccountPolicy $policy,
        private readonly EligibilityHistory $eligibility,
    ) {}

    public function listForOwner(Session $session): LengthAwarePaginator
    {
        return $this->sessions->transactionAsCurrent($session, fn (): LengthAwarePaginator => DB::connection('mariadb')->table('users')
            ->join('roles', 'roles.id', '=', 'users.current_role_id')
            ->join('departments', 'departments.id', '=', 'users.current_department_id')
            ->whereIn('roles.key', StaffAccountPolicy::ROLES)->where('roles.is_system', 1)
            ->orderByDesc('users.id')->paginate(25, [
                'users.account_code', 'users.display_name_ar', 'users.display_name_en', 'users.status',
                'roles.key as role', 'departments.name_ar as department_ar', 'departments.name_en as department_en',
            ])->withQueryString());
    }

    public function departmentsForOwner(Session $session): Collection
    {
        return $this->sessions->transactionAsCurrent($session, fn (): Collection => DB::connection('mariadb')->table('departments')
            ->orderBy('display_order')->orderBy('id')->get(['id', 'code', 'name_ar', 'name_en', 'status']));
    }

    /** @return array{account_code: string, temporary_password: string} */
    public function createForOwner(Session $session, array $input): array
    {
        $this->sessions->current($session);
        $account = $this->validatedAccount($input);
        $department = DB::connection('mariadb')->table('departments')->find($account['department_id']);
        $this->assertDepartment($department, $account['role']);
        $code = $this->codes->reserve($account['role'] === 'hr' ? 'HR' : 'CR');
        $temporaryPassword = rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
        $passwordHash = Hash::make($temporaryPassword);
        try {
            // The eligibility activation row is locked before the Owner, department and role rows (ATT5 lock contract).
            $this->sessions->transactionAsCurrentEligibilityFirst($session, function (object $owner, object $current, ?string $activatedAt) use ($account, $code, $passwordHash): void {
                $department = DB::connection('mariadb')->table('departments')->where('id', $account['department_id'])->lockForUpdate()->first();
                $this->assertDepartment($department, $account['role']);
                $this->insertWithAudit($owner, $account, $code, $passwordHash, $activatedAt);
            });
        } catch (QueryException $error) {
            if ((int) ($error->errorInfo[1] ?? 0) !== 1062 || ! str_contains($error->getMessage(), 'users_recovery_email_unique')) {
                throw $error;
            }
            throw ValidationException::withMessages(['recovery_email' => __('owner_accounts.duplicate_email')]);
        }

        return ['account_code' => $code, 'temporary_password' => $temporaryPassword];
    }

    private function validatedAccount(array $input): array
    {
        foreach (['display_name_ar', 'display_name_en', 'recovery_email'] as $field) {
            if (is_string($input[$field] ?? null)) {
                $input[$field] = preg_replace('/\A\s+|\s+\z/u', '', $input[$field]);
            }
        }
        if (is_string($input['recovery_email'] ?? null)) {
            $input['recovery_email'] = strtolower($input['recovery_email']);
        }
        $rules = [
            'display_name_ar' => ['required', 'string', 'max:160'], 'display_name_en' => ['required', 'string', 'max:160'],
            'recovery_email' => ['required', 'string', 'max:254', 'email:filter'],
            'department_id' => ['required', 'integer', 'min:1'],
            'role' => ['required', 'string', Rule::in(StaffAccountPolicy::ROLES)],
            'preferred_locale' => ['required', Rule::in(['ar', 'en'])],
        ];
        foreach (['current_role_id', 'role_id', 'current_department_id', 'account_code', 'status', 'password', 'password_hash', 'created_by_user_id', 'recovery_email_verified_at', 'must_change_password', 'previous_user_id'] as $field) {
            $rules[$field] = ['prohibited'];
        }
        $attributes = [];
        foreach (array_keys($rules) as $field) {
            $attributes[$field] = __('owner_accounts.'.$field);
        }

        return Validator::make($input, $rules, [], $attributes)->validate();
    }

    private function assertDepartment(?object $department, string $role): void
    {
        if ($department === null) {
            throw ValidationException::withMessages(['department_id' => __('owner_accounts.invalid_department')]);
        }
        $this->policy->assertCanCreate($role, $department);
    }

    private function roleId(string $key): int
    {
        $database = DB::connection('mariadb');
        $role = $database->table('roles')->where('key', $key)->lockForUpdate()->first();
        if ($role !== null) {
            if (! $role->is_system) {
                throw new RuntimeException('Staff role must be a system role.');
            }

            return (int) $role->id;
        }

        return $database->table('roles')->insertGetId([
            'key' => $key, 'name_ar' => trans('owner_accounts.'.$key, [], 'ar'), 'name_en' => trans('owner_accounts.'.$key, [], 'en'),
            'is_system' => 1, 'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
    }

    /** No read follows the audit insert: the saved handoff must not depend on one (the eligibility marker was read first). */
    private function insertWithAudit(object $owner, array $account, string $code, #[SensitiveParameter] string $passwordHash, ?string $activatedAt): void
    {
        $database = DB::connection('mariadb');
        $roleId = $this->roleId($account['role']);
        $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
        $userId = $database->table('users')->insertGetId([
            'account_code' => $code, 'display_name_ar' => $account['display_name_ar'], 'display_name_en' => $account['display_name_en'],
            'recovery_email' => $account['recovery_email'], 'password_hash' => $passwordHash, 'must_change_password' => 1,
            'temporary_password_expires_at' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 24 HOUR'),
            'current_department_id' => $account['department_id'], 'current_role_id' => $roleId,
            'preferred_locale' => $account['preferred_locale'], 'status' => 'pending_first_login', 'created_by_user_id' => $owner->id,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $auditId = (int) $database->table('audit_events')->insertGetId([
            'event_type' => 'user.created', 'actor_user_id' => $owner->id, 'actor_role_id' => $owner->current_role_id,
            'actor_department_id' => $owner->current_department_id, 'subject_type' => 'user', 'subject_id' => $userId,
            'department_id' => $account['department_id'], 'after_json' => json_encode([
                'account_code' => $code, 'role' => $account['role'], 'department_id' => (int) $account['department_id'], 'status' => 'pending_first_login',
            ], JSON_THROW_ON_ERROR), 'result' => 'success', 'occurred_at' => $now,
        ]);
        $this->eligibility->recordUser($userId, $roleId, (int) $account['department_id'], 'pending_first_login', 'account_created', $auditId, $now, $activatedAt);
    }
}
