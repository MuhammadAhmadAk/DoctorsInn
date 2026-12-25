<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SalesPayout extends Model
{
    public const METHODS = [
        'bank_transfer' => 'Bank Transfer',
        'easypaisa' => 'Easypaisa',
        'jazzcash' => 'JazzCash',
        'cash' => 'Cash',
        'other' => 'Other',
    ];

    protected $fillable = [
        'sales_agent_id', 'amount', 'method', 'transaction_reference',
        'payout_date', 'notes', 'recorded_by',
    ];

    protected $casts = [
        'amount' => 'integer',
        'payout_date' => 'date',
    ];

    public function salesAgent(): BelongsTo
    {
        return $this->belongsTo(SalesAgent::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function commissions(): HasMany
    {
        return $this->hasMany(Commission::class, 'payout_id');
    }

    public function amountLabel(): string
    {
        return 'Rs ' . number_format($this->amount / 100, 2);
    }

    public function methodLabel(): string
    {
        return self::METHODS[$this->method] ?? ucfirst(str_replace('_', ' ', (string) $this->method));
    }
}
