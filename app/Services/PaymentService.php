<?php

namespace App\Services;

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class PaymentService
{
    public function __construct(
        protected SafepayService $safepay,
        protected EnrollmentService $enrollments,
        protected CouponService $coupons,
        protected CommissionService $commissions
    ) {
    }

    /**
     * Create a local order, a Safepay payment session and return the hosted
     * checkout URL the student must be redirected to.
     *
     * @return array{0: Order, 1: string}
     */
    public function startCheckout(User $user, Course $course, array $payer = [], ?string $couponCode = null): array
    {
        $originalPaisa = $course->priceInPaisa();
        $normalizedCoupon = $this->coupons->normalizeCode($couponCode);

        if ($normalizedCoupon !== '') {
            $order = DB::transaction(function () use ($user, $course, $payer, $originalPaisa, $normalizedCoupon) {
                $coupon = $this->coupons->findForUpdate($normalizedCoupon);

                if (! $coupon) {
                    throw ValidationException::withMessages([
                        'coupon_code' => 'This coupon code does not exist.',
                    ]);
                }

                $calc = $this->coupons->calculate($coupon, $user, $originalPaisa);

                $order = Order::create([
                    'user_id' => $user->id,
                    'course_id' => $course->id,
                    'reference' => $this->nextReference(),
                    'amount' => $calc['final_paisa'],
                    'original_amount' => $calc['original_paisa'],
                    'discount_amount' => $calc['discount_paisa'],
                    'coupon_id' => $coupon->id,
                    'coupon_code' => $coupon->code,
                    'sales_agent_id' => $coupon->sales_agent_id,
                    'currency' => 'PKR',
                    'status' => Order::STATUS_PENDING,
                    'gateway' => 'safepay',
                    'payer_name' => $payer['name'] ?? $user->name,
                    'payer_email' => $payer['email'] ?? $user->email,
                    'payer_phone' => $payer['phone'] ?? $user->phone,
                ]);

                $this->coupons->reserve($coupon, $order, $user, $calc);

                return $order;
            });
        } else {
            $order = Order::create([
                'user_id' => $user->id,
                'course_id' => $course->id,
                'reference' => $this->nextReference(),
                'amount' => $originalPaisa,
                'original_amount' => $originalPaisa,
                'discount_amount' => 0,
                'currency' => 'PKR',
                'status' => Order::STATUS_PENDING,
                'gateway' => 'safepay',
                'payer_name' => $payer['name'] ?? $user->name,
                'payer_email' => $payer['email'] ?? $user->email,
                'payer_phone' => $payer['phone'] ?? $user->phone,
            ]);
        }

        try {
            $tracker = $this->safepay->createTracker($order->amount, $order->reference);

            $tbt = $this->safepay->createPassport();

            $order->update([
                'gateway_tracker' => $tracker['tracker'],
                'gateway_state' => $tracker['state'],
            ]);

            $url = $this->safepay->checkoutUrl(
                $tracker['tracker'],
                $tbt,
                route('checkout.callback', ['reference' => $order->reference]),
                route('checkout.cancel', ['reference' => $order->reference])
            );

            return [$order, $url];
        } catch (Throwable $e) {
            DB::transaction(function () use ($order, $e) {
                $locked = Order::query()->lockForUpdate()->find($order->id);

                if (! $locked || $locked->status !== Order::STATUS_PENDING) {
                    return;
                }

                $locked->update([
                    'status' => Order::STATUS_FAILED,
                    'failure_reason' => Str::limit($e->getMessage(), 250),
                ]);

                $this->coupons->release($locked);
            });

            $order->refresh();

            Log::warning('Safepay checkout could not be started', [
                'order' => $order->reference,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /**
     * Ask Safepay for the authoritative status and apply it locally.
     */
    public function refresh(Order $order): string
    {
        if ($order->isPaid()) {
            return Order::STATUS_PAID;
        }

        if (! $order->gateway_tracker) {
            return $order->status;
        }

        $tracker = $this->safepay->fetchTracker($order->gateway_tracker);

        return $this->applyTracker($order, $tracker);
    }

    /**
     * @return bool true when the order is paid
     */
    public function applyTracker(Order $order, array $tracker): bool
    {
        $state = $tracker['state'] ?? null;

        if ($state === 'TRACKER_ENDED') {
            if ($tracker['amount'] !== null && (int) $tracker['amount'] !== (int) $order->amount) {
                $mismatchIsPaid = DB::transaction(function () use ($order, $state, $tracker) {
                    $locked = Order::query()->lockForUpdate()->find($order->id);

                    if (! $locked) {
                        return false;
                    }

                    if ($locked->isPaid()) {
                        Log::warning('Ignored Safepay amount mismatch for an already paid order', [
                            'order' => $locked->reference,
                            'expected' => $locked->amount,
                            'received' => $tracker['amount'],
                        ]);

                        return true;
                    }

                    $locked->update([
                        'gateway_state' => $state,
                        'status' => Order::STATUS_FAILED,
                        'failure_reason' => 'Paid amount did not match the order amount.',
                    ]);
                    $this->coupons->release($locked);

                    Log::warning('Safepay amount mismatch', [
                        'order' => $locked->reference,
                        'expected' => $locked->amount,
                        'received' => $tracker['amount'],
                    ]);

                    return false;
                });

                $order->refresh();

                return $mismatchIsPaid;
            }

            $paid = DB::transaction(function () use ($order, $state) {
                $locked = Order::query()->lockForUpdate()->find($order->id);

                if (! $locked) {
                    return false;
                }

                $locked->gateway_state = $state;

                if ($locked->isPaid()) {
                    $locked->save();
                    $this->coupons->markRedeemed($locked);
                    $this->commissions->createForPaidOrder($locked);

                    return true;
                }

                $locked->status = Order::STATUS_PAID;
                $locked->paid_at = now();
                $locked->failure_reason = null;
                $locked->save();

                $this->coupons->markRedeemed($locked);
                $this->commissions->createForPaidOrder($locked);

                if ($locked->user && $locked->course) {
                    $this->enrollments->enroll($locked->user, $locked->course, 'safepay', $locked);
                }

                return true;
            });

            $order->refresh();

            return $paid;
        }

        if (in_array($state, ['TRACKER_CANCELLED', 'TRACKER_EXPIRED'], true)) {
            DB::transaction(function () use ($order, $state) {
                $locked = Order::query()->lockForUpdate()->find($order->id);

                if (! $locked) {
                    return;
                }

                if (in_array($locked->status, [Order::STATUS_PAID, Order::STATUS_FAILED], true)) {
                    if ($locked->isPaid()) {
                        Log::warning('Ignored late Safepay cancellation for an already paid order', [
                            'order' => $locked->reference,
                            'state' => $state,
                        ]);
                    }

                    return;
                }

                if ($locked->status === Order::STATUS_PENDING) {
                    $locked->update([
                        'gateway_state' => $state,
                        'status' => Order::STATUS_CANCELLED,
                    ]);
                    $this->coupons->release($locked);

                    return;
                }

                $locked->update(['gateway_state' => $state]);
            });

            $order->refresh();

            return false;
        }

        DB::transaction(function () use ($order, $state) {
            $locked = Order::query()->lockForUpdate()->find($order->id);

            if (! $locked || $locked->status !== Order::STATUS_PENDING) {
                return;
            }

            $locked->update(['gateway_state' => $state]);
        });

        $order->refresh();

        return false;
    }

    public function markCancelled(?Order $order): void
    {
        if (! $order) {
            return;
        }

        DB::transaction(function () use ($order) {
            $locked = Order::query()->lockForUpdate()->find($order->id);

            if (! $locked || $locked->status !== Order::STATUS_PENDING) {
                return;
            }

            $locked->update(['status' => Order::STATUS_CANCELLED]);
            $this->coupons->release($locked);
        });

        $order->refresh();
    }

    public function findOpenOrder(User $user, Course $course): ?Order
    {
        return Order::query()
            ->where('user_id', $user->id)
            ->where('course_id', $course->id)
            ->where('status', Order::STATUS_PENDING)
            ->where('created_at', '>=', now()->subHours(CouponService::RESERVATION_TTL_HOURS))
            ->latest()
            ->first();
    }

    public function latestEnrollmentSource(User $user, Course $course): ?Enrollment
    {
        return Enrollment::query()
            ->where('user_id', $user->id)
            ->where('course_id', $course->id)
            ->latest()
            ->first();
    }

    protected function nextReference(): string
    {
        do {
            $reference = 'ORD-' . strtoupper(Str::random(10));
        } while (Order::where('reference', $reference)->exists());

        return $reference;
    }
}
