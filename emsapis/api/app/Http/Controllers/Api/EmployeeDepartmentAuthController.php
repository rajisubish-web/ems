<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Password;


class EmployeeDepartmentAuthController extends Controller
{
    // ✅ user_types_id values allowed to have MULTIPLE department
    // assignments (via user_department_assignments) and therefore allowed
    // to call /my-departments + /switch-department.
    // 4 = Department Admin, 5 = Employee.
    private const MULTI_DEPT_USER_TYPES = [4, 5];

    private function buildExtraData(User $user): array
    {
        $extraData = [];

        $extraData['device_uid'] = $user->device_uid ?? null;

        // Company Admin → company_id + company_name
        if ($user->user_types_id == 2) {
            $company = DB::table('company_users')
                ->join('company', 'company.id', '=', 'company_users.company_id')
                ->where('company_users.users_id', $user->id)
                ->select('company.id as company_id', 'company.name')
                ->first();

            if ($company) {
                $extraData['company_id']   = $company->company_id;
                $extraData['company_name'] = $company->name;
            } else {
                $extraData['company_id']   = $user->company_id ?? null;
                $extraData['company_name'] = null;
            }
        }

        // Branch Admin → branch_id
        if ($user->user_types_id == 3) {
            $extraData['branch_id'] = $user->branch_id ?? null;
        }

        // Department Admin → department_id/name + MULTI-DEPARTMENT support
        // (same as Employee below, since a Dept Admin can belong to more
        // than one department via user_department_assignments).
        if ($user->user_types_id == 4) {
            $assignments = $this->departmentsForEmployee($user);

            $active = $assignments->firstWhere('is_primary', true);
            if (!$active && $assignments->isNotEmpty()) {
                $active = $assignments->first();
                DB::table('user_department_assignments')
                    ->where('users_id', $user->id)
                    ->where('department_id', $active['department_id'])
                    ->update(['is_primary' => 1]);
            }

            $extraData['department_id']   = $active['department_id'] ?? ($user->department_id ?? null);
            $extraData['department_name'] = $active['department_name'] ?? null;
            $extraData['company_id']      = $active['company_id'] ?? ($user->company_id ?? null);
            $extraData['branch_id']       = $active['branch_id'] ?? ($user->branch_id ?? null);
            $extraData['departments']     = $assignments->values();

            // Fallback: if no assignments/legacy department row was
            // resolvable at all, still surface the raw department_name.
            if (empty($extraData['department_name']) && $user->department_id) {
                $dept = DB::table('department')
                    ->where('id', $user->department_id)
                    ->select('department_name')
                    ->first();
                $extraData['department_name'] = $dept->department_name ?? null;
            }
        }

        // Employee → fingerprint_id + MULTI-DEPARTMENT support.
        if ($user->user_types_id == 5) {
            $extraData['fingerprint_id'] = $user->fingerprint_id ?? null;

            $assignments = $this->departmentsForEmployee($user);

            // The active/default department is simply whichever row has
            // is_primary = 1. If none is flagged (shouldn't normally
            // happen once at least one row exists) fall back to the
            // first row and promote it, so there's always exactly one
            // primary going forward.
            $active = $assignments->firstWhere('is_primary', true);
            if (!$active && $assignments->isNotEmpty()) {
                $active = $assignments->first();
                DB::table('user_department_assignments')
                    ->where('users_id', $user->id)
                    ->where('department_id', $active['department_id'])
                    ->update(['is_primary' => 1]);
            }

            $extraData['department_id']   = $active['department_id'] ?? null;
            $extraData['department_name'] = $active['department_name'] ?? null;
            $extraData['company_id']      = $active['company_id'] ?? ($user->company_id ?? null);
            $extraData['branch_id']       = $active['branch_id'] ?? ($user->branch_id ?? null);
            $extraData['departments']     = $assignments->values();
        }

        return $extraData;
    }


    private function departmentsForEmployee(User $user)
    {
        $assignments = DB::table('user_department_assignments')
            ->where('users_id', $user->id)
            ->select('department_id', 'department_name', 'company_id', 'branch_id', 'is_primary')
            ->orderByDesc('is_primary')
            ->orderBy('department_name')
            ->get()
            ->map(fn($a) => [
                'department_id'   => $a->department_id,
                'department_name' => $a->department_name,
                'company_id'      => $a->company_id,
                'branch_id'       => $a->branch_id,
                'is_primary'      => (bool) $a->is_primary,
            ]);

        if ($assignments->isEmpty() && $user->department_id) {
            $legacy = DB::table('department')
                ->where('id', $user->department_id)
                ->select('id as department_id', 'department_name')
                ->first();

            if ($legacy) {
                $assignments = collect([[
                    'department_id'   => $legacy->department_id,
                    'department_name' => $legacy->department_name,
                    'company_id'      => $user->company_id ?? null,
                    'branch_id'       => $user->branch_id ?? null,
                    'is_primary'      => true,
                ]]);
            }
        }

        return $assignments;
    }

    public function login(Request $request)
    {
        $request->validate([
            'email'    => 'required|email',
            'password' => 'required',
        ]);

        $user = User::where('email', $request->email)->first();
        if (!$user) {
            return response()->json(['message' => 'User not found'], 404);
        }

        if (!Hash::check($request->password, $user->password)) {
            return response()->json(['message' => 'Password mismatch'], 401);
        }

        $name      = $user->username;
        $extraData = $this->buildExtraData($user);

        if ($user->user_types_id == 2 && !empty($extraData['company_name'])) {
            $name = $extraData['company_name'];
        }

        $token = $user->createToken('user_token')->plainTextToken;

        return response()->json([
            'message'      => 'Login successful',
            'access_token' => $token,
            'token_type'   => 'Bearer',
            'user'         => array_merge([
                'id'            => $user->id,
                'name'          => $name,
                'email'         => $user->email,
                'username'      => $user->username,
                'user_types_id' => $user->user_types_id,
                'user_types'    => $user->user_types_id == 1 ? 'Super Admin' : (
                    $user->user_types_id == 2 ? 'Company Admin' : (
                        $user->user_types_id == 3 ? 'Branch Admin' : (
                            $user->user_types_id == 4 ? 'Department Admin' : 'Employee'
                        )
                    )
                ),
            ], $extraData),
        ], 200);
    }

    public function user(Request $request)
    {
        $user = $request->user();

        $name      = $user->username;
        $extraData = $this->buildExtraData($user);

        if ($user->user_types_id == 2 && !empty($extraData['company_name'])) {
            $name = $extraData['company_name'];
        }

        return response()->json([
            'user' => array_merge([
                'id'            => $user->id,
                'name'          => $name,
                'email'         => $user->email,
                'username'      => $user->username,
                'user_types_id' => $user->user_types_id,
                'user_types'    => $user->user_types_id == 1 ? 'Super Admin' : (
                    $user->user_types_id == 2 ? 'Company Admin' : (
                        $user->user_types_id == 3 ? 'Branch Admin' : (
                            $user->user_types_id == 4 ? 'Department Admin' : 'Employee'
                        )
                    )
                ),
            ], $extraData),
        ], 200);
    }

    /**
     * GET /my-departments
     * Employee + Department Admin only. Returns every department
     * assignment this user has, with is_primary marking which one is
     * currently active/default, so the dashboard can render a switcher.
     */
    public function myDepartments(Request $request)
    {
        $user = $request->user();

        if (!in_array($user->user_types_id, self::MULTI_DEPT_USER_TYPES, true)) {
            return response()->json([
                'status'  => false,
                'message' => 'Only employees and department admins have multiple departments.',
            ], 403);
        }

        $assignments = $this->departmentsForEmployee($user);
        $active      = $assignments->firstWhere('is_primary', true);

        return response()->json([
            'status'               => true,
            'active_department_id' => $active['department_id'] ?? null,
            'rows'                 => $assignments->values(),
        ], 200);
    }


    public function switchDepartment(Request $request)
    {
        $request->validate([
            'department_id' => 'required|integer',
        ]);

        $user = $request->user();

        if (!in_array($user->user_types_id, self::MULTI_DEPT_USER_TYPES, true)) {
            return response()->json([
                'status'  => false,
                'message' => 'Only employees and department admins can switch departments.',
            ], 403);
        }

        $assignment = DB::table('user_department_assignments')
            ->where('users_id', $user->id)
            ->where('department_id', $request->department_id)
            ->select('id', 'department_id', 'department_name', 'company_id', 'branch_id')
            ->first();

        // Fallback for users not yet migrated into
        // user_department_assignments — nothing to flip in the pivot
        // table, so just confirm this matches their legacy department.
        if (!$assignment) {
            if ($user->department_id == $request->department_id) {
                $dept = DB::table('department')
                    ->where('id', $request->department_id)
                    ->select('department_name')
                    ->first();

                return response()->json([
                    'status'          => true,
                    'message'         => 'Department switched successfully.',
                    'department_id'   => $request->department_id,
                    'department_name' => $dept->department_name ?? null,
                    'company_id'      => $user->company_id ?? null,
                    'branch_id'       => $user->branch_id ?? null,
                ], 200);
            }

            return response()->json([
                'status'  => false,
                'message' => 'You do not belong to this department.',
            ], 422);
        }

        DB::transaction(function () use ($user, $assignment) {
            DB::table('user_department_assignments')
                ->where('users_id', $user->id)
                ->update(['is_primary' => 0]);

            DB::table('user_department_assignments')
                ->where('id', $assignment->id)
                ->update(['is_primary' => 1]);

            // Safety net: keep the legacy users.* columns in sync too,
            // in case some controller elsewhere still reads
            // $user->department_id directly instead of going through
            // EmployeeDepartmentResolver.
            DB::table('users')
                ->where('id', $user->id)
                ->update([
                    'department_id' => $assignment->department_id,
                    'company_id'    => $assignment->company_id,
                    'branch_id'     => $assignment->branch_id,
                ]);
        });

        return response()->json([
            'status'          => true,
            'message'         => 'Department switched successfully.',
            'department_id'   => $assignment->department_id,
            'department_name' => $assignment->department_name,
            'company_id'      => $assignment->company_id,
            'branch_id'       => $assignment->branch_id,
        ], 200);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();
        return response()->json(['message' => 'Logout successful'], 200);
    }

    public function forgotPassword(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email|max:191|exists:users,email',
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => 'Validation error', 'errors' => $validator->errors()], 422);
        }

        $status = Password::sendResetLink($request->only('email'));

        if ($status === Password::RESET_LINK_SENT) {
            return response()->json(['message' => 'Password reset link sent successfully.'], 200);
        }

        return response()->json(['message' => 'Unable to send password reset link. Please check the email address.'], 400);
    }

    public function resetPassword(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'token'    => 'required|string',
            'email'    => 'required|email|max:191|exists:users,email',
            'password' => 'required|string|min:6|max:191|confirmed',
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => 'Validation error', 'errors' => $validator->errors()], 422);
        }

        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function ($user, $password) {
                $user->forceFill([
                    'password'       => Hash::make($password),
                    'remember_token' => \Illuminate\Support\Str::random(60),
                ])->save();
            }
        );

        if ($status === Password::PASSWORD_RESET) {
            return response()->json(['message' => 'Password has been reset successfully.'], 200);
        }

        return response()->json(['message' => 'Failed to reset password. The token may be invalid or expired.'], 400);
    }
}