<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CommissionAdjustment extends Model
{
    public const TYPE_DEBIT = 'debit';

    protected $fillable = [
        'sales_agent_id', 'commission_id', 'payout_id', 'type', 'amount', 'reason', 'created_by',
    ];

    protected $casts = [
        'amount' => 'integer',
    ];

    public function salesAgent(): BelongsTo
    {
        return $this->belongsTo(SalesAgent::class);
    }

    public function commission(): BelongsTo
    {
        return $this->belongsTo(Commission::class);
    }

    public function payout(): BelongsTo
    {
        return $this->belongsTo(SalesPayout::class, 'payout_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function amountLabel(): string
    {
        return 'Rs ' . number_format($this->amount / 100, 2);
    }
}
