<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Commission extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_PAID = 'paid';
    public const STATUS_REVERSED = 'reversed';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
        self::STATUS_PAID,
        self::STATUS_REVERSED,
    ];

    protected $fillable = [
        'sales_agent_id', 'coupon_id', 'order_id', 'user_id', 'payment_reference',
        'commission_rate', 'basis_amount', 'commission_amount', 'status', 'reversed_from_status',
        'reviewed_by', 'reviewed_at', 'rejection_reason',
        'payout_id', 'paid_at',
        'reversed_by', 'reversed_at', 'reversal_reason',
    ];

    protected $casts = [
        'commission_rate' => 'decimal:2',
        'basis_amount' => 'integer',
        'commission_amount' => 'integer',
        'reviewed_at' => 'datetime',
        'paid_at' => 'datetime',
        'reversed_at' => 'datetime',
    ];

    public function salesAgent(): BelongsTo
    {
        return $this->belongsTo(SalesAgent::class);
    }

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function payout(): BelongsTo
    {
        return $this->belongsTo(SalesPayout::class, 'payout_id');
    }

    public function adjustment(): HasOne
    {
        return $this->hasOne(CommissionAdjustment::class, 'commission_id');
    }

    public function scopeStatus(Builder $query, string $status): Builder
    {
        return $query->where('status', $status);
    }

    public function amountLabel(): string
    {
        return 'Rs ' . number_format($this->commission_amount / 100, 2);
    }

    public function basisLabel(): string
    {
        return 'Rs ' . number_format($this->basis_amount / 100, 2);
    }
}
