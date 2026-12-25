<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Coupon extends Model
{
    public const TYPE_PERCENTAGE = 'percentage';
    public const TYPE_FIXED = 'fixed';

    protected $fillable = [
        'sales_agent_id', 'code', 'discount_type', 'value',
        'min_order_amount', 'max_discount_amount', 'starts_at', 'expires_at',
        'usage_limit', 'per_student_limit', 'is_active', 'created_by',
    ];

    protected $casts = [
        'value' => 'decimal:2',
        'min_order_amount' => 'decimal:2',
        'max_discount_amount' => 'decimal:2',
        'starts_at' => 'datetime',
        'expires_at' => 'datetime',
        'usage_limit' => 'integer',
        'per_student_limit' => 'integer',
        'is_active' => 'boolean',
    ];

    public function salesAgent(): BelongsTo
    {
        return $this->belongsTo(SalesAgent::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function usages(): HasMany
    {
        return $this->hasMany(CouponUsage::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function isPercentage(): bool
    {
        return $this->discount_type === self::TYPE_PERCENTAGE;
    }

    public function typeLabel(): string
    {
        return $this->isPercentage() ? 'Percentage' : 'Fixed';
    }

    public function valueLabel(): string
    {
        if ($this->isPercentage()) {
            return rtrim(rtrim(number_format((float) $this->value, 2, '.', ''), '0'), '.') . '%';
        }

        return 'Rs ' . number_format((float) $this->value, 2);
    }
}
