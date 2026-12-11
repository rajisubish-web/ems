<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Single source of truth for "which department is this employee
 * currently active in". Both auth (login/switch) and every
 * employee-facing controller (attendance, tickets, holidays, etc.)
 * must go through this instead of reading users.department_id
 * directly, since that legacy column can go stale after a switch.
 */
class EmployeeDepartmentResolver
{
    public static function activeDepartmentId($user): ?int
    {
        $active = DB::table('user_department_assignments')
            ->where('users_id', $user->id)
            ->where('is_primary', 1)
            ->value('department_id');

        return $active ? (int) $active : ($user->department_id ? (int) $user->department_id : null);
    }
}