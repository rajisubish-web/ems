<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Coupon;
use App\Models\Plan;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Razorpay\Api\Api as RazorpayApi;
use Razorpay\Api\Errors\SignatureVerificationError;

class PaymentController extends Controller
{
    private function razorpay(): RazorpayApi
    {
        return new RazorpayApi(
            config('services.razorpay.key'),
            config('services.razorpay.secret')
        );
    }

    /**
     * Fetch an active plan by its key, or null if it doesn't exist /
     * isn't active. Centralised here so create-order and
     * validate-coupon can never disagree on the price.
     */
    private function findActivePlan(string $planKey): ?Plan
    {
        return Plan::active()->where('key', $planKey)->first();
    }

    /**
     * POST /api/payments/validate-coupon
     * body: { code, plan }
     */
    public function validateCoupon(Request $request)
    {
        $request->validate([
            'code' => 'required|string',
            'plan' => 'required|string',
        ]);

        $code = strtoupper(trim($request->input('code')));
        $planKey = $request->input('plan');

        $plan = $this->findActivePlan($planKey);

        if (!$plan) {
            return response()->json([
                'valid' => false,
                'message' => 'Invalid plan.',
            ], 422);
        }

        $coupon = Coupon::where('code', $code)->first();

        if (!$coupon) {
            return response()->json([
                'valid' => false,
                'message' => 'That coupon code is not valid.',
            ]);
        }

        [$usable, $reason] = $coupon->checkUsable($planKey);

        if (!$usable) {
            return response()->json([
                'valid' => false,
                'message' => $reason,
            ]);
        }

        // Always price off the live DB value, never a hardcoded/frontend one.
        $basePrice = $plan->price;
        $amountDue = $coupon->amountDueFor($basePrice);

        return response()->json([
            'valid' => true,
            'amount_due' => $amountDue,
        ]);
    }

    /**
     * POST /api/payments/create-order
     * body: { plan, amount }  (amount in rupees, as shown to the user —
     *        accepted for logging/back-compat only; NEVER trusted for pricing)
     */
    public function createOrder(Request $request)
    {
        $request->validate([
            'plan' => 'required|string',
            'amount' => 'required|numeric|min:0',
        ]);

        $planKey = $request->input('plan');
        $plan = $this->findActivePlan($planKey);

        if (!$plan) {
            return response()->json(['message' => 'Invalid plan.'], 422);
        }

        // Never trust the amount sent from the browser for a paid order —
        // always charge the server-known, DB-driven price for the plan.
        $amountRupees = $plan->price;
        $amountPaise = $amountRupees * 100;

        try {
            $order = $this->razorpay()->order->create([
                'receipt' => 'ems_' . $planKey . '_' . time(),
                'amount' => $amountPaise,
                'currency' => 'INR',
                'notes' => ['plan' => $planKey],
            ]);

            \App\Models\PaymentOrder::create([
                'razorpay_order_id' => $order['id'],
                'plan' => $planKey,
                'amount' => $amountPaise,
                'currency' => 'INR',
                'status' => 'created',
                'company_email' => $request->input('company_email'),
            ]);

            return response()->json([
                'order_id' => $order['id'],
                'amount' => $amountPaise,
                'currency' => 'INR',
                'key_id' => config('services.razorpay.key'),
            ]);
        } catch (\Throwable $e) {
            Log::error('Razorpay order create failed: ' . $e->getMessage());
            return response()->json(['message' => 'Could not create payment order.'], 500);
        }
    }

    /**
     * POST /api/payments/verify
     * body: { razorpay_payment_id, razorpay_order_id, razorpay_signature, plan }
     */
    public function verify(Request $request)
    {
        $request->validate([
            'razorpay_payment_id' => 'required|string',
            'razorpay_order_id' => 'required|string',
            'razorpay_signature' => 'required|string',
        ]);

        $attributes = [
            'razorpay_order_id' => $request->input('razorpay_order_id'),
            'razorpay_payment_id' => $request->input('razorpay_payment_id'),
            'razorpay_signature' => $request->input('razorpay_signature'),
        ];

        try {
            $this->razorpay()->utility->verifyPaymentSignature($attributes);
        } catch (SignatureVerificationError $e) {
            Log::warning('Razorpay signature verification failed: ' . $e->getMessage());
            return response()->json([
                'verified' => false,
                'message' => 'Payment signature could not be verified.',
            ], 422);
        }

        $order = \App\Models\PaymentOrder::where('razorpay_order_id', $attributes['razorpay_order_id'])->first();

        if ($order) {
            $order->update([
                'razorpay_payment_id' => $attributes['razorpay_payment_id'],
                'status' => 'paid',
            ]);
        }

        return response()->json(['verified' => true]);
    }
}