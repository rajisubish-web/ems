<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;


class CompanyController extends Controller
{
    public function index()
    {
        $authUser = auth()->user();

        if (!$authUser) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        if ($authUser->user_types_id == 1) {
            // Super Admin: all companies
            $companies = Company::withCount('branch')->get();

        } elseif ($authUser->user_types_id == 2) {
            // Company Admin → ALL their companies (was ->value('company_id'),
            // which returned only the first one; BranchController already
            // uses every company, so this keeps both pages consistent).
            $companyIds = DB::table('company_users')
                ->where('users_id', $authUser->id)
                ->pluck('company_id');

            if ($companyIds->isEmpty()) {
                return response()->json(['message' => 'No company assigned.'], 404);
            }

            $companies = Company::withCount('branch')->whereIn('id', $companyIds)->get();

        } elseif ($authUser->user_types_id == 3) {
            // Branch Admin: company of their assigned branch
            // NOTE: table name here is `branch_users`; other controllers use
            // `branch_user`. Make sure only one of them exists in your DB.
            $branchIds = DB::table('branch_users')
                ->where('users_id', $authUser->id)
                ->pluck('branch_id');

            if ($branchIds->isEmpty()) {
                return response()->json(['message' => 'No branches assigned to you.'], 404);
            }

            $companyIds = DB::table('branch')
                ->whereIn('id', $branchIds)
                ->pluck('company_id')
                ->filter()->unique();

            $companies = Company::withCount('branch')->whereIn('id', $companyIds)->get();

        } elseif ($authUser->user_types_id == 4) {
            // Department Admin: company of every department they are assigned to
            $departmentIds = DB::table('user_department_assignments')
                ->where('users_id', $authUser->id)
                ->pluck('department_id');

            if ($departmentIds->isEmpty() && !empty($authUser->department_id)) {
                $departmentIds = collect([(int) $authUser->department_id]);
            }

            $companyIds = DB::table('department')
                ->whereIn('id', $departmentIds)
                ->pluck('company_id')
                ->filter()->unique();

            if ($companyIds->isEmpty()) {
                return response()->json(['message' => 'No company found for your department.'], 404);
            }

            $companies = Company::withCount('branch')->whereIn('id', $companyIds)->get();

        } else {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        return response()->json($companies, 200);
    }


    public function show($id)
    {
        $authUser = auth()->user();

        if (!$authUser || !in_array($authUser->user_types_id, [1, 2, 3, 4])) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        if ($authUser->user_types_id == 2) {
            $associated = DB::table('company_users')
                ->where('company_id', $id)
                ->where('users_id', $authUser->id)
                ->exists();

            if (!$associated) {
                return response()->json(['message' => 'Unauthorized. This company is not assigned to you.'], 403);
            }
        }

        if ($authUser->user_types_id == 3) {
            $branchIds = DB::table('branch_users')
                ->where('users_id', $authUser->id)
                ->pluck('branch_id');

            $companyIds = DB::table('branch')
                ->whereIn('id', $branchIds)
                ->pluck('company_id');

            if (!$companyIds->contains((int)$id)) {
                return response()->json(['message' => 'Unauthorized.'], 403);
            }
        }

        if ($authUser->user_types_id == 4) {
            $departmentIds = DB::table('user_department_assignments')
                ->where('users_id', $authUser->id)
                ->pluck('department_id');

            if ($departmentIds->isEmpty() && !empty($authUser->department_id)) {
                $departmentIds = collect([(int) $authUser->department_id]);
            }

            $companyIds = DB::table('department')
                ->whereIn('id', $departmentIds)
                ->pluck('company_id');

            if (!$companyIds->contains((int)$id)) {
                return response()->json(['message' => 'Unauthorized.'], 403);
            }
        }

        $company = Company::with('branch')->find($id);

        if (!$company) {
            return response()->json(['message' => 'Company not found'], 404);
        }

        return response()->json($company, 200);
    }


    public function createCompanyWithAdmin(Request $request)
    {
        $authUser = Auth::user();

        if (!$authUser || $authUser->user_types_id !== 1) {
            return response()->json(['message' => 'Unauthorized. Only Super Admins can create companies.'], 403);
        }

        $request->validate([
            'name'    => 'required|string|max:255',
            'email'   => 'required|email|unique:company,email',
            'address' => 'nullable|string',
            'phone'   => 'nullable|string',
            'website' => 'nullable|string',
        ]);

        DB::beginTransaction();
        try {
            $company = Company::create([
                'name'    => $request->name,
                'email'   => $request->email,
                'address' => $request->address ?? null,
                'phone'   => $request->phone   ?? null,
                'website' => $request->website ?? null,
            ]);

            DB::table('branch')->insert([
                'branch_name' => $company->name . ' Main Branch',
                'company_id'  => $company->id,
                'created_at'  => now(),
                'updated_at'  => now(),
            ]);

            DB::commit();

            return response()->json([
                'message' => 'Company created successfully.',
                'company' => $company,
            ], 201);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Failed to create company.',
                'error'   => $e->getMessage()
            ], 500);
        }
    }


    // ===================================================================
    // PUBLIC self-service registration (landing page "Register your
    // company" form). No auth — this is how a brand-new company + its
    // first Company Admin (user_types_id = 2) gets created.
    //
    // Route (add to routes/api.php, OUTSIDE the auth:sanctum group):
    //   Route::get('/check-email', [CompanyController::class, 'checkEmail']);
    //   Route::post('/register',    [CompanyController::class, 'register']);
    // ===================================================================

    public function checkEmail(Request $request)
    {
        $request->validate(['email' => 'required|email']);

        $exists = User::where('email', $request->email)->exists();

        return response()->json(['exists' => $exists], 200);
    }

    public function register(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'plan'                   => 'nullable|string|in:Free,Basic,Premium',
            'company_name'           => 'required|string|max:255',
            'company_email'          => 'required|email|unique:company,email',
            'company_phone'          => 'nullable|string|max:20',
            'company_website'        => 'nullable|string|max:255',
            'company_address'        => 'nullable|string|max:255',
            'admin_name'             => 'required|string|max:255',
            'admin_phone'            => 'nullable|string|max:20',
            'admin_email'            => 'required|email|unique:users,email',
            'password'               => 'required|string|min:6',
            'password_confirmation'  => 'required|same:password',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation error',
                'errors'  => $validator->errors(),
            ], 422);
        }

        DB::beginTransaction();
        try {
            $company = Company::create([
                'name'    => $request->company_name,
                'email'   => $request->company_email,
                'address' => $request->company_address ?? null,
                'phone'   => $request->company_phone   ?? null,
                'website' => $request->company_website ?? null,
            ]);

            $branchId = DB::table('branch')->insertGetId([
                'branch_name' => $company->name . ' Main Branch',
                'company_id'  => $company->id,
                'created_at'  => now(),
                'updated_at'  => now(),
            ]);

            // Auto-create a default department for the company
            $departmentId = DB::table('department')->insertGetId([
                'department_name' => $company->name . ' Main Dept',
                'company_id'      => $company->id,
                'branch_id'       => $branchId,
                'device_uid'      => '',
                'allowed_leaves'  => 20,
                'created_at'      => now(),
                'updated_at'      => now(),
            ]);

            $admin = User::create([
                'username'           => $request->admin_name,
                'email'              => $request->admin_email,
                'alternative_mobile' => $request->admin_phone ?? null,
                'password'           => Hash::make($request->password),
                'user_types_id'      => 2, // Company Admin
                'user_date'          => now(),
                'company_id'         => $company->id,
                'branch_id'          => $branchId,
            ]);

            DB::table('company_users')->insert([
                'company_id' => $company->id,
                'users_id'   => $admin->id,
            ]);

            // Company Admin also gets access to the main branch just created
            DB::table('branch_users')->insert([
                'branch_id'  => $branchId,
                'users_id'   => $admin->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // Assign the new admin to the auto-created department too
            DB::table('department_users')->insert([
                'department_id' => $departmentId,
                'users_id'      => $admin->id,
                'created_at'    => now(),
                'updated_at'    => now(),
            ]);

            DB::commit();

            $token = $admin->createToken('auth_token')->plainTextToken;

            return response()->json([
                'message'    => 'Company registered successfully.',
                'token'      => $token,
                'company'    => $company,
                'user'       => $admin,
                'department' => ['id' => $departmentId, 'department_name' => $company->name . ' Main Dept'],
            ], 201);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Registration failed.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    public function update(Request $request, $id)
    {
        $authUser = auth()->user();

        if (!$authUser || !in_array($authUser->user_types_id, [1, 2])) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        if ($authUser->user_types_id == 1) {
            $company = Company::find($id);
        } else {
            $company = Company::whereHas('users', function ($query) use ($authUser) {
                $query->where('users.id', $authUser->id);
            })->find($id);
        }

        if (!$company) {
            return response()->json(['message' => 'Company not found or not accessible'], 404);
        }

        $validator = Validator::make($request->all(), [
            'name'    => 'sometimes|required|string|max:255',
            'email'   => 'nullable|email',
            'address' => 'nullable|string|max:255',
            'phone'   => 'nullable|string|max:20',
            'website' => 'nullable|string|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => 'Validation error', 'errors' => $validator->errors()], 422);
        }

        $company->update($request->only(['name', 'email', 'address', 'phone', 'website']));

        return response()->json(['message' => 'Company updated successfully', 'company' => $company], 200);
    }


    public function destroy($id)
    {
        $authUser = auth()->user();

        if ($authUser->user_types_id != 1) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $company = Company::find($id);

        if (!$company) {
            return response()->json(['error' => 'Company not found'], 404);
        }

        $company->users()->detach();
        $company->delete();

        return response()->json(['message' => 'Company deleted successfully']);
    }
}