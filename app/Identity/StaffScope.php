<?php

namespace App\Identity;

use Illuminate\Database\Query\Builder;

/** Fixed staff roles. Inactive departments admit prepared leaders only, never employees. */
final class StaffScope
{
    public function apply(Builder $users): Builder
    {
        return $users->whereExists(fn (Builder $query) => $query->selectRaw('1')->from('roles')
            ->join('departments', 'departments.id', '=', 'users.current_department_id')
            ->whereColumn('roles.id', 'users.current_role_id')->where('roles.is_system', 1)
            ->where(fn (Builder $role) => $role
                ->where(fn (Builder $employee) => $employee->where('roles.key', 'employee')->where('departments.status', 'active'))
                ->orWhere(fn (Builder $head) => $head->where('roles.key', 'department_head')->where('departments.code', '!=', 'HR'))
                ->orWhere(fn (Builder $hr) => $hr->where('roles.key', 'hr')->where('departments.code', 'HR'))));
    }
}
