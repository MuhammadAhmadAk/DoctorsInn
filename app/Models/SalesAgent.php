<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SalesAgent extends Model
{
    protected $fillable = [
        'user_id', 'commission_rate', 'is_active', 'created_by',
    ];

    protected $casts = [
        'commission_rate' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function coupons(): HasMany
    {
        return $this->hasMany(Coupon::class);
    }

    public function usages(): HasMany
    {
        return $this->hasMany(CouponUsage::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'sales_agent_id');
    }

    public function commissions(): HasMany
    {
        return $this->hasMany(Commission::class);
    }

    public function payouts(): HasMany
    {
        return $this->hasMany(SalesPayout::class);
    }

    public function adjustments(): HasMany
    {
        return $this->hasMany(CommissionAdjustment::class);
    }

    public function adjustmentsTotal(): int
    {
        return (int) $this->adjustments()->sum('amount');
    }

    public function isOperational(): bool
    {
        return $this->is_active
            && $this->user
            && $this->user->is_active !== false
            && $this->user->role === 'sales_agent';
    }

    public function name(): string
    {
        return $this->user?->name ?: ('Agent #' . $this->id);
    }
}
