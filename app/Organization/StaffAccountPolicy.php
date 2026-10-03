<?php

namespace App\Organization;

use Illuminate\Validation\ValidationException;

final class StaffAccountPolicy
{
    public const ROLES = ['employee', 'department_head', 'hr'];

    public function assertCanCreate(string $role, object $department): void
    {
        if (! in_array($role, self::ROLES, true)
            || ($role === 'hr' && $department->code !== 'HR')
            || ($role === 'department_head' && $department->code === 'HR')) {
            throw ValidationException::withMessages(['role' => __('owner_accounts.invalid_role')]);
        }
        if ($department->status !== 'active' && $role === 'employee') {
            throw ValidationException::withMessages(['department_id' => __('owner_accounts.inactive_department')]);
        }
    }
}
