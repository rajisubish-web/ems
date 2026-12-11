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
    // (Employee) user. Delegates to the shared resolver so this always
    // agrees with TicketController and every other employee-facing
    // controller on what "own department" means for the ACTING user.
    // ────────────────────────────────────────────────────────────────────────
    private function resolveDeptIdForDeptAdmin($authUser): ?int
    {
        return \App\Services\EmployeeDepartmentResolver::activeDepartmentId($authUser);
    }

    // Resolves EVERY department the acting user belongs to — via
    // user_department_assignments — not just their currently-active one.
    private function resolveAllDeptIdsForUser($authUser): array
    {
        $ids = DB::table('user_department_assignments')
            ->where('users_id', $authUser->id)
            ->pluck('department_id')
            ->all();

        if (empty($ids) && !empty($authUser->department_id)) {
            $ids = [(int) $authUser->department_id];
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    // Restricts a users-list query to only users who belong to ANY of the
    // given $deptIds — either via the legacy users.department_id column,
    // OR via ANY row in user_department_assignments.
    private function applyDepartmentMembershipScope($query, array $deptIds): void
    {
        if (empty($deptIds)) {
            return;
        }

        $query->where(function ($q) use ($deptIds) {
            $q->whereIn('users.department_id', $deptIds)
                ->orWhereIn('users.id', function ($sub) use ($deptIds) {
                    $sub->select('users_id')
                        ->from('user_department_assignments')
                        ->whereIn('department_id', $deptIds);
                });
        });
    }

    // Attaches a `department_ids` array (every department this user is
    // a member of) to each row.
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
                'user_types.name as user_type_name',
                DB::raw('COALESCE(department_company.name, device_company.name) as company_name'),
            ])
            ->where('users.del_fingerid', 0)
            ->orderBy('users.id', 'desc');

        // ── Request-level filters ──────────────────────────────────────────
        if ($departmentId) {
            // Membership via legacy column OR user_department_assignments
            $query->where(function ($q) use ($departmentId) {
                $q->where('users.department_id', $departmentId)
                    ->orWhereIn('users.id', function ($sub) use ($departmentId) {
                        $sub->select('users_id')
                            ->from('user_department_assignments')
                            ->where('department_id', $departmentId);
                    });
            });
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
            $companyIds = DB::table('company_users')
                ->where('users_id', $authUser->id)
                ->pluck('company_id');

            if ($companyIds->isEmpty()) {
                return response()->json([
                    'data'    => [],
                    'message' => 'No companies assigned to this user.'
                ]);
            }

            $deptIdsInCompany = DB::table('department')
                ->whereIn('company_id', $companyIds)
                ->pluck('id');

            $query->where(function ($q) use ($companyIds, $deptIdsInCompany) {
                $q->whereIn('department.company_id', $companyIds)
                    ->orWhereIn('devices.company_id', $companyIds)
                    ->orWhereIn('users.id', function ($sub) use ($deptIdsInCompany) {
                        $sub->select('users_id')
                            ->from('user_department_assignments')
                            ->whereIn('department_id', $deptIdsInCompany);
                    });
            });

        } elseif ($authUser->user_types_id == 3) {
            $branchIds = DB::table('branch_user')
                ->where('users_id', $authUser->id)
                ->pluck('branch_id');

            if ($branchIds->isEmpty()) {
                return response()->json(['data' => []]);
            }

            $deptIdsInBranch = DB::table('department')
                ->whereIn('branch_id', $branchIds)
                ->pluck('id');

            $query->where(function ($q) use ($branchIds, $deptIdsInBranch) {
                $q->whereIn('department.branch_id', $branchIds)
                    ->orWhereIn('devices.branch_id', $branchIds)
                    ->orWhereIn('users.id', function ($sub) use ($deptIdsInBranch) {
                        $sub->select('users_id')
                            ->from('user_department_assignments')
                            ->whereIn('department_id', $deptIdsInBranch);
                    });
            });

        } elseif ($authUser->user_types_id == 4) {
            // Dept Admin — only members of the CURRENTLY ACTIVE department
            $activeDeptId = \App\Services\EmployeeDepartmentResolver::activeDepartmentId($authUser);
            $deptIds = $activeDeptId ? [(int) $activeDeptId] : [];

            if (empty($deptIds)) {
                return response()->json([
                    'data'    => [],
                    'message' => 'Could not determine department for this user.'
                ]);
            }

            // Dept Admin can open ANY department they belong to (clicked on
            // the Departments page); otherwise only the active department.
            if ($departmentId) {
                $myDeptIds = $this->resolveAllDeptIdsForUser($authUser);
                if (in_array((int) $departmentId, $myDeptIds, true)) {
                    $deptIds = [(int) $departmentId];
                }
            }

            $this->applyDepartmentMembershipScope($query, $deptIds);

        } elseif ($authUser->user_types_id == 5) {
            // Employee — same active-department scoping as Dept Admin
            $activeDeptId = \App\Services\EmployeeDepartmentResolver::activeDepartmentId($authUser);
            $deptIds = $activeDeptId ? [(int) $activeDeptId] : [];

            if (empty($deptIds)) {
                return response()->json([
                    'data'    => [],
                    'message' => 'Could not determine department for this user.'
                ]);
            }

            $this->applyDepartmentMembershipScope($query, $deptIds);

        } else {
            return response()->json(['message' => 'Invalid user role.'], 403);
        }

        $users = $query->get()->map(function ($user) {
            $user->fingerprint_status = $user->fingerprint_id ? 'Added' : 'Not Added';
            if (empty($user->user_type_name)) {
                $user->user_type_name = 'Employee';
            }
            return $user;
        });

        $users = $this->attachDepartmentIds($users);

        return response()->json(['data' => $users]);
    }

    // ────────────────────────────────────────────────────────────────────────
    // NEW: GET /api/active-department
    // Current ACTIVE department of the logged-in user (after
    // /switch-department). Used by the Add Employee page so it never
    // relies on stale localStorage.
    // ────────────────────────────────────────────────────────────────────────
    public function activeDepartment()
    {
        $authUser = Auth::user();
        if (!$authUser) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        $deptId = \App\Services\EmployeeDepartmentResolver::activeDepartmentId($authUser);
        if (!$deptId) {
            return response()->json(['data' => null]);
        }

        $dept = DB::table('department')->where('id', $deptId)->first();
        if (!$dept) {
            return response()->json(['data' => null]);
        }

        return response()->json(['data' => [
            'id'              => $dept->id,
            'department_name' => $dept->department_name,
            'branch_id'       => $dept->branch_id,
            'company_id'      => $dept->company_id,
        ]]);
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