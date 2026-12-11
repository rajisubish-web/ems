<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Coupon extends Model
{
    protected $fillable = [
        'code',
        'discount_type',
        'discount_value',
        'applicable_plans',
        'max_uses',
        'used_count',
        'expires_at',
        'is_active',
    ];

    protected $casts = [
        'applicable_plans' => 'array',
        'expires_at' => 'datetime',
        'is_active' => 'boolean',
    ];

    /**
     * Check if this coupon can currently be used for the given plan.
     * Returns [bool $valid, string|null $reason].
     */
    public function checkUsable(string $plan): array
    {
        if (!$this->is_active) {
            return [false, 'This coupon is no longer active.'];
        }

        if ($this->expires_at && now()->greaterThan($this->expires_at)) {
            return [false, 'This coupon has expired.'];
        }

        if ($this->max_uses !== null && $this->used_count >= $this->max_uses) {
            return [false, 'This coupon has reached its usage limit.'];
        }

        if ($this->applicable_plans && !in_array($plan, $this->applicable_plans, true)) {
            return [false, 'This coupon is not valid for the selected plan.'];
        }

        return [true, null];
    }

    /**
     * Compute the amount due (in rupees) after applying this coupon
     * to a plan's base price.
     */
    public function amountDueFor(int $basePriceRupees): int
    {
        switch ($this->discount_type) {
            case 'full':
                return 0;
            case 'flat':
                return max(0, $basePriceRupees - (int) $this->discount_value);
            case 'percent':
                $off = $basePriceRupees * ((float) $this->discount_value / 100);
                return max(0, (int) round($basePriceRupees - $off));
            default:
                return $basePriceRupees;
        }
    }
}
