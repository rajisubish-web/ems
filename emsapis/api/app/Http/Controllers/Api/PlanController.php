<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class PlanController extends Controller
{
    // GET /api/plans — public, used by the signup page to render
    // live pricing. Only active plans, ordered for display.
    public function index()
    {
        $plans = Plan::active()->ordered()->get([
            'key', 'name', 'tier', 'cap', 'price',
            'employee_limit', 'features', 'is_featured',
        ]);

        return response()->json($plans);
    }

    // GET /api/admin/plans — full list for an admin management screen
    // (includes inactive plans too). Restricted to Super Admin
    // (user_types_id === 1), same pattern as BranchController.
    public function adminIndex()
    {
        $authUser = Auth::user();

        if ($authUser->user_types_id != 1) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        return response()->json(Plan::ordered()->get());
    }

    // PUT /api/admin/plans/{plan} — update a plan's price/details.
    // Restricted to Super Admin (user_types_id === 1), since this
    // can change live pricing on the signup page.
    public function update(Request $request, Plan $plan)
    {
        $authUser = Auth::user();

        if ($authUser->user_types_id != 1) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $data = $request->validate([
            'name'            => ['sometimes', 'string', 'max:255'],
            'tier'            => ['nullable', 'string', 'max:255'],
            'cap'             => ['nullable', 'string', 'max:255'],
            'price'           => ['sometimes', 'integer', 'min:0'],
            'employee_limit'  => ['nullable', 'integer', 'min:1'],
            'features'        => ['nullable', 'array'],
            'features.*'      => ['string'],
            'is_featured'     => ['sometimes', 'boolean'],
            'is_active'       => ['sometimes', 'boolean'],
            'sort_order'      => ['sometimes', 'integer'],
        ]);

        $plan->update($data);

        return response()->json($plan->fresh());
    }
}