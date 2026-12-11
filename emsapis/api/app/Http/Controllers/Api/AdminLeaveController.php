<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\LeaveRequestReviewedMail;
use App\Models\LeaveRequest;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;

class AdminLeaveController extends Controller
{
    // 1 = Super Admin, 2 = Company Admin, 3 = Branch Admin,
    // 4 = Department Admin, 5 = Employee. All except Employees can review.
    private array $adminTypeIds = [1, 2, 3, 4];

    private function assertIsAdmin(Request $request)
    {
        $user = $request->user();
        if (!in_array((int) $user->user_types_id, $this->adminTypeIds, true)) {
            return response()->json([
                'status'  => false,
                'message' => 'You are not authorized to review leave requests.',
            ], 403);
        }
        return null;
    }

    private function resolveAllDeptIdsForDeptAdmin($authUser): array
    {
        $ids = DB::table('department_users')
            ->where('users_id', $authUser->id)
            ->pluck('department_id')
            ->all();

        if (empty($ids) && !empty($authUser->department_id)) {
            $ids = [(int) $authUser->department_id];
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    private function userIdsInDepartments(array $deptIds): array
    {
        if (empty($deptIds)) {
            return [];
        }
        $direct     = DB::table('users')->whereIn('department_id', $deptIds)->pluck('id');
        $pivot      = DB::table('department_users')->whereIn('department_id', $deptIds)->pluck('users_id');
        $assignment = DB::table('user_department_assignments')->whereIn('department_id', $deptIds)->pluck('users_id');
        return $direct->merge($pivot)->merge($assignment)->unique()->values()->all();
    }

    /*
    |--------------------------------------------------------------------------
    | ✅ NEW — overlap rules (same as employee-side MyLeaveController)
    |   - Full Day : no other request may overlap those dates
    |   - Half Day : only other Half Day requests, of a DIFFERENT type
    |                (Leave + WFH), max 2 per date
    | Returns an error message, or null when there is no conflict.
    | $statuses = which existing requests count as "taking" the day.
    | $ignoreId = request to exclude (the one being updated/approved).
    |--------------------------------------------------------------------------
    */
    private function overlapError(
        int $userId,
        string $from,
        string $to,
        string $dayType,
        string $type,
        array $statuses,
        ?int $ignoreId = null
    ): ?string {
        $existing = LeaveRequest::where('user_id', $userId)
            ->whereIn('status', $statuses)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->where('from_date', '<=', $to)
            ->where('to_date', '>=', $from)
            ->get(['from_date', 'to_date', 'day_type', 'type'])
            ->map(fn ($r) => (object) [
                'from_date' => Carbon::parse($r->from_date)->format('Y-m-d'),
                'to_date'   => Carbon::parse($r->to_date)->format('Y-m-d'),
                'day_type'  => $r->day_type ?? 'Full Day',
                'type'      => $r->type,
            ]);

        if ($existing->isEmpty()) {
            return null;
        }

        $default = 'This employee already has a request covering these dates.';

        // New request is Full Day -> any overlap is a conflict
        if ($dayType === 'Full Day') {
            return $default;
        }

        // New request is Half Day -> existing ones must also be Half Day
        if ($existing->contains(fn ($r) => $r->day_type !== 'Half Day')) {
            return $default;
        }

        // Same type twice (2 half-day Leaves = a full day) is not allowed
        if ($existing->contains(fn ($r) => $r->type === $type)) {
            return "This employee already has a half-day {$type} on these dates.";
        }

        // Max 2 half-day requests on any single date
        foreach (CarbonPeriod::create($from, $to) as $date) {
            $d = $date->format('Y-m-d');
            $count = $existing->filter(fn ($r) => $d >= $r->from_date && $d <= $r->to_date)->count();
            if ($count >= 2) {
                return "Both half-day slots are already used on {$d}.";
            }
        }

        return null;
    }

    /*
    |==========================================================================
    | GET /admin/leave-requests?status=Pending
    |==========================================================================
    */
    public function index(Request $request)
    {
        if ($deny = $this->assertIsAdmin($request)) {
            return $deny;
        }

        $authUser = $request->user();

        $status   = $request->query('status', 'Pending');
        $userId   = $request->query('user_id');
        $fromDate = $request->query('from_date');
        $toDate   = $request->query('to_date');

        $validator = Validator::make(['status' => $status], [
            'status' => 'in:Pending,Approved,Rejected,All',
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => $validator->errors()->first()], 422);
        }

        $query = LeaveRequest::query()
            ->join('users', 'users.id', '=', 'leave_requests.user_id')
            ->leftJoin('department', 'department.id', '=', 'users.department_id')
            ->select([
                'leave_requests.id',
                'leave_requests.user_id',
                'users.username',
                'users.department_id',
                'department.department_name',
                'leave_requests.type',
                'leave_requests.day_type',
                'leave_requests.from_date',
                'leave_requests.to_date',
                'leave_requests.reason',
                'leave_requests.status',
                'leave_requests.admin_reason',
                'leave_requests.reviewed_by',
                'leave_requests.reviewed_at',
                'leave_requests.created_at',
            ]);

        if ((int) $authUser->user_types_id === 4) {
            // Scoped to ONLY the Dept Admin's currently ACTIVE department.
            $activeDeptId = \App\Services\EmployeeDepartmentResolver::activeDepartmentId($authUser);
            $deptIds = $activeDeptId ? [(int) $activeDeptId] : [];
            if (empty($deptIds)) {
                return response()->json(['status' => true, 'rows' => []]);
            }
            $scopedUserIds = $this->userIdsInDepartments($deptIds);
            $query->whereIn('leave_requests.user_id', $scopedUserIds);
        }

        if ($status !== 'All') {
            $query->where('leave_requests.status', $status);
        }

        if ($userId) {
            $query->where('leave_requests.user_id', $userId);
        }
        if ($fromDate && $toDate) {
            $query->where('leave_requests.from_date', '<=', $toDate)
                  ->where('leave_requests.to_date', '>=', $fromDate);
        }

        $rows = $query->orderBy('leave_requests.created_at', 'desc')->get();

        return response()->json([
            'status' => true,
            'rows'   => $rows,
        ]);
    }

    /*
    |==========================================================================
    | POST /admin/leave-requests
    | Body: { user_id, type, day_type, from_date, to_date, reason }
    | Admin submits on behalf of an employee -> recorded as 'Approved'.
    | ✅ Now blocked when it conflicts with the employee's existing
    | Pending/Approved requests (see overlapError()).
    |==========================================================================
    */
    public function store(Request $request)
    {
        if ($deny = $this->assertIsAdmin($request)) {
            return $deny;
        }

        $validator = Validator::make($request->all(), [
            'user_id'   => 'required|integer|exists:users,id',
            'type'      => 'required|in:Leave,WFH',
            'day_type'  => 'required|in:Full Day,Half Day',
            'from_date' => 'required|date',
            'to_date'   => 'required|date|after_or_equal:from_date',
            'reason'    => 'required|string|max:500',
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => $validator->errors()->first()], 422);
        }

        if ($request->input('day_type') === 'Half Day'
            && $request->input('from_date') !== $request->input('to_date')) {
            return response()->json([
                'status'  => false,
                'message' => 'Half Day requests must have the same From Date and To Date.',
            ], 422);
        }

        $admin        = $request->user();
        $targetUserId = (int) $request->input('user_id');

        $employee = DB::table('users')->where('id', $targetUserId)->first();
        if (!$employee) {
            return response()->json(['status' => false, 'message' => 'Employee not found.'], 404);
        }

        if ((int) $admin->user_types_id !== 1) {
            $scopeOk = match ((int) $admin->user_types_id) {
                2 => !empty($admin->company_id) && (int) ($employee->company_id ?? 0) === (int) $admin->company_id,
                3 => !empty($admin->branch_id)  && (int) ($employee->branch_id  ?? 0) === (int) $admin->branch_id,
                4 => in_array($targetUserId, $this->userIdsInDepartments(
                    ($ad = \App\Services\EmployeeDepartmentResolver::activeDepartmentId($admin)) ? [(int) $ad] : []), true),
                default => false,
            };

            if (!$scopeOk) {
                return response()->json([
                    'status'  => false,
                    'message' => 'You are not authorized to submit a request for this employee.',
                ], 403);
            }
        }

        // ✅ NEW: overlap check
        if ($msg = $this->overlapError(
            $targetUserId,
            $request->input('from_date'),
            $request->input('to_date'),
            $request->input('day_type'),
            $request->input('type'),
            ['Pending', 'Approved']
        )) {
            return response()->json(['status' => false, 'message' => $msg], 409);
        }

        DB::beginTransaction();
        try {
            $adminName = $admin->username ?? $admin->name ?? (string) $admin->id;

            $leave = LeaveRequest::create([
                'user_id'      => $targetUserId,
                'type'         => $request->input('type'),
                'day_type'     => $request->input('day_type'),
                'from_date'    => $request->input('from_date'),
                'to_date'      => $request->input('to_date'),
                'reason'       => $request->input('reason'),
                'status'       => 'Approved',
                'admin_reason' => 'Submitted and approved by admin on behalf of employee.',
                'reviewed_by'  => $adminName,
                'reviewed_at'  => now(),
            ]);

            DB::table('notifications')->insert([
                'user_id'        => $targetUserId,
                'type'           => 'leave_request_reviewed',
                'title'          => "{$leave->type} recorded for you",
                'message'        => "A {$leave->type} ({$leave->day_type}) request ({$leave->from_date} to {$leave->to_date}) was submitted and approved for you by {$adminName}.",
                'reference_type' => 'leave_request',
                'reference_id'   => $leave->id,
                'is_read'        => 0,
                'created_at'     => now(),
                'updated_at'     => now(),
            ]);

            DB::commit();

            if (!empty($employee->email)) {
                try {
                    Mail::to($employee->email)->send(
                        new LeaveRequestReviewedMail(
                            $leave,
                            'Approved',
                            'Submitted and approved by admin on behalf of employee.',
                            $adminName
                        )
                    );
                } catch (\Exception $e) {
                    Log::error('Failed to send leave-request-reviewed email (admin-submitted)', [
                        'leave_id' => $leave->id,
                        'to'       => $employee->email,
                        'error'    => $e->getMessage(),
                    ]);
                }
            }

            return response()->json([
                'status'  => true,
                'message' => "{$leave->type} request submitted and approved.",
                'data'    => $leave,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['status' => false, 'message' => 'Failed: ' . $e->getMessage()], 500);
        }
    }

    /*
    |==========================================================================
    | PUT /admin/leave-requests/{id}/review
    | Body: { decision: 'Approved'|'Rejected', reason?: string }
    | ✅ Approving is blocked if it conflicts with an already APPROVED
    | request of the same employee (e.g. two full-day requests for one day).
    |==========================================================================
    */
    public function review(Request $request, $id)
    {
        if ($deny = $this->assertIsAdmin($request)) {
            return $deny;
        }

        $validator = Validator::make($request->all(), [
            'decision' => 'required|in:Approved,Rejected',
            'reason'   => $request->input('decision') === 'Rejected'
                ? 'required|string|max:500'
                : 'nullable|string|max:500',
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => $validator->errors()->first()], 422);
        }

        $leave = LeaveRequest::find($id);
        if (!$leave) {
            return response()->json(['status' => false, 'message' => 'Leave request not found.'], 404);
        }

        if ($leave->status !== 'Pending') {
            return response()->json([
                'status'  => false,
                'message' => "This request has already been {$leave->status}.",
            ], 409);
        }

        $decision = $request->input('decision');
        $reason   = $request->input('reason');

        // ✅ NEW: overlap check on approval (against already Approved only)
        if ($decision === 'Approved') {
            if ($msg = $this->overlapError(
                (int) $leave->user_id,
                Carbon::parse($leave->from_date)->format('Y-m-d'),
                Carbon::parse($leave->to_date)->format('Y-m-d'),
                $leave->day_type ?? 'Full Day',
                $leave->type,
                ['Approved'],
                (int) $leave->id
            )) {
                return response()->json(['status' => false, 'message' => $msg], 409);
            }
        }

        DB::beginTransaction();
        try {
            $reviewerName = $request->user()->username ?? $request->user()->name ?? (string) $request->user()->id;

            $leave->update([
                'status'       => $decision,
                'admin_reason' => $reason,
                'reviewed_by'  => $reviewerName,
                'reviewed_at'  => now(),
            ]);

            $dayLabel = ($leave->day_type ?? 'Full Day') === 'Half Day' ? ' (Half Day)' : '';

            $message = $decision === 'Approved'
                ? "Your {$leave->type}{$dayLabel} request ({$leave->from_date} to {$leave->to_date}) was approved." . ($reason ? " Note: {$reason}" : '')
                : "Your {$leave->type}{$dayLabel} request ({$leave->from_date} to {$leave->to_date}) was rejected. Reason: {$reason}";

            DB::table('notifications')->insert([
                'user_id'        => $leave->user_id,
                'type'           => 'leave_request_reviewed',
                'title'          => "{$leave->type} request {$decision}",
                'message'        => $message,
                'reference_type' => 'leave_request',
                'reference_id'   => $leave->id,
                'is_read'        => 0,
                'created_at'     => now(),
                'updated_at'     => now(),
            ]);

            DB::commit();

            $employeeEmail = DB::table('users')->where('id', $leave->user_id)->value('email');
            if (!empty($employeeEmail)) {
                try {
                    Mail::to($employeeEmail)->send(
                        new LeaveRequestReviewedMail($leave->fresh(), $decision, $reason, $reviewerName)
                    );
                } catch (\Exception $e) {
                    Log::error('Failed to send leave-request-reviewed email', [
                        'leave_id' => $leave->id,
                        'to'       => $employeeEmail,
                        'error'    => $e->getMessage(),
                    ]);
                }
            }

            return response()->json([
                'status'  => true,
                'message' => "Request {$decision}.",
                'data'    => $leave->fresh(),
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['status' => false, 'message' => 'Failed: ' . $e->getMessage()], 500);
        }
    }

    /*
    |==========================================================================
    | GET /leave-summary?user_id=123
    | Leave balance for the current financial year (Apr 1 – Mar 31).
    | Half Day requests count as 0.5.
    |==========================================================================
    */
    public function summary(Request $request)
    {
        $authUser = $request->user();

        $validator = Validator::make($request->all(), [
            'user_id' => 'required|integer|exists:users,id',
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => $validator->errors()->first()], 422);
        }

        $targetUserId = (int) $request->query('user_id');

        $isSelf  = ((int) $authUser->id) === $targetUserId;
        $isAdmin = in_array((int) $authUser->user_types_id, $this->adminTypeIds, true);

        if (!$isSelf && !$isAdmin) {
            return response()->json([
                'status'  => false,
                'message' => 'You are not authorized to view this leave summary.',
            ], 403);
        }

        $emp = DB::table('users')->where('id', $targetUserId)->first();
        if (!$emp) {
            return response()->json(['status' => false, 'message' => 'Employee not found.'], 404);
        }

        $allowedLeaves = 0;
        if (!empty($emp->department_id)) {
            $allowedLeaves = (int) (DB::table('department')
                ->where('id', $emp->department_id)
                ->value('allowed_leaves') ?? 0);
        }

        $today = Carbon::now();
        if ($today->month >= 4) {
            $fyStart = Carbon::create($today->year, 4, 1)->startOfDay();
            $fyEnd   = Carbon::create($today->year + 1, 3, 31)->endOfDay();
        } else {
            $fyStart = Carbon::create($today->year - 1, 4, 1)->startOfDay();
            $fyEnd   = Carbon::create($today->year, 3, 31)->endOfDay();
        }

        $leaveRows = DB::table('leave_requests')
            ->where('user_id', $targetUserId)
            ->where('status', 'Approved')
            ->where('type', 'Leave')
            ->where('from_date', '<=', $fyEnd->format('Y-m-d'))
            ->where('to_date', '>=', $fyStart->format('Y-m-d'))
            ->select(['from_date', 'to_date', 'day_type'])
            ->get();

        $leavesTaken = 0;
        foreach ($leaveRows as $row) {
            if (($row->day_type ?? 'Full Day') === 'Half Day') {
                $leavesTaken += 0.5;
                continue;
            }

            $rowStart = Carbon::parse($row->from_date)->startOfDay();
            $rowEnd   = Carbon::parse($row->to_date)->startOfDay();

            $clippedStart = $rowStart->lt($fyStart) ? $fyStart->copy() : $rowStart;
            $clippedEnd   = $rowEnd->gt($fyEnd) ? $fyEnd->copy()->startOfDay() : $rowEnd;

            if ($clippedEnd->gte($clippedStart)) {
                $leavesTaken += $clippedStart->diffInDays($clippedEnd) + 1;
            }
        }

        $remaining = max(0, $allowedLeaves - $leavesTaken);

        return response()->json([
            'status' => true,
            'data'   => [
                'user_id'          => $targetUserId,
                'allowed_leaves'   => $allowedLeaves,
                'leaves_taken'     => $leavesTaken,
                'remaining'        => $remaining,
                'financial_year'   => $fyStart->format('Y') . '-' . $fyEnd->format('Y'),
                'fy_start'         => $fyStart->format('Y-m-d'),
                'fy_end'           => $fyEnd->format('Y-m-d'),
            ],
        ]);
    }

    /*
    |==========================================================================
    | PUT /admin/leave-requests/{id}
    | Body: { type, day_type, from_date, to_date, reason }
    | ✅ Edited request must not conflict with the employee's OTHER
    | Pending/Approved requests.
    |==========================================================================
    */
    public function update(Request $request, $id)
    {
        if ($deny = $this->assertIsAdmin($request)) {
            return $deny;
        }

        $leave = LeaveRequest::find($id);
        if (!$leave) {
            return response()->json(['status' => false, 'message' => 'Leave request not found.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'type'      => 'required|in:Leave,WFH',
            'day_type'  => 'required|in:Full Day,Half Day',
            'from_date' => 'required|date',
            'to_date'   => 'required|date|after_or_equal:from_date',
            'reason'    => 'required|string|max:500',
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => $validator->errors()->first()], 422);
        }

        if ($request->input('day_type') === 'Half Day'
            && $request->input('from_date') !== $request->input('to_date')) {
            return response()->json([
                'status'  => false,
                'message' => 'Half Day requests must have the same From Date and To Date.',
            ], 422);
        }

        $admin    = $request->user();
        $employee = DB::table('users')->where('id', $leave->user_id)->first();

        if ((int) $admin->user_types_id !== 1) {
            $scopeOk = match ((int) $admin->user_types_id) {
                2 => !empty($admin->company_id) && (int) ($employee->company_id ?? 0) === (int) $admin->company_id,
                3 => !empty($admin->branch_id)  && (int) ($employee->branch_id  ?? 0) === (int) $admin->branch_id,
                4 => in_array((int) $leave->user_id, $this->userIdsInDepartments(
                    ($ad = \App\Services\EmployeeDepartmentResolver::activeDepartmentId($admin)) ? [(int) $ad] : []
                ), true),
                default => false,
            };
            if (!$scopeOk) {
                return response()->json([
                    'status'  => false,
                    'message' => 'You are not authorized to edit this request.',
                ], 403);
            }
        }

        // ✅ NEW: overlap check (ignoring this request itself)
        if ($msg = $this->overlapError(
            (int) $leave->user_id,
            $request->input('from_date'),
            $request->input('to_date'),
            $request->input('day_type'),
            $request->input('type'),
            ['Pending', 'Approved'],
            (int) $leave->id
        )) {
            return response()->json(['status' => false, 'message' => $msg], 409);
        }

        $adminName = $admin->username ?? $admin->name ?? (string) $admin->id;

        $leave->update([
            'type'         => $request->input('type'),
            'day_type'     => $request->input('day_type'),
            'from_date'    => $request->input('from_date'),
            'to_date'      => $request->input('to_date'),
            'reason'       => $request->input('reason'),
            'status'       => 'Approved',
            'admin_reason' => 'Updated by admin.',
            'reviewed_by'  => $adminName,
            'reviewed_at'  => now(),
        ]);

        return response()->json([
            'status'  => true,
            'message' => 'Leave request updated.',
            'data'    => $leave->fresh(),
        ]);
    }

    /*
    |==========================================================================
    | DELETE /admin/leave-requests/{id}
    |==========================================================================
    */
    public function destroy(Request $request, $id)
    {
        if ($deny = $this->assertIsAdmin($request)) {
            return $deny;
        }

        $leave = LeaveRequest::find($id);
        if (!$leave) {
            return response()->json(['status' => false, 'message' => 'Leave request not found.'], 404);
        }

        $admin    = $request->user();
        $employee = DB::table('users')->where('id', $leave->user_id)->first();

        if ((int) $admin->user_types_id !== 1) {
            $scopeOk = match ((int) $admin->user_types_id) {
                2 => !empty($admin->company_id) && (int) ($employee->company_id ?? 0) === (int) $admin->company_id,
                3 => !empty($admin->branch_id)  && (int) ($employee->branch_id  ?? 0) === (int) $admin->branch_id,
                4 => in_array((int) $leave->user_id, $this->userIdsInDepartments(
                    ($ad = \App\Services\EmployeeDepartmentResolver::activeDepartmentId($admin)) ? [(int) $ad] : []
                ), true),
                default => false,
            };
            if (!$scopeOk) {
                return response()->json([
                    'status'  => false,
                    'message' => 'You are not authorized to remove this request.',
                ], 403);
            }
        }

        $leave->delete();

        return response()->json([
            'status'  => true,
            'message' => 'Leave request removed.',
        ]);
    }
}