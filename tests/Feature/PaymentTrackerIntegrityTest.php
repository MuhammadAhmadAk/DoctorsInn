<?php

namespace Tests\Feature;

use App\Mail\PaymentConfirmationMail;
use App\Models\Commission;
use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Order;
use App\Models\SalesAgent;
use App\Models\User;
use App\Services\CouponService;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class PaymentTrackerIntegrityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
    }

    protected function makeStudent(string $email = 'tracker-student@example.com'): User
    {
        return User::factory()->create([
            'name' => 'Tracker Student',
            'email' => $email,
            'role' => 'student',
        ]);
    }

    protected function makeCourse(string $slug = 'tracker-integrity-course'): Course
    {
        return Course::create([
            'slug' => $slug,
            'title' => 'Tracker Integrity Course',
            'price' => 'Rs. 5,000',
            'is_active' => true,
        ]);
    }

    protected function makeOrder(User $student, Course $course, array $overrides = []): Order
    {
        return Order::create(array_merge([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'reference' => 'ORD-TRK-' . strtoupper(uniqid()),
            'amount' => 500000,
            'original_amount' => 500000,
            'discount_amount' => 0,
            'currency' => 'PKR',
            'status' => Order::STATUS_PENDING,
            'gateway' => 'safepay',
            'gateway_tracker' => 'trk_' . strtolower(uniqid()),
            'payer_name' => $student->name,
            'payer_email' => $student->email,
        ], $overrides));
    }

    /**
     * @return array{0: Order, 1: Coupon}
     */
    protected function makeCouponOrder(User $student, Course $course): array
    {
        $agentUser = User::factory()->create([
            'name' => 'Tracker Agent',
            'email' => 'tracker-agent-' . strtolower(uniqid()) . '@example.com',
            'role' => 'sales_agent',
        ]);

        $agent = SalesAgent::create([
            'user_id' => $agentUser->id,
            'commission_rate' => 10,
            'is_active' => true,
        ]);

        $coupon = Coupon::create([
            'sales_agent_id' => $agent->id,
            'code' => 'TRACK20',
            'discount_type' => Coupon::TYPE_PERCENTAGE,
            'value' => 20,
            'per_student_limit' => 1,
            'is_active' => true,
        ]);

        $order = $this->makeOrder($student, $course, [
            'amount' => 400000,
            'original_amount' => 500000,
            'discount_amount' => 100000,
            'coupon_id' => $coupon->id,
            'coupon_code' => $coupon->code,
            'sales_agent_id' => $agent->id,
        ]);

        app(CouponService::class)->reserve($coupon, $order, $student, [
            'original_paisa' => 500000,
            'discount_paisa' => 100000,
            'final_paisa' => 400000,
        ]);

        return [$order, $coupon];
    }

    public function test_correct_amount_and_currency_marks_order_paid_and_enrolls_student(): void
    {
        $student = $this->makeStudent();
        $course = $this->makeCourse();
        $order = $this->makeOrder($student, $course);

        $paid = app(PaymentService::class)->applyTracker($order, [
            'state' => 'TRACKER_ENDED',
            'amount' => 500000,
            'currency' => 'PKR',
        ]);

        $this->assertTrue($paid);
        $this->assertSame(Order::STATUS_PAID, $order->fresh()->status);
        $this->assertNotNull($order->fresh()->paid_at);
        $this->assertSame(1, Enrollment::count());
        Mail::assertSent(PaymentConfirmationMail::class, 1);
    }

    public function test_null_missing_or_invalid_amount_is_rejected(): void
    {
        $payments = app(PaymentService::class);

        foreach ([
            ['state' => 'TRACKER_ENDED', 'amount' => null, 'currency' => 'PKR'],
            ['state' => 'TRACKER_ENDED', 'currency' => 'PKR'],
            ['state' => 'TRACKER_ENDED', 'amount' => '500000.00', 'currency' => 'PKR'],
            ['state' => 'TRACKER_ENDED', 'amount' => 500000.5, 'currency' => 'PKR'],
        ] as $tracker) {
            $student = $this->makeStudent('invalid-amount-' . strtolower(uniqid()) . '@example.com');
            $course = $this->makeCourse('invalid-amount-' . strtolower(uniqid()));
            $order = $this->makeOrder($student, $course);

            $this->assertFalse($payments->applyTracker($order, $tracker));
            $this->assertSame(Order::STATUS_FAILED, $order->fresh()->status);
            $this->assertNotNull($order->fresh()->failure_reason);
        }

        $this->assertSame(0, Enrollment::count());
        $this->assertSame(0, Commission::count());
        Mail::assertNothingSent();
    }

    public function test_mismatched_amount_is_rejected(): void
    {
        $student = $this->makeStudent();
        $course = $this->makeCourse();
        $order = $this->makeOrder($student, $course);

        $paid = app(PaymentService::class)->applyTracker($order, [
            'state' => 'TRACKER_ENDED',
            'amount' => 499999,
            'currency' => 'PKR',
        ]);

        $this->assertFalse($paid);
        $this->assertSame(Order::STATUS_FAILED, $order->fresh()->status);
        $this->assertSame(0, Enrollment::count());
        $this->assertSame(0, Commission::count());
        Mail::assertNothingSent();
    }

    public function test_missing_or_mismatched_currency_is_rejected(): void
    {
        $payments = app(PaymentService::class);

        foreach ([
            ['state' => 'TRACKER_ENDED', 'amount' => 500000],
            ['state' => 'TRACKER_ENDED', 'amount' => 500000, 'currency' => null],
            ['state' => 'TRACKER_ENDED', 'amount' => 500000, 'currency' => ''],
            ['state' => 'TRACKER_ENDED', 'amount' => 500000, 'currency' => 'USD'],
            ['state' => 'TRACKER_ENDED', 'amount' => 500000, 'currency' => 'PK'],
        ] as $tracker) {
            $student = $this->makeStudent('invalid-currency-' . strtolower(uniqid()) . '@example.com');
            $course = $this->makeCourse('invalid-currency-' . strtolower(uniqid()));
            $order = $this->makeOrder($student, $course);

            $this->assertFalse($payments->applyTracker($order, $tracker));
            $this->assertSame(Order::STATUS_FAILED, $order->fresh()->status);
            $this->assertNotNull($order->fresh()->failure_reason);
        }

        $this->assertSame(0, Enrollment::count());
        $this->assertSame(0, Commission::count());
        Mail::assertNothingSent();
    }

    public function test_invalid_tracker_has_no_paid_side_effects_and_releases_coupon(): void
    {
        Log::spy();

        $student = $this->makeStudent();
        $course = $this->makeCourse();
        [$order, $coupon] = $this->makeCouponOrder($student, $course);

        $paid = app(PaymentService::class)->applyTracker($order, [
            'state' => 'TRACKER_ENDED',
            'amount' => 400000,
            'currency' => 'USD',
        ]);

        $this->assertFalse($paid);
        $order->refresh();
        $this->assertSame(Order::STATUS_FAILED, $order->status);
        $this->assertNull($order->paid_at);
        $this->assertSame(CouponUsage::STATUS_RELEASED, CouponUsage::where('order_id', $order->id)->first()->status);
        $this->assertSame(0, Enrollment::count());
        $this->assertSame(0, Commission::count());
        Mail::assertNothingSent();

        Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context) {
            return $message === 'Safepay tracker rejected'
                && ($context['reason'] ?? null) === 'currency_mismatch'
                && ($context['expected_amount'] ?? null) === 400000
                && ($context['received_amount'] ?? null) === 400000
                && ($context['expected_currency'] ?? null) === 'PKR'
                && ($context['received_currency'] ?? null) === 'USD'
                && ! array_key_exists('raw', $context);
        })->once();
    }

    public function test_already_paid_order_remains_paid_after_invalid_late_tracker(): void
    {
        $student = $this->makeStudent();
        $course = $this->makeCourse();
        [$order, $coupon] = $this->makeCouponOrder($student, $course);
        $payments = app(PaymentService::class);

        $this->assertTrue($payments->applyTracker($order, [
            'state' => 'TRACKER_ENDED',
            'amount' => 400000,
            'currency' => 'PKR',
        ]));

        $order->refresh();
        $paidAt = $order->paid_at?->toDateTimeString();
        $usage = CouponUsage::where('order_id', $order->id)->firstOrFail();
        $redeemedAt = $usage->redeemed_at?->toDateTimeString();
        $commissionId = Commission::firstOrFail()->id;

        foreach ([
            ['state' => 'TRACKER_ENDED', 'amount' => null, 'currency' => 'PKR'],
            ['state' => 'TRACKER_ENDED', 'amount' => 400000],
            ['state' => 'TRACKER_ENDED', 'amount' => 400000, 'currency' => 'USD'],
            ['state' => 'TRACKER_ENDED', 'amount' => 100, 'currency' => 'PKR'],
        ] as $tracker) {
            $this->assertTrue($payments->applyTracker($order->fresh(), $tracker));
        }

        $order->refresh();
        $this->assertSame(Order::STATUS_PAID, $order->status);
        $this->assertSame($paidAt, $order->paid_at?->toDateTimeString());
        $this->assertNull($order->failure_reason);
        $this->assertSame(CouponUsage::STATUS_REDEEMED, $usage->fresh()->status);
        $this->assertSame($redeemedAt, $usage->fresh()->redeemed_at?->toDateTimeString());
        $this->assertSame(1, Enrollment::count());
        $this->assertSame(1, Commission::count());
        $this->assertSame($commissionId, Commission::firstOrFail()->id);
        Mail::assertSent(PaymentConfirmationMail::class, 1);
        Mail::assertSentCount(1);
    }
}
