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
use App\Services\PaymentConfirmationMailer;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\Concerns\RbacTestHelpers;
use Tests\TestCase;

class PaymentReceiptEmailTest extends TestCase
{
    use RefreshDatabase;
    use RbacTestHelpers;

    protected function makeStudent(string $name = 'Ayesha Khan', string $email = 'ayesha@example.com'): User
    {
        return User::factory()->create([
            'name' => $name,
            'email' => $email,
            'role' => 'student',
        ]);
    }

    protected function makeOrder(User $student, Course $course, array $overrides = []): Order
    {
        $amount = array_key_exists('amount', $overrides) ? (int) $overrides['amount'] : 400000;
        $original = array_key_exists('original_amount', $overrides) ? (int) $overrides['original_amount'] : 500000;
        $discount = array_key_exists('discount_amount', $overrides) ? (int) $overrides['discount_amount'] : 100000;

        return Order::create(array_merge([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'reference' => 'ORD-' . strtoupper(uniqid()),
            'amount' => $amount,
            'original_amount' => $original,
            'discount_amount' => $discount,
            'coupon_code' => 'SAVE20',
            'currency' => 'PKR',
            'status' => Order::STATUS_PENDING,
            'gateway' => 'safepay',
            'gateway_tracker' => 'trk_' . strtolower(uniqid()),
            'payer_name' => $student->name,
            'payer_email' => $student->email,
        ], $overrides));
    }

    protected function makeAgentAndCoupon(string $code = 'DUP20'): array
    {
        $agentUser = User::factory()->create([
            'name' => 'Agent One',
            'email' => 'agent-' . strtolower($code) . '@example.com',
            'role' => 'sales_agent',
        ]);

        $agent = SalesAgent::create([
            'user_id' => $agentUser->id,
            'commission_rate' => 10,
            'is_active' => true,
        ]);

        $coupon = Coupon::create([
            'sales_agent_id' => $agent->id,
            'code' => $code,
            'discount_type' => Coupon::TYPE_PERCENTAGE,
            'value' => 20,
            'per_student_limit' => 1,
            'is_active' => true,
        ]);

        return [$agent, $coupon];
    }

    public function test_paid_tracker_sends_confirmation_email_with_verified_receipt_details(): void
    {
        Mail::fake();

        $student = $this->makeStudent();
        $course = $this->makeCourse('mdcat-email', null, [
            'title' => 'MDCAT Crash Course',
            'price' => 'Rs. 5,000',
            'lessons' => 24,
        ]);
        $order = $this->makeOrder($student, $course, [
            'reference' => 'ORD-EMAIL0001',
            'original_amount' => 500000,
            'discount_amount' => 100000,
            'amount' => 400000,
            'coupon_code' => 'SAVE20',
            'gateway_tracker' => 'trk_email_001',
        ]);

        $paid = app(PaymentService::class)->applyTracker($order, [
            'state' => 'TRACKER_ENDED',
            'amount' => 400000,
            'currency' => 'PKR',
        ]);

        $this->assertTrue($paid);
        $order->refresh();
        $this->assertSame(Order::STATUS_PAID, $order->status);
        $this->assertSame(1, Enrollment::count());

        $receiptUrl = route('student.receipt', ['reference' => 'ORD-EMAIL0001']);
        $downloadUrl = route('student.receipt.download', ['reference' => 'ORD-EMAIL0001']);

        Mail::assertSent(PaymentConfirmationMail::class, function (PaymentConfirmationMail $mail) use ($student, $course, $order, $receiptUrl, $downloadUrl) {
            $html = $mail->render();

            return $mail->hasTo($student->email)
                && $mail->order->is($order)
                && $mail->receiptUrl === $receiptUrl
                && $mail->downloadUrl === $downloadUrl
                && str_contains($mail->subject, 'ORD-EMAIL0001')
                && str_contains($mail->subject, 'DoctorsInnElite')
                && str_contains($html, 'DoctorsInnElite')
                && str_contains($html, 'ORD-EMAIL0001')
                && str_contains($html, $course->title)
                && str_contains($html, 'Rs 5,000.00')
                && str_contains($html, 'Rs 1,000.00')
                && str_contains($html, 'Rs 4,000.00')
                && str_contains($html, 'SAVE20')
                && str_contains($html, 'trk_email_001')
                && str_contains($html, $receiptUrl)
                && str_contains($html, $downloadUrl);
        });
        Mail::assertSentCount(1);

        $state = $order->meta[PaymentConfirmationMailer::META_KEY] ?? [];
        $this->assertSame('sent', $state['status'] ?? null);
    }

    public function test_student_can_view_and_download_only_their_own_paid_receipt(): void
    {
        $owner = $this->makeStudent('Ayesha Khan', 'ayesha@example.com');
        $other = $this->makeStudent('Bilal Ahmed', 'bilal@example.com');
        $course = $this->makeCourse('mdcat-receipt', null, [
            'title' => 'MDCAT Crash Course',
            'price' => 'Rs. 5,000',
            'lessons' => 24,
        ]);
        $order = $this->makeOrder($owner, $course, [
            'reference' => 'ORD-RECEIPT01',
            'original_amount' => 500000,
            'discount_amount' => 150000,
            'amount' => 350000,
            'coupon_code' => 'SAVE30',
            'status' => Order::STATUS_PAID,
            'gateway_tracker' => 'trk_receipt_abc',
            'paid_at' => now()->setDate(2026, 12, 25)->setTime(14, 30),
        ]);

        $view = $this->actingAs($owner)->get(route('student.receipt', ['reference' => $order->reference]));
        $view->assertOk()
            ->assertSee('Payment Receipt')
            ->assertSee('ORD-RECEIPT01')
            ->assertSee('Ayesha Khan')
            ->assertSee('ayesha@example.com')
            ->assertSee('MDCAT Crash Course')
            ->assertSee('Rs 5,000.00')
            ->assertSee('Rs 1,500.00')
            ->assertSee('Rs 3,500.00')
            ->assertSee('SAVE30')
            ->assertSee('Safepay')
            ->assertSee('trk_receipt_abc')
            ->assertSee('25 Dec 2026, 02:30 PM')
            ->assertSee('DoctorsInnElite')
            ->assertDontSee('Bilal Ahmed');

        // Client-supplied values are ignored; totals come only from the stored order.
        $this->actingAs($owner)
            ->get(route('student.receipt', [
                'reference' => $order->reference,
                'amount' => 1,
                'original_amount' => 999999,
                'discount_amount' => 999999,
                'status' => 'paid',
            ]))
            ->assertOk()
            ->assertSee('Rs 5,000.00')
            ->assertSee('Rs 1,500.00')
            ->assertSee('Rs 3,500.00')
            ->assertDontSee('Rs 9,999.99');

        $download = $this->actingAs($owner)->get(route('student.receipt.download', ['reference' => $order->reference]));
        $download->assertOk()
            ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
            ->assertHeader('Content-Disposition', 'attachment; filename="DoctorsInnElite-Receipt-ORD-RECEIPT01.html"')
            ->assertSee('ORD-RECEIPT01')
            ->assertSee('Rs 3,500.00');

        $this->actingAs($other)
            ->get(route('student.receipt', ['reference' => $order->reference]))
            ->assertNotFound();
        $this->actingAs($other)
            ->get(route('student.receipt.download', ['reference' => $order->reference]))
            ->assertNotFound();

        auth()->logout();
        $this->get(route('student.receipt', ['reference' => $order->reference]))
            ->assertRedirect(route('login'));
    }

    public function test_pending_failed_and_cancelled_orders_do_not_expose_successful_receipts(): void
    {
        $student = $this->makeStudent();
        $course = $this->makeCourse('mdcat-nonpaid', null, ['title' => 'MDCAT Course']);

        foreach ([Order::STATUS_PENDING, Order::STATUS_FAILED, Order::STATUS_CANCELLED] as $status) {
            $order = $this->makeOrder($student, $course, [
                'reference' => 'ORD-NONPAID-' . strtoupper($status),
                'status' => $status,
                'paid_at' => null,
            ]);

            $this->actingAs($student)
                ->get(route('student.receipt', ['reference' => $order->reference]))
                ->assertNotFound();

            $this->actingAs($student)
                ->get(route('student.receipt.download', ['reference' => $order->reference]))
                ->assertNotFound();
        }
    }

    public function test_authorized_admin_receipt_access_respects_permission_and_data_scope(): void
    {
        $courseOwner = $this->makeSuperAdmin(['email' => 'course-owner@example.com']);
        $student = $this->makeStudent();
        $course = $this->makeCourse('scoped-receipt-course', $courseOwner->id, [
            'title' => 'Scoped MDCAT Course',
            'price' => 'Rs. 5,000',
        ]);
        $order = $this->makeOrder($student, $course, [
            'reference' => 'ORD-ADMIN0001',
            'status' => Order::STATUS_PAID,
            'paid_at' => now(),
        ]);

        $superAdmin = $this->makeSuperAdmin(['email' => 'super@example.com']);
        $this->adminSession($superAdmin)
            ->get(route('admin.enrollments.receipt', ['reference' => $order->reference]))
            ->assertOk()
            ->assertSee('ORD-ADMIN0001')
            ->assertSee('Scoped MDCAT Course')
            ->assertSee('Rs 4,000.00');

        $this->adminSession($superAdmin)
            ->get(route('admin.enrollments.receipt.download', ['reference' => $order->reference]))
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="DoctorsInnElite-Receipt-ORD-ADMIN0001.html"');

        $this->makeCustomRole('enrollment_viewer', ['enrollments.view'], ['data_scope' => 'all']);
        $viewer = $this->makeStaff('enrollment_viewer', ['email' => 'viewer@example.com']);
        $this->adminSession($viewer)
            ->get(route('admin.enrollments.receipt', ['reference' => $order->reference]))
            ->assertOk();

        $this->makeCustomRole('scoped_viewer', ['enrollments.view'], ['data_scope' => 'own']);
        $scopedStaff = $this->makeStaff('scoped_viewer', ['email' => 'scoped@example.com']);
        $this->adminSession($scopedStaff)
            ->get(route('admin.enrollments.receipt', ['reference' => $order->reference]))
            ->assertForbidden();

        $this->makeCustomRole('no_enrollments', ['courses.view'], ['data_scope' => 'all']);
        $noAccess = $this->makeStaff('no_enrollments', ['email' => 'noaccess@example.com']);
        $this->adminSession($noAccess)
            ->get(route('admin.enrollments.receipt', ['reference' => $order->reference]))
            ->assertRedirect(route('admin.dashboard'))
            ->assertSessionHas('error');

        $pending = $this->makeOrder($student, $course, [
            'reference' => 'ORD-ADMIN-PENDING',
            'status' => Order::STATUS_PENDING,
        ]);
        $this->adminSession($superAdmin)
            ->get(route('admin.enrollments.receipt', ['reference' => $pending->reference]))
            ->assertNotFound();
    }

    public function test_pending_failed_or_cancelled_payment_states_never_send_confirmation_email(): void
    {
        Mail::fake();

        $student = $this->makeStudent();
        $course = $this->makeCourse('mdcat-no-email');
        $payments = app(PaymentService::class);

        $pending = $this->makeOrder($student, $course, ['reference' => 'ORD-PENDING-MAIL']);
        $this->assertFalse($payments->applyTracker($pending, ['state' => 'TRACKER_PENDING', 'amount' => null]));

        $cancelled = $this->makeOrder($student, $course, ['reference' => 'ORD-CANCELLED-MAIL']);
        $this->assertFalse($payments->applyTracker($cancelled, ['state' => 'TRACKER_CANCELLED', 'amount' => null]));

        $failed = $this->makeOrder($student, $course, ['reference' => 'ORD-FAILED-MAIL']);
        $this->assertFalse($payments->applyTracker($failed, ['state' => 'TRACKER_ENDED', 'amount' => 1, 'currency' => 'PKR']));

        Mail::assertNothingSent();
        $this->assertSame(0, Enrollment::count());
        $this->assertSame(0, Commission::count());
    }

    public function test_repeated_callbacks_do_not_duplicate_email_enrollment_or_commission(): void
    {
        Mail::fake();

        [$agent, $coupon] = $this->makeAgentAndCoupon('DUP20');
        $student = $this->makeStudent('Dup Student', 'dup-student@example.com');
        $course = $this->makeCourse('duplicate-course', null, [
            'title' => 'Duplicate Test Course',
            'price' => 'Rs. 10,000',
        ]);

        $order = $this->makeOrder($student, $course, [
            'reference' => 'ORD-DUP00001',
            'original_amount' => 1000000,
            'discount_amount' => 200000,
            'amount' => 800000,
            'coupon_id' => $coupon->id,
            'coupon_code' => $coupon->code,
            'sales_agent_id' => $agent->id,
            'gateway_tracker' => 'trk_dup_001',
        ]);

        app(CouponService::class)->reserve($coupon, $order, $student, [
            'original_paisa' => 1000000,
            'discount_paisa' => 200000,
            'final_paisa' => 800000,
        ]);

        $payments = app(PaymentService::class);
        $tracker = ['state' => 'TRACKER_ENDED', 'amount' => 800000, 'currency' => 'PKR'];

        $this->assertTrue($payments->applyTracker($order, $tracker));
        $this->assertTrue($payments->applyTracker($order->fresh(), $tracker));
        $this->assertSame(Order::STATUS_PAID, $payments->refresh($order->fresh()));

        $this->assertSame(1, Enrollment::count());
        $this->assertSame(1, Commission::count());
        $this->assertSame(1, CouponUsage::count());
        $this->assertSame(CouponUsage::STATUS_REDEEMED, CouponUsage::first()->status);
        $this->assertSame(80000, Commission::first()->commission_amount);
        Mail::assertSent(PaymentConfirmationMail::class, 1);
        Mail::assertSentCount(1);

        $state = $order->fresh()->meta[PaymentConfirmationMailer::META_KEY] ?? [];
        $this->assertSame('sent', $state['status'] ?? null);
    }

    public function test_mail_failure_never_undoes_payment_enrollment_or_commission_and_does_not_retry(): void
    {
        Mail::shouldReceive('to')
            ->once()
            ->andThrow(new RuntimeException('SMTP unavailable for test'));

        [$agent, $coupon] = $this->makeAgentAndCoupon('FAILMAIL');
        $student = $this->makeStudent('Mail Fail Student', 'mail-fail@example.com');
        $course = $this->makeCourse('mail-fail-course', null, [
            'title' => 'Mail Failure Course',
            'price' => 'Rs. 10,000',
        ]);

        $order = $this->makeOrder($student, $course, [
            'reference' => 'ORD-MAILFAIL1',
            'original_amount' => 1000000,
            'discount_amount' => 200000,
            'amount' => 800000,
            'coupon_id' => $coupon->id,
            'coupon_code' => $coupon->code,
            'sales_agent_id' => $agent->id,
            'gateway_tracker' => 'trk_fail_001',
        ]);

        app(CouponService::class)->reserve($coupon, $order, $student, [
            'original_paisa' => 1000000,
            'discount_paisa' => 200000,
            'final_paisa' => 800000,
        ]);

        $payments = app(PaymentService::class);
        $tracker = ['state' => 'TRACKER_ENDED', 'amount' => 800000, 'currency' => 'PKR'];

        $this->assertTrue($payments->applyTracker($order, $tracker));

        $order->refresh();
        $this->assertSame(Order::STATUS_PAID, $order->status);
        $this->assertNotNull($order->paid_at);
        $this->assertSame(1, Enrollment::count());
        $this->assertTrue($student->fresh()->hasAccessToCourse($course->id));
        $this->assertSame(1, Commission::count());
        $this->assertSame(80000, Commission::first()->commission_amount);
        $this->assertSame(CouponUsage::STATUS_REDEEMED, CouponUsage::first()->status);

        $state = $order->meta[PaymentConfirmationMailer::META_KEY] ?? [];
        $this->assertSame('failed', $state['status'] ?? null);
        $this->assertSame(RuntimeException::class, $state['error_class'] ?? null);

        // Repeated callbacks stay paid and do not attempt the failed email again.
        $this->assertTrue($payments->applyTracker($order->fresh(), $tracker));
        $this->assertSame(Order::STATUS_PAID, $payments->refresh($order->fresh()));
        $this->assertSame(1, Enrollment::count());
        $this->assertSame(1, Commission::count());
    }
}
