<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Order extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_PAID = 'paid';
    public const STATUS_FAILED = 'failed';
    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'user_id', 'course_id', 'reference', 'amount', 'original_amount', 'discount_amount',
        'coupon_id', 'coupon_code', 'sales_agent_id', 'currency', 'status',
        'gateway', 'gateway_tracker', 'gateway_state', 'payer_name', 'payer_email',
        'payer_phone', 'paid_at', 'failure_reason', 'meta',
    ];

    protected $casts = [
        'amount' => 'integer',
        'original_amount' => 'integer',
        'discount_amount' => 'integer',
        'paid_at' => 'datetime',
        'meta' => 'array',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function enrollment(): HasOne
    {
        return $this->hasOne(Enrollment::class);
    }

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }

    public function salesAgent(): BelongsTo
    {
        return $this->belongsTo(SalesAgent::class);
    }

    public function couponUsage(): HasOne
    {
        return $this->hasOne(CouponUsage::class);
    }

    public function commission(): HasOne
    {
        return $this->hasOne(Commission::class);
    }

    public function originalAmount(): int
    {
        return $this->original_amount ?? $this->amount;
    }

    public function isPaid(): bool
    {
        return $this->status === self::STATUS_PAID;
    }

    public function amountLabel(): string
    {
        return 'Rs ' . number_format($this->amount / 100, 0);
    }

    public function finalAmountLabel(): string
    {
        return 'Rs ' . number_format($this->amount / 100, 2);
    }

    public function originalAmountLabel(): string
    {
        return 'Rs ' . number_format($this->originalAmount() / 100, 2);
    }

    public function discountAmountLabel(): string
    {
        return 'Rs ' . number_format((int) $this->discount_amount / 100, 2);
    }
}
