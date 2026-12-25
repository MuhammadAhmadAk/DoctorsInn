<?php

namespace App\Services;

use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class CouponService
{
    public const RESERVATION_TTL_HOURS = 2;

    public function normalizeCode(?string $code): string
    {
        return strtoupper(trim((string) $code));
    }

    public function findForUpdate(string $code): ?Coupon
    {
        return Coupon::query()
            ->where('code', $this->normalizeCode($code))
            ->lockForUpdate()
            ->first();
    }

    /**
     * Validate a coupon for a student and calculate the payable amount.
     *
     * @return array{coupon: Coupon, original_paisa: int, discount_paisa: int, final_paisa: int}
     */
    public function validateCode(string $code, User $user, int $originalPaisa): array
    {
        $coupon = Coupon::query()
            ->where('code', $this->normalizeCode($code))
            ->first();

        if (! $coupon) {
            throw ValidationException::withMessages([
                'coupon_code' => 'This coupon code does not exist.',
            ]);
        }

        return $this->calculate($coupon, $user, $originalPaisa);
    }

    /**
     * Validate an already-locked coupon row. When called inside a transaction
     * that holds a lock on the coupon row, usage counts are serialized.
     *
     * @return array{coupon: Coupon, original_paisa: int, discount_paisa: int, final_paisa: int}
     */
    public function calculate(Coupon $coupon, User $user, int $originalPaisa): array
    {
        $fail = function (string $message): void {
            throw ValidationException::withMessages(['coupon_code' => $message]);
        };

        if (! $coupon->is_active) {
            $fail('This coupon is currently inactive.');
        }

        $now = Carbon::now();

        if ($coupon->starts_at && $coupon->starts_at->isAfter($now)) {
            $fail('This coupon is not active yet.');
        }

        if ($coupon->expires_at && $coupon->expires_at->lessThanOrEqualTo($now)) {
            $fail('This coupon has expired.');
        }

        $coupon->loadMissing('salesAgent.user');

        if (! $coupon->salesAgent || ! $coupon->salesAgent->isOperational()) {
            $fail('This coupon is not available because its sales agent is inactive.');
        }

        if ($originalPaisa <= 0) {
            $fail('Coupons can only be applied to paid courses.');
        }

        $minPaisa = $this->pkrToPaisa($coupon->min_order_amount);
        if ($coupon->min_order_amount !== null && $originalPaisa < $minPaisa) {
            $fail('This coupon requires a minimum course fee of Rs ' . number_format($minPaisa / 100, 2) . '.');
        }

        if ($this->usageCount($coupon) >= ($coupon->usage_limit ?? PHP_INT_MAX)) {
            $fail('This coupon has reached its maximum usage limit.');
        }

        $perStudentLimit = $coupon->per_student_limit ?? 1;
        if ($this->studentUsageCount($coupon, $user) >= $perStudentLimit) {
            $fail('You have already reached the usage limit for this coupon.');
        }

        if ($coupon->isPercentage()) {
            $discount = (int) floor($originalPaisa * ((float) $coupon->value) / 100);
            if ($coupon->max_discount_amount !== null) {
                $discount = min($discount, $this->pkrToPaisa($coupon->max_discount_amount));
            }
        } else {
            $discount = $this->pkrToPaisa($coupon->value);
        }

        $discount = max(0, min($discount, $originalPaisa));

        if ($discount <= 0) {
            $fail('This coupon does not provide a valid discount.');
        }

        if ($discount >= $originalPaisa) {
            $fail('This coupon discount cannot cover the full course fee.');
        }

        return [
            'coupon' => $coupon,
            'original_paisa' => $originalPaisa,
            'discount_paisa' => $discount,
            'final_paisa' => $originalPaisa - $discount,
        ];
    }

    /**
     * @param  array{coupon: Coupon, original_paisa: int, discount_paisa: int, final_paisa: int}  $calc
     */
    public function reserve(Coupon $coupon, Order $order, User $user, array $calc): CouponUsage
    {
        return CouponUsage::create([
            'coupon_id' => $coupon->id,
            'order_id' => $order->id,
            'user_id' => $user->id,
            'sales_agent_id' => $coupon->sales_agent_id,
            'status' => CouponUsage::STATUS_RESERVED,
            'original_amount' => $calc['original_paisa'],
            'discount_amount' => $calc['discount_paisa'],
            'final_amount' => $calc['final_paisa'],
        ]);
    }

    public function markRedeemed(Order $order): void
    {
        CouponUsage::query()
            ->where('order_id', $order->id)
            ->whereIn('status', [CouponUsage::STATUS_RESERVED, CouponUsage::STATUS_RELEASED])
            ->update([
                'status' => CouponUsage::STATUS_REDEEMED,
                'redeemed_at' => now(),
                'released_at' => null,
                'updated_at' => now(),
            ]);
    }

    public function release(Order $order): void
    {
        CouponUsage::query()
            ->where('order_id', $order->id)
            ->where('status', CouponUsage::STATUS_RESERVED)
            ->update([
                'status' => CouponUsage::STATUS_RELEASED,
                'released_at' => now(),
                'updated_at' => now(),
            ]);
    }

    public function usageCount(Coupon $coupon): int
    {
        return $this->activeUsageQuery($coupon)->count();
    }

    public function studentUsageCount(Coupon $coupon, User $user): int
    {
        return $this->activeUsageQuery($coupon)->where('user_id', $user->id)->count();
    }

    protected function activeUsageQuery(Coupon $coupon)
    {
        $cutoff = now()->subHours(self::RESERVATION_TTL_HOURS);

        return CouponUsage::query()
            ->where('coupon_id', $coupon->id)
            ->where(function ($query) use ($cutoff) {
                $query->where('status', CouponUsage::STATUS_REDEEMED)
                    ->orWhere(function ($reserved) use ($cutoff) {
                        $reserved->where('status', CouponUsage::STATUS_RESERVED)
                            ->where('created_at', '>=', $cutoff);
                    });
            });
    }

    protected function pkrToPaisa(mixed $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }
}
