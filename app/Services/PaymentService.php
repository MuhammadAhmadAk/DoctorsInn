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
        protected CommissionService $commissions,
        protected PaymentConfirmationMailer $paymentEmails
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
        if (! $user->isAccountActive()) {
            throw ValidationException::withMessages([
                'account' => 'This student account is no longer active.',
            ]);
        }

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
            $this->paymentEmails->sendForOrder($order);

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
            $rejection = $this->validatePaidTracker($order, $tracker);

            if ($rejection !== null) {
                return $this->rejectPaidTracker($order, $state, $rejection);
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

                $this->paymentEmails->prepare($locked);
                $locked->status = Order::STATUS_PAID;
                $locked->paid_at = now();
                $locked->failure_reason = null;
                $locked->save();

                $this->coupons->markRedeemed($locked);
                $this->commissions->createForPaidOrder($locked);

                if ($locked->user && $locked->course && $locked->user->isAccountActive()) {
                    $this->enrollments->enroll($locked->user, $locked->course, 'safepay', $locked);
                }

                return true;
            });

            $order->refresh();

            if ($paid) {
                $this->paymentEmails->sendForOrder($order);
            }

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

    /**
     * @return array{reason: string, failure_reason: string, expected_amount: ?int, received_amount: mixed, expected_currency: ?string, received_currency: mixed}|null
     */
    protected function validatePaidTracker(Order $order, array $tracker): ?array
    {
        $expectedAmount = $this->normalizeMinorAmount($order->amount);
        $receivedAmount = $this->normalizeMinorAmount($tracker['amount'] ?? null);
        $expectedCurrency = $this->normalizeCurrency($order->currency);
        $receivedCurrency = $this->normalizeCurrency($tracker['currency'] ?? null);

        $diagnostics = [
            'expected_amount' => $expectedAmount,
            'received_amount' => $this->diagnosticValue($tracker['amount'] ?? null),
            'expected_currency' => $expectedCurrency,
            'received_currency' => $this->diagnosticValue($tracker['currency'] ?? null),
        ];

        if ($expectedAmount === null || $expectedAmount <= 0) {
            return array_merge($diagnostics, [
                'reason' => 'invalid_order_amount',
                'failure_reason' => 'Order payment amount was invalid.',
            ]);
        }

        if ($receivedAmount === null) {
            return array_merge($diagnostics, [
                'reason' => 'missing_or_invalid_amount',
                'failure_reason' => 'Paid amount was missing or invalid.',
            ]);
        }

        if ($receivedAmount !== $expectedAmount) {
            return array_merge($diagnostics, [
                'reason' => 'amount_mismatch',
                'failure_reason' => 'Paid amount did not match the order amount.',
            ]);
        }

        if ($expectedCurrency === null) {
            return array_merge($diagnostics, [
                'reason' => 'invalid_order_currency',
                'failure_reason' => 'Order currency was invalid.',
            ]);
        }

        if ($receivedCurrency === null) {
            return array_merge($diagnostics, [
                'reason' => 'missing_or_invalid_currency',
                'failure_reason' => 'Paid currency was missing or invalid.',
            ]);
        }

        if ($receivedCurrency !== $expectedCurrency) {
            return array_merge($diagnostics, [
                'reason' => 'currency_mismatch',
                'failure_reason' => 'Paid currency did not match the order currency.',
            ]);
        }

        return null;
    }

    /**
     * @param  array{reason: string, failure_reason: string, expected_amount: ?int, received_amount: mixed, expected_currency: ?string, received_currency: mixed}  $rejection
     */
    protected function rejectPaidTracker(Order $order, ?string $state, array $rejection): bool
    {
        $rejectedIsPaid = DB::transaction(function () use ($order, $state, $rejection) {
            $locked = Order::query()->lockForUpdate()->find($order->id);

            if (! $locked) {
                return false;
            }

            $context = [
                'order' => $locked->reference,
                'reason' => $rejection['reason'],
                'expected_amount' => $rejection['expected_amount'],
                'received_amount' => $rejection['received_amount'],
                'expected_currency' => $rejection['expected_currency'],
                'received_currency' => $rejection['received_currency'],
            ];

            if ($locked->isPaid()) {
                Log::warning('Ignored invalid Safepay tracker for an already paid order', $context);

                return true;
            }

            $locked->update([
                'gateway_state' => $state,
                'status' => Order::STATUS_FAILED,
                'failure_reason' => $rejection['failure_reason'],
            ]);
            $this->coupons->release($locked);

            Log::warning('Safepay tracker rejected', $context);

            return false;
        });

        $order->refresh();

        return $rejectedIsPaid;
    }

    protected function normalizeMinorAmount(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }

        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        if ($value === '' || ! ctype_digit($value)) {
            return null;
        }

        $max = (string) PHP_INT_MAX;

        if (strlen($value) > strlen($max) || (strlen($value) === strlen($max) && strcmp($value, $max) > 0)) {
            return null;
        }

        return (int) $value;
    }

    protected function normalizeCurrency(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $currency = strtoupper(trim($value));

        return preg_match('/^[A-Z]{3}$/', $currency) === 1 ? $currency : null;
    }

    protected function diagnosticValue(mixed $value): mixed
    {
        if ($value === null || is_int($value) || is_bool($value) || is_float($value)) {
            return $value;
        }

        if (is_string($value)) {
            return Str::limit($value, 32, '...');
        }

        return gettype($value);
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
