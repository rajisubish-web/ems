<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PaymentOrder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminPaymentOrderController extends Controller
{
    /**
     * GET /api/admin/payment-orders
     *
     * Query params (all optional):
     *   status    paid | created | failed
     *   plan      Free | Basic | Premium
     *   from      Y-m-d
     *   to        Y-m-d
     *   search    matches company_email / razorpay_order_id / razorpay_payment_id
     *   page      pagination page (default 1)
     *   per_page  rows per page (default 25)
     */
    public function index(Request $request)
    {
        // Only Super Admin (user_types_id 1) may view the payment report.
        // Adjust this check if you want Company Admins to see their own orders too.
        if ((int) $request->user()->user_types_id !== 1) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $filtered = $this->filteredQuery($request);

        $stats = $this->buildStats($request);

        $perPage = (int) $request->input('per_page', 25);
        $orders = $filtered
            ->orderByDesc('created_at')
            ->paginate($perPage)
            ->appends($request->query());

        return response()->json([
            'stats'  => $stats,
            'orders' => $orders,
        ]);
    }

    /**
     * Base query with all filters applied (status / plan / date range / search).
     * Shared by both the stats block and the paginated table so the numbers
     * always match what's actually shown.
     */
    private function filteredQuery(Request $request)
    {
        $query = PaymentOrder::query();

        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }

        if ($plan = $request->input('plan')) {
            $query->where('plan', $plan);
        }

        if ($from = $request->input('from')) {
            $query->whereDate('created_at', '>=', $from);
        }

        if ($to = $request->input('to')) {
            $query->whereDate('created_at', '<=', $to);
        }

        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('company_email', 'like', "%{$search}%")
                  ->orWhere('razorpay_order_id', 'like', "%{$search}%")
                  ->orWhere('razorpay_payment_id', 'like', "%{$search}%");
            });
        }

        return $query;
    }

    /**
     * Stat cards + by-plan strip. These intentionally ignore the "status"
     * filter (so the cards always show the full paid/pending/failed split)
     * but still respect plan / date / search filters, matching what the
     * user is currently looking at.
     */
    private function buildStats(Request $request): array
    {
        // Clone the filters but drop "status" so the four cards stay meaningful.
        $statusless = $request->except('status');
        $base = $this->filteredQuery(new Request($statusless));

        $totalOrders  = (clone $base)->count();
        $paidCount    = (clone $base)->where('status', 'paid')->count();
        $pendingCount = (clone $base)->where('status', 'created')->count();
        $failedCount  = (clone $base)->where('status', 'failed')->count();
        $revenuePaise = (clone $base)->where('status', 'paid')->sum('amount');

        $byPlan = (clone $base)
            ->select(
                'plan',
                DB::raw('COUNT(*) as count'),
                DB::raw("SUM(CASE WHEN status = 'paid' THEN 1 ELSE 0 END) as paid_count"),
                DB::raw("SUM(CASE WHEN status = 'paid' THEN amount ELSE 0 END) as revenue_paise")
            )
            ->groupBy('plan')
            ->orderBy('plan')
            ->get()
            ->map(fn ($row) => [
                'plan'          => $row->plan,
                'count'         => (int) $row->count,
                'paid_count'    => (int) $row->paid_count,
                'revenue_paise' => (int) $row->revenue_paise,
            ])
            ->values();

        return [
            'total_orders'  => $totalOrders,
            'paid_count'    => $paidCount,
            'pending_count' => $pendingCount,
            'failed_count'  => $failedCount,
            'revenue_paise' => (int) $revenuePaise,
            'by_plan'       => $byPlan,
        ];
    }
}