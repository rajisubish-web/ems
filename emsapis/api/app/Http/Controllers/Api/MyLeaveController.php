<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\LeaveRequestSubmittedConfirmationMail;
use App\Mail\LeaveRequestSubmittedMail;
use App\Models\LeaveRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Carbon\CarbonPeriod;

class MyLeaveController extends Controller
{
    /*
    |==========================================================================
    | GET /my-leave-requests
    | Employee's own Leave/WFH requests, latest first.
    |==========================================================================
    */
    public function index(Request $request)
    {
        $user = $request->user();

        $rows = LeaveRequest::where('user_id', $user->id)
            ->orderBy('from_date', 'desc')
            ->orderBy('id', 'desc')
            ->get([
                'id', 'type', 'from_date', 'to_date', 'day_type', 'reason',
                'status', 'admin_reason', 'reviewed_by', 'reviewed_at', 'created_at',
            ]);

        return response()->json([
            'status' => true,
            'rows'   => $rows,
        ]);
    }

    /*
    |==========================================================================
    | POST /my-leave-requests  { type, from_date, to_date, day_type, reason }
    |
    | Overlap rules (Pending/Approved requests of the same employee):
    |   - Full Day : not allowed if ANY request overlaps those dates.
    |   - Half Day : allowed only alongside other Half Day requests,
    |                max 2 per date, and the two must be of DIFFERENT type
    |                (e.g. Half Day Leave + Half Day WFH).
    |
    | Notifications: applicant's own department head (user_types_id = 4)
    | + the applicant (confirmation) — in-app and email.
    |==========================================================================
    */
    public function store(Request $request)
    {
        $user = $request->user();

        $validator = Validator::make($request->all(), [
            'type'      => 'required|in:Leave,WFH',
            'from_date' => 'required|date_format:Y-m-d',
            'to_date'   => 'required|date_format:Y-m-d|after_or_equal:from_date',
            'day_type'  => 'required|in:Full Day,Half Day',
            'reason'    => 'required|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => false,
                'message' => $validator->errors()->first(),
            ], 422);
        }

        $data = $validator->validated();

        // ✅ Overlap check with half-day support
        $existing = LeaveRequest::where('user_id', $user->id)
            ->whereIn('status', ['Pending', 'Approved'])
            ->where('from_date', '<=', $data['to_date'])
            ->where('to_date', '>=', $data['from_date'])
            ->get(['from_date', 'to_date', 'day_type', 'type']);

        if ($existing->isNotEmpty()) {
            $conflict = fn (string $msg) => response()->json([
                'status'  => false,
                'message' => $msg,
            ], 409);

            $defaultMsg = 'You already have a request covering these dates.';

            // New request is Full Day -> any overlap is a conflict
            if ($data['day_type'] === 'Full Day') {
                return $conflict($defaultMsg);
            }

            // New request is Half Day -> existing overlapping ones must also be Half Day
            $hasFullDay = $existing->contains(
                fn ($r) => ($r->day_type ?? 'Full Day') !== 'Half Day'
            );
            if ($hasFullDay) {
                return $conflict($defaultMsg);
            }

            // Same type twice (e.g. 2 half-day Leaves = full day leave) not allowed
            if ($existing->contains(fn ($r) => $r->type === $data['type'])) {
                return $conflict("You already have a half-day {$data['type']} request on these dates.");
            }

            // Max 2 half-day requests on any single date
            foreach (CarbonPeriod::create($data['from_date'], $data['to_date']) as $date) {
                $d = $date->format('Y-m-d');
                $count = $existing->filter(
                    fn ($r) => $d >= $r->from_date && $d <= $r->to_date
                )->count();

                if ($count >= 2) {
                    return $conflict("Both half-day slots are already used on {$d}.");
                }
            }
        }

        DB::beginTransaction();
        try {
            $leave = LeaveRequest::create([
                'user_id'   => $user->id,
                'type'      => $data['type'],
                'from_date' => $data['from_date'],
                'to_date'   => $data['to_date'],
                'day_type'  => $data['day_type'],
                'reason'    => $data['reason'],
                'status'    => 'Pending',
            ]);

            $now = now();
            $notifRows = [];
            $dayLabel  = $data['day_type'] === 'Half Day' ? ' (Half Day)' : '';

            // 1. Applicant's own department head(s)
            $deptHeads = DB::table('users')
                ->where('user_types_id', 4)
                ->where('department_id', $user->department_id)
                ->get(['id', 'email']);

            foreach ($deptHeads as $head) {
                $notifRows[] = [
                    'user_id'        => $head->id,
                    'type'           => 'leave_request_submitted',
                    'title'          => 'New ' . $data['type'] . ' request',
                    'message'        => ($user->username ?? 'An employee') . " requested {$data['type']}{$dayLabel} from {$data['from_date']} to {$data['to_date']}.",
                    'reference_type' => 'leave_request',
                    'reference_id'   => $leave->id,
                    'is_read'        => 0,
                    'created_at'     => $now,
                    'updated_at'     => $now,
                ];
            }

            // 2. Confirmation to the employee
            $notifRows[] = [
                'user_id'        => $user->id,
                'type'           => 'leave_request_submitted_self',
                'title'          => 'Request submitted',
                'message'        => "Your {$data['type']}{$dayLabel} request from {$data['from_date']} to {$data['to_date']} has been submitted and is pending approval.",
                'reference_type' => 'leave_request',
                'reference_id'   => $leave->id,
                'is_read'        => 0,
                'created_at'     => $now,
                'updated_at'     => $now,
            ];

            if (!empty($notifRows)) {
                DB::table('notifications')->insert($notifRows);
            }

            DB::commit();

            // ✅ Emails AFTER commit — failures are logged, never thrown
            $employeeName = $user->username ?? $user->name ?? 'An employee';

            foreach ($deptHeads as $head) {
                if (empty($head->email)) {
                    continue;
                }
                try {
                    Mail::to($head->email)->send(
                        new LeaveRequestSubmittedMail($leave, $employeeName)
                    );
                } catch (\Exception $e) {
                    Log::error('Failed to send leave-request-submitted email', [
                        'leave_id' => $leave->id,
                        'to'       => $head->email,
                        'error'    => $e->getMessage(),
                    ]);
                }
            }

            if (!empty($user->email)) {
                try {
                    Mail::to($user->email)->send(
                        new LeaveRequestSubmittedConfirmationMail($leave)
                    );
                } catch (\Exception $e) {
                    Log::error('Failed to send leave-request-submitted-confirmation email', [
                        'leave_id' => $leave->id,
                        'to'       => $user->email,
                        'error'    => $e->getMessage(),
                    ]);
                }
            }

            return response()->json([
                'status'  => true,
                'message' => ucfirst($data['type']) . ' request submitted.',
                'data'    => $leave,
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'status'  => false,
                'message' => 'Failed: ' . $e->getMessage(),
            ], 500);
        }
    }
}