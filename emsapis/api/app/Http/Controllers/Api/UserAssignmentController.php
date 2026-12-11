<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Auth;


class UserAssignmentController extends Controller
{
    /**
     * GET /api/check-email?email=someone@example.com
     *
     * Returns whether a user with this email already exists, and — if so —
     * that user's basic info plus every department/branch they are
     * currently assigned to (their "primary" row from `users` table itself
     * counts as one assignment too).
     */
    public function checkEmailExists(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'exists'  => false,
                'message' => $validator->errors()->first(),
            ], 422);
        }

        $email = trim($request->query('email'));

        $user = DB::table('users')
            ->where('email', $email)
            ->select([
                'id', 'username', 'email', 'gender', 'user_types_id',
                'department_id', 'company_id', 'branch_id',
                'alternative_mobile', 'bank_name', 'account_number', 'ifsc_code',
            ])
            ->first();

        if (!$user) {
            return response()->json(['exists' => false]);
        }

        // Primary department (straight from users table)
        $primaryDept = null;
        if ($user->department_id) {
            $primaryDept = DB::table('department')
                ->where('id', $user->department_id)
                ->select('id as department_id', 'department_name', 'branch_id', 'company_id')
                ->first();
        }

        // Extra departments (from the assignments table)
        $extraAssignments = DB::table('user_department_assignments')
            ->where('users_id', $user->id)
            ->select('company_id', 'branch_id', 'department_id', 'department_name', 'user_types_id')
            ->get();

        $allAssignments = collect();
        if ($primaryDept) {
            $allAssignments->push([
                'company_id'      => $primaryDept->company_id,
                'branch_id'       => $primaryDept->branch_id,
                'department_id'   => $primaryDept->department_id,
                'department_name' => $primaryDept->department_name,
                'user_types_id'   => $user->user_types_id,
                'is_primary'      => true,
            ]);
        }
        foreach ($extraAssignments as $a) {
            $allAssignments->push([
                'company_id'      => $a->company_id,
                'branch_id'       => $a->branch_id,
                'department_id'   => $a->department_id,
                'department_name' => $a->department_name,
                'user_types_id'   => $a->user_types_id,
                'is_primary'      => false,
            ]);
        }

        return response()->json([
            'exists'      => true,
            'user'        => $user,
            'assignments' => $allAssignments->values(),
        ]);
    }

    /**
     * POST /api/employee-assignments
     * Body: {
     *   existing_user_id, company_id, branch_id, department_id,
     *   department_name, user_types_id
     * }
     *
     * Adds an EXISTING employee to a new department/branch without
     * creating a duplicate `users` row. Blocks duplicate assignment to
     * the exact same department+branch.
     */
    public function storeAssignment(Request $request)
    {
        $authUser = Auth::user();
        if (!$authUser) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        // Dept Admin: never trust client-sent department/branch/company.
        // Always force the admin's CURRENTLY ACTIVE department
        // (the one chosen via /switch-department).
        if ($authUser->user_types_id == 4) {
            $activeDeptId = \App\Services\EmployeeDepartmentResolver::activeDepartmentId($authUser);
            if (!$activeDeptId) {
                return response()->json(['message' => 'Could not determine your active department.'], 422);
            }
            $activeDept = DB::table('department')->where('id', $activeDeptId)->first();
            if (!$activeDept) {
                return response()->json(['message' => 'Active department not found.'], 422);
            }
            $request->merge([
                'department_id'   => $activeDept->id,
                'department_name' => $activeDept->department_name,
                'branch_id'       => $activeDept->branch_id,
                'company_id'      => $activeDept->company_id,
            ]);
        }

        $validator = Validator::make($request->all(), [
            'existing_user_id' => 'required|integer|exists:users,id',
            'branch_id'        => 'required|integer|exists:branch,id',
            'department_id'    => 'nullable|integer|exists:department,id',
            'department_name'  => 'required|string',
            'user_types_id'    => 'required|integer|exists:user_types,id',
            'company_id'       => 'nullable|integer|exists:company,id',
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 422);
        }

        $existingUserId = $request->input('existing_user_id');
        $branchId       = $request->input('branch_id');
        $companyId      = $request->input('company_id');
        $departmentName = $request->input('department_name');
        $userTypesId    = $request->input('user_types_id');

        // Dept Admin cannot assign Super/Company/Branch Admin roles
        if ($authUser->user_types_id == 4 && in_array((int) $userTypesId, [1, 2, 3], true)) {
            return response()->json(['message' => 'You are not allowed to assign this user type.'], 403);
        }

        // Resolve department by ID (reliable). Fall back to name + branch
        // only for old clients that don't send department_id yet.
        $departmentQuery = DB::table('department')->where('branch_id', $branchId);
        if ($request->filled('department_id')) {
            $departmentQuery->where('id', $request->input('department_id'));
        } else {
            $departmentQuery->where('department_name', $departmentName);
        }
        $department = $departmentQuery->select('id', 'company_id', 'department_name')->first();

        if (!$department) {
            return response()->json(['message' => 'Selected department was not found for this branch.'], 422);
        }

        $departmentId   = $department->id;
        $departmentName = $department->department_name;
        if (!$companyId) {
            $companyId = $department->company_id;
        }

        // Prevent duplicate: same user already primary in this exact dept/branch
        $isAlreadyPrimary = DB::table('users')
            ->where('id', $existingUserId)
            ->where('department_id', $departmentId)
            ->where('branch_id', $branchId)
            ->exists();

        if ($isAlreadyPrimary) {
            return response()->json(['message' => 'This employee is already registered in this department.'], 422);
        }

        // Prevent duplicate: already has this assignment row
        $alreadyAssigned = DB::table('user_department_assignments')
            ->where('users_id', $existingUserId)
            ->where('department_id', $departmentId)
            ->where('branch_id', $branchId)
            ->exists();

        if ($alreadyAssigned) {
            return response()->json(['message' => 'This employee is already added to this department.'], 422);
        }

        $assignmentId = DB::table('user_department_assignments')->insertGetId([
            'users_id'        => $existingUserId,
            'company_id'      => $companyId,
            'branch_id'       => $branchId,
            'department_id'   => $departmentId,
            'department_name' => $departmentName,
            'user_types_id'   => $userTypesId,
            'is_primary'      => 0,
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        $user = DB::table('users')->where('id', $existingUserId)->first();

        return response()->json([
            'message'       => 'Employee added to new department successfully.',
            'assignment_id' => $assignmentId,
            'user'          => $user,
        ]);
    }

    /**
     * GET /api/employee-assignments/{userId}
     * Lists every department/branch a given employee is attached to
     * (primary + all extra assignments). Handy for the Employees list
     * page to show "3 departments" etc.
     */
    public function listAssignments($userId)
    {
        $user = DB::table('users')->where('id', $userId)->first();
        if (!$user) {
            return response()->json(['message' => 'User not found.'], 404);
        }

        $assignments = DB::table('user_department_assignments')
            ->where('users_id', $userId)
            ->select('id', 'company_id', 'branch_id', 'department_id', 'department_name', 'user_types_id', 'is_primary', 'created_at')
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'user'        => $user,
            'assignments' => $assignments,
        ]);
    }

    /**
     * DELETE /api/employee-assignments/{id}
     * Removes one extra department assignment (does not touch the
     * user's primary record in `users`).
     */
    public function destroyAssignment($id)
    {
        $deleted = DB::table('user_department_assignments')->where('id', $id)->delete();

        if (!$deleted) {
            return response()->json(['message' => 'Assignment not found.'], 404);
        }

        return response()->json(['message' => 'Assignment removed.']);
    }
}