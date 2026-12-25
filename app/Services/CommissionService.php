<?php

namespace App\Services;

use App\Models\Commission;
use App\Models\CommissionAdjustment;
use App\Models\Order;
use App\Models\SalesAgent;
use App\Models\SalesPayout;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class CommissionService
{
    /**
     * Create the pending commission ledger row once a payment is confirmed.
     * Idempotent: a unique order_id constraint and existence check prevent
     * duplicate commissions from retries, callbacks or webhooks.
     */
    public function createForPaidOrder(Order $order): ?Commission
    {
        if (! $order->coupon_id || ! $order->sales_agent_id || $order->amount <= 0) {
            return null;
        }

        $existing = Commission::query()->where('order_id', $order->id)->first();
        if ($existing) {
            return $existing;
        }

        $agent = SalesAgent::query()->find($order->sales_agent_id);
        if (! $agent) {
            return null;
        }

        $rate = (float) $agent->commission_rate;
        $basis = (int) $order->amount;
        $amount = (int) round($basis * $rate / 100);

        if ($rate <= 0 || $amount <= 0) {
            return null;
        }

        return Commission::firstOrCreate(
            ['order_id' => $order->id],
            [
                'sales_agent_id' => $agent->id,
                'coupon_id' => $order->coupon_id,
                'user_id' => $order->user_id,
                'payment_reference' => $order->gateway_tracker ?: $order->reference,
                'commission_rate' => number_format($rate, 2, '.', ''),
                'basis_amount' => $basis,
                'commission_amount' => $amount,
                'status' => Commission::STATUS_PENDING,
            ]
        );
    }

    public function approve(Commission $commission, User $actor): Commission
    {
        return DB::transaction(function () use ($commission, $actor) {
            $locked = Commission::query()->lockForUpdate()->findOrFail($commission->id);
            $order = $locked->order;

            if ($locked->status !== Commission::STATUS_PENDING) {
                throw ValidationException::withMessages([
                    'commission' => 'Only pending commissions can be approved.',
                ]);
            }

            if (! $order || $order->status !== Order::STATUS_PAID) {
                throw ValidationException::withMessages([
                    'commission' => 'Only commissions linked to a paid order can be approved.',
                ]);
            }

            $locked->update([
                'status' => Commission::STATUS_APPROVED,
                'reviewed_by' => $actor->id,
                'reviewed_at' => now(),
                'rejection_reason' => null,
            ]);

            return $locked->fresh();
        });
    }

    public function reject(Commission $commission, User $actor, string $reason): Commission
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => 'A rejection reason is required.',
            ]);
        }

        return DB::transaction(function () use ($commission, $actor, $reason) {
            $locked = Commission::query()->lockForUpdate()->findOrFail($commission->id);

            if ($locked->status !== Commission::STATUS_PENDING) {
                throw ValidationException::withMessages([
                    'commission' => 'Only pending commissions can be rejected.',
                ]);
            }

            $locked->update([
                'status' => Commission::STATUS_REJECTED,
                'reviewed_by' => $actor->id,
                'reviewed_at' => now(),
                'rejection_reason' => mb_substr($reason, 0, 255),
            ]);

            return $locked->fresh();
        });
    }

    /**
     * Reverse a commission without deleting the ledger row or its payout link.
     * The original status, payout and amounts remain auditable via timestamps
     * and the reversal reason.
     */
    public function reverse(Commission $commission, User $actor, string $reason): Commission
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => 'A reversal reason is required.',
            ]);
        }

        return DB::transaction(function () use ($commission, $actor, $reason) {
            $locked = Commission::query()->lockForUpdate()->findOrFail($commission->id);

            if (! in_array($locked->status, [Commission::STATUS_PENDING, Commission::STATUS_APPROVED, Commission::STATUS_PAID], true)) {
                throw ValidationException::withMessages([
                    'commission' => 'This commission cannot be reversed from its current status.',
                ]);
            }

            $previousStatus = $locked->status;

            $locked->update([
                'status' => Commission::STATUS_REVERSED,
                'reversed_from_status' => $previousStatus,
                'reversed_by' => $actor->id,
                'reversed_at' => now(),
                'reversal_reason' => mb_substr($reason, 0, 255),
            ]);

            // A commission reversed after payout was already paid out in cash.
            // Keep the original payout untouched and record a separate debit
            // adjustment so balances and reports reflect the clawback.
            if ($previousStatus === Commission::STATUS_PAID) {
                CommissionAdjustment::firstOrCreate(
                    ['commission_id' => $locked->id],
                    [
                        'sales_agent_id' => $locked->sales_agent_id,
                        'payout_id' => $locked->payout_id,
                        'type' => CommissionAdjustment::TYPE_DEBIT,
                        'amount' => $locked->commission_amount,
                        'reason' => mb_substr($reason, 0, 255),
                        'created_by' => $actor->id,
                    ]
                );
            }

            return $locked->fresh();
        });
    }

    /**
     * Mark selected approved commissions as paid and record one payout.
     *
     * @param  array<int, int>  $commissionIds
     */
    public function recordPayout(
        SalesAgent $agent,
        array $commissionIds,
        string $payoutDate,
        string $method,
        ?string $transactionReference,
        ?string $notes,
        User $actor
    ): SalesPayout {
        $ids = array_values(array_unique(array_map('intval', $commissionIds)));
        $ids = array_values(array_filter($ids, fn ($id) => $id > 0));

        if (! $ids) {
            throw ValidationException::withMessages([
                'commission_ids' => 'Select at least one approved commission to pay.',
            ]);
        }

        return DB::transaction(function () use ($agent, $ids, $payoutDate, $method, $transactionReference, $notes, $actor) {
            $commissions = Commission::query()
                ->whereIn('id', $ids)
                ->where('sales_agent_id', $agent->id)
                ->lockForUpdate()
                ->get();

            if ($commissions->count() !== count($ids)) {
                throw ValidationException::withMessages([
                    'commission_ids' => 'One or more selected commissions do not belong to this agent.',
                ]);
            }

            if ($commissions->contains(fn (Commission $c) => $c->status !== Commission::STATUS_APPROVED)) {
                throw ValidationException::withMessages([
                    'commission_ids' => 'Only approved commissions that have not been paid can be included in a payout.',
                ]);
            }

            $total = (int) $commissions->sum('commission_amount');
            if ($total <= 0) {
                throw ValidationException::withMessages([
                    'commission_ids' => 'The selected commissions have no payable amount.',
                ]);
            }

            $payout = SalesPayout::create([
                'sales_agent_id' => $agent->id,
                'amount' => $total,
                'method' => $method,
                'transaction_reference' => $transactionReference ?: null,
                'payout_date' => $payoutDate,
                'notes' => $notes ?: null,
                'recorded_by' => $actor->id,
            ]);

            $updated = Commission::query()
                ->whereIn('id', $ids)
                ->where('status', Commission::STATUS_APPROVED)
                ->update([
                    'status' => Commission::STATUS_PAID,
                    'payout_id' => $payout->id,
                    'paid_at' => now(),
                    'updated_at' => now(),
                ]);

            if ($updated !== count($ids)) {
                throw new RuntimeException('Commission payout could not be completed safely. Please retry.');
            }

            return $payout;
        });
    }
}
