<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PaymentOrder extends Model
{
    protected $fillable = [
        'razorpay_order_id',
        'razorpay_payment_id',
        'plan',
        'amount',
        'currency',
        'status',
        'coupon_code',
        'company_email',
    ];
}
