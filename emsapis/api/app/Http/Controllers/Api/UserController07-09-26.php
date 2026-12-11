<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Auth;

class UserController extends Controller
{
    // ────────────────────────────────────────────────────────────────────────
    // HELPER: resolve department_id for a type-4 (Dept Admin) or type-5
    // (Employee) user.
    //
    // Delegates to the shared resolver so this always agrees with
    // TicketController and every other employee-facing controller on
    // what "own department" means for the ACTING user — handles
    // multi-department users via user_department_assignments'
    // is_primary flag (whichever department they're currently active
    // in), falling back to the legacy users.department_id column.
    // Previously this queried a `department_users` table directly,
    // which was a divergent/likely-stale lookup vs the is_primary-based
    // one used everywhere else.
    // ────────────────────────────────────────────────────────────────────────
    private function resolveDeptIdForDeptAdmin($authUser): ?int
    {
        return \App\Services\EmployeeDepartmentResolver::activeDepartmentId($authUser);
    }

    // Restricts a users-list query to only users who belong to $deptId
    // — either via the legacy single-value users.department_id column,
    // OR via ANY row in user_department_assignments (an employee can be
    // a MEMBER of more than one department; membership is enough here,
    // it doesn't need to be that employee's is_primary/active
    // department). Used for the Dept Admin / Employee scoping below so
    // a Dept Admin of department X sees — and can assign tickets to —
    // every employee who's a member of X, even if X isn't that
    // employee's current primary department.
    private function applyDepartmentMembershipScope($query, int $deptId): void
    {
        $query->where(function ($q) use ($deptId) {
            $q->where('users.department_id', $deptId)
                ->orWhereIn('users.id', function ($sub) use ($deptId) {
                    $sub->select('users_id')
                        ->from('user_department_assignments')
                        ->where('department_id', $deptId);
                });
        });
    }

    // Attaches a `department_ids` array (every department this user is
    // a member of, via user_department_assignments) to each row,
    // falling back to the legacy single users.department_id for users
    // with no assignment rows yet. The frontend's ticket
    // Assigned-To/Responsible-2 dropdowns use this to scope by
    // department without relying on a single "active"/primary
    // department, so a user who belongs to more than one department
    // still shows up for every Dept Admin whose department they're a
    // member of.
    private function attachDepartmentIds($users)
    {
        $ids = $users->pluck('id')->all();
        if (empty($ids)) {
            return $users;
        }

        $memberships = DB::table('user_department_assignments')
            ->whereIn('users_id', $ids)
            ->select('users_id', 'department_id')
            ->get()
            ->groupBy('users_id');

        return $users->map(function ($user) use ($memberships) {
            $rows = $memberships->get($user->id);
            $user->department_ids = $rows && $rows->isNotEmpty()
                ? $rows->pluck('department_id')->unique()->values()->all()
                : (!empty($user->department_id) ? [(int) $user->department_id] : []);
            return $user;
        });
    }

    public function listUsersByAccessAndDepartmentOrDevice(Request $request)
    {
        $authUser = Auth::user();

        if (!$authUser) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        $departmentId = $request->input('department_id');
        $deviceDep    = $request->input('device_dep');

        $query = DB::table('users')
            ->leftJoin('department', 'users.department_id', '=', 'department.id')
            ->leftJoin('devices', 'users.device_uid', '=', 'devices.device_uid')
            ->leftJoin('company as department_company', 'department.company_id', '=', 'department_company.id')
            ->leftJoin('company as device_company', 'devices.company_id', '=', 'device_company.id')
            // ✅ NEW: join user_types to resolve the role name for the User Type column
            ->leftJoin('user_types', 'users.user_types_id', '=', 'user_types.id')
            ->select([
                'users.id',
                'users.username',
                'users.serialnumber',
                'users.gender',
                'users.fingerprint_id',
                'users.user_date as date',
                'users.device_uid',
                'users.device_dep',
                'users.department_id',
                'users.company_id',
                'users.branch_id',
                'department.department_name',
                'devices.device_name',
                'users.email',
                'users.user_types_id',
                'users.alternative_mobile',
                'users.bank_name',
                'users.account_number',
                'users.ifsc_code',
                // ✅ NEW: human-readable user type name (e.g. "Employee", "Dept Admin")
                'user_types.name as user_type_name',
                DB::raw('COALESCE(department_company.name, device_company.name) as company_name'),
            ])
            ->where('users.del_fingerid', 0)
            // ✅ REMOVED: previously excluded user_types_id [1,2,3,4] (Super Admin,
            // Company Admin, Branch Admin, Dept Admin), showing ONLY Employees (type 5).
            // Now ALL user types within the resolved scope (department/company/branch)
            // are shown, so a Dept Admin sees every type of user in their department.
            ->orderBy('users.id', 'desc');

        // ── Request-level filters ──────────────────────────────────────────
        if ($departmentId) {
            $query->where('users.department_id', $departmentId);
        } elseif ($deviceDep) {
            $query->where(function ($q) use ($deviceDep) {
                $q->whereNull('users.department_id')
                    ->orWhere('users.department_id', 0);
            })->where('users.device_dep', $deviceDep);
        }

        // ── Role-based filtering ───────────────────────────────────────────
        if ($authUser->user_types_id == 1) {
            // Super Admin — sees everything

        } elseif ($authUser->user_types_id == 2) {
            // Company Admin — sees employees belonging to their companies
            $companyIds = DB::table('company_users')
                ->where('users_id', $authUser->id)
                ->pluck('company_id');

            if ($companyIds->isEmpty()) {
                return response()->json([
                    'data'    => [],
                    'message' => 'No companies assigned to this user.'
                ]);
            }

            $query->where(function ($q) use ($companyIds) {
                $q->whereIn('department.company_id', $companyIds)
                    ->orWhereIn('devices.company_id', $companyIds);
            });

        } elseif ($authUser->user_types_id == 3) {
            // Branch Admin — sees employees belonging to their branches
            $branchIds = DB::table('branch_user')
                ->where('users_id', $authUser->id)
                ->pluck('branch_id');

            if ($branchIds->isEmpty()) {
                return response()->json(['data' => []]);
            }

            $query->where(function ($q) use ($branchIds) {
                $q->whereIn('department.branch_id', $branchIds)
                    ->orWhereIn('devices.branch_id', $branchIds);
            });

        } elseif ($authUser->user_types_id == 4) {
            // Dept Admin — sees every user who's a MEMBER of their own
            // department (user_department_assignments), not just those
            // whose legacy single-value department_id happens to match.
            // An employee can belong to more than one department (see
            // applyDepartmentMembershipScope()) and should show up for
            // EVERY Dept Admin whose department they belong to,
            // regardless of which one is currently their primary.
            $deptId = $this->resolveDeptIdForDeptAdmin($authUser);

            if (!$deptId) {
                return response()->json([
                    'data'    => [],
                    'message' => 'Could not determine department for this user.'
                ]);
            }

            $this->applyDepartmentMembershipScope($query, $deptId);

        } elseif ($authUser->user_types_id == 5) {
            // ✅ Employee — sees only users who are members of their own
            // department(s), so ticket "Responsible"/"Assigned To"
            // dropdowns are populated instead of hitting the "Invalid
            // user role" fallback below. Same membership-based scoping
            // as Dept Admin above.
            $deptId = $this->resolveDeptIdForDeptAdmin($authUser);

            if (!$deptId) {
                return response()->json([
                    'data'    => [],
                    'message' => 'Could not determine department for this user.'
                ]);
            }

            $this->applyDepartmentMembershipScope($query, $deptId);

        } else {
            return response()->json(['message' => 'Invalid user role.'], 403);
        }

        $users = $query->get()->map(function ($user) {
            $user->fingerprint_status = $user->fingerprint_id ? 'Added' : 'Not Added';
            // ✅ Fallback in case user_types_id is null/unmatched, so the
            // frontend always has something sensible to display.
            if (empty($user->user_type_name)) {
                $user->user_type_name = 'Employee';
            }
            return $user;
        });

        // ✅ NEW: attach `department_ids` (full multi-department
        // membership list) to every row so the frontend can scope
        // dropdowns correctly for users who belong to more than one
        // department, instead of relying on the single legacy
        // department_id / whichever is currently primary.
        $users = $this->attachDepartmentIds($users);

        return response()->json(['data' => $users]);
    }

    public function companyAdmins()
    {
        $authUser = Auth::user();
        if (!$authUser || $authUser->user_types_id != 1) {
            return response()->json([
                'message' => 'Unauthorized. Only Super Admin can view company admins.'
            ], 403);
        }

        $companyAdmins = DB::table('users')
            ->select([
                'id', 'username', 'email', 'serialnumber',
                'fingerprint_id', 'device_uid', 'device_dep', 'user_types_id',
            ])
            ->where('user_types_id', 2)
            ->get();

        return response()->json(['data' => $companyAdmins]);
    }

    public function branchAdmins()
    {
        $authUser = Auth::user();
        if (!$authUser || !in_array($authUser->user_types_id, [1, 2])) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $branchAdmins = DB::table('users')
            ->select(['id', 'username', 'email', 'user_types_id'])
            ->where('user_types_id', 3)
            ->get();

        return response()->json(['data' => $branchAdmins]);
    }
}