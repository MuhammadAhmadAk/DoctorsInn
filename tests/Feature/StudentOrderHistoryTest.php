<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\RbacTestHelpers;
use Tests\TestCase;

class StudentOrderHistoryTest extends TestCase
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
        $amount = array_key_exists('amount', $overrides) ? (int) $overrides['amount'] : 300000;
        $original = array_key_exists('original_amount', $overrides) ? (int) $overrides['original_amount'] : 300000;
        $discount = array_key_exists('discount_amount', $overrides) ? (int) $overrides['discount_amount'] : 0;

        return Order::create(array_merge([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'reference' => 'ORD-' . strtoupper(uniqid()),
            'amount' => $amount,
            'original_amount' => $original,
            'discount_amount' => $discount,
            'currency' => 'PKR',
            'status' => Order::STATUS_PENDING,
            'gateway' => 'safepay',
            'gateway_tracker' => 'trk_' . strtolower(uniqid()),
            'payer_name' => $student->name,
            'payer_email' => $student->email,
        ], $overrides));
    }

    public function test_student_sees_only_their_own_orders_with_trusted_details(): void
    {
        $owner = $this->makeStudent('Ayesha Khan', 'ayesha@example.com');
        $other = $this->makeStudent('Bilal Ahmed', 'bilal@example.com');

        $ownerCourse = $this->makeCourse('mdcat-owner-course', null, [
            'title' => 'MDCAT Owner Course',
            'price' => 'Rs. 5,000',
        ]);
        $otherCourse = $this->makeCourse('mdcat-other-course', null, [
            'title' => 'Other Student Secret Course',
            'price' => 'Rs. 9,000',
        ]);

        $paid = $this->makeOrder($owner, $ownerCourse, [
            'reference' => 'ORD-HIST-PAID',
            'original_amount' => 500000,
            'discount_amount' => 100000,
            'amount' => 400000,
            'coupon_code' => 'SAVE20',
            'status' => Order::STATUS_PAID,
            'gateway_tracker' => 'trk_hist_paid',
            'paid_at' => now(),
        ]);
        $pending = $this->makeOrder($owner, $ownerCourse, [
            'reference' => 'ORD-HIST-PEND',
            'original_amount' => 300000,
            'discount_amount' => 0,
            'amount' => 300000,
            'status' => Order::STATUS_PENDING,
            'gateway_tracker' => 'trk_hist_pend',
        ]);
        $foreign = $this->makeOrder($other, $otherCourse, [
            'reference' => 'ORD-OTHER-SECRET',
            'status' => Order::STATUS_PAID,
            'paid_at' => now(),
        ]);

        $response = $this->actingAs($owner)->get(route('student.orders'));

        $response->assertOk()
            ->assertSee('My Orders')
            ->assertSee('ORD-HIST-PAID')
            ->assertSee('ORD-HIST-PEND')
            ->assertSee('MDCAT Owner Course')
            ->assertSee('Rs 5,000.00')
            ->assertSee('Rs 1,000.00')
            ->assertSee('Rs 4,000.00')
            ->assertSee('Rs 3,000.00')
            ->assertSee('SAVE20')
            ->assertSee('Safepay')
            ->assertSee('trk_hist_paid')
            ->assertSee('Paid')
            ->assertSee('Payment Pending')
            ->assertSee(route('student.orders.show', ['reference' => $paid->reference]))
            ->assertSee(route('student.receipt', ['reference' => $paid->reference]))
            ->assertDontSee(route('student.receipt', ['reference' => $pending->reference]))
            ->assertDontSee('ORD-OTHER-SECRET')
            ->assertDontSee('Other Student Secret Course')
            ->assertDontSee('Bilal Ahmed')
            ->assertDontSee('bilal@example.com');

        // Query-string tampering cannot widen the scope to another student's order.
        $this->actingAs($owner)
            ->get(route('student.orders', ['user_id' => $other->id]))
            ->assertOk()
            ->assertSee('ORD-HIST-PAID')
            ->assertDontSee($foreign->reference)
            ->assertDontSee('ORD-OTHER-SECRET');
    }

    public function test_student_without_orders_sees_empty_state(): void
    {
        $student = $this->makeStudent();

        $this->actingAs($student)
            ->get(route('student.orders'))
            ->assertOk()
            ->assertSee('No orders yet')
            ->assertSee('Browse Courses')
            ->assertDontSee('Payment Pending');
    }

    public function test_student_cannot_view_another_students_order_details(): void
    {
        $owner = $this->makeStudent('Ayesha Khan', 'ayesha@example.com');
        $other = $this->makeStudent('Bilal Ahmed', 'bilal@example.com');
        $course = $this->makeCourse('mdcat-private-course', null, [
            'title' => 'Private Order Course',
            'price' => 'Rs. 5,000',
        ]);
        $order = $this->makeOrder($owner, $course, [
            'reference' => 'ORD-PRIVATE01',
            'status' => Order::STATUS_PAID,
            'paid_at' => now(),
        ]);

        $this->actingAs($other)
            ->get(route('student.orders.show', ['reference' => $order->reference]))
            ->assertNotFound();

        $this->actingAs($other)
            ->get(route('student.orders.show', ['reference' => 'ORD-DOES-NOT-EXIST']))
            ->assertNotFound();

        $this->actingAs($other)
            ->get(route('student.orders'))
            ->assertOk()
            ->assertDontSee('ORD-PRIVATE01')
            ->assertDontSee('Private Order Course');
    }

    public function test_guests_are_redirected_to_login_for_order_history_and_details(): void
    {
        $owner = $this->makeStudent();
        $course = $this->makeCourse('mdcat-guest-course');
        $order = $this->makeOrder($owner, $course, [
            'reference' => 'ORD-GUEST01',
            'status' => Order::STATUS_PAID,
            'paid_at' => now(),
        ]);

        $this->get(route('student.orders'))
            ->assertRedirect(route('login'));

        $this->get(route('student.orders.show', ['reference' => $order->reference]))
            ->assertRedirect(route('login'));
    }

    public function test_order_details_show_complete_trusted_information(): void
    {
        $student = $this->makeStudent('Ayesha Khan', 'ayesha@example.com');
        $course = $this->makeCourse('mdcat-biology-mastery', null, [
            'title' => 'MDCAT Biology Mastery',
            'price' => 'Rs. 10,000',
            'lessons' => 24,
            'duration' => '12 Weeks',
            'level' => 'Beginner',
            'instructor' => 'Dr. Ali',
        ]);
        $order = $this->makeOrder($student, $course, [
            'reference' => 'ORD-DETAIL01',
            'original_amount' => 1000000,
            'discount_amount' => 200000,
            'amount' => 800000,
            'coupon_code' => 'SAVE20',
            'status' => Order::STATUS_PAID,
            'gateway_tracker' => 'trk_detail_123',
            'paid_at' => now()->setDate(2026, 12, 25)->setTime(10, 15),
            'meta' => ['internal_note' => 'hidden-meta-marker'],
        ]);

        Enrollment::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'status' => Enrollment::STATUS_ACTIVE,
            'source' => 'payment',
            'order_id' => $order->id,
            'enrolled_at' => now(),
            'notes' => 'internal admin note should never show',
        ]);

        $response = $this->actingAs($student)
            ->get(route('student.orders.show', [
                'reference' => $order->reference,
                'amount' => 1,
                'original_amount' => 999999,
                'discount_amount' => 999999,
                'status' => 'pending',
                'user_id' => 999,
            ]));

        $response->assertOk()
            ->assertSee('Order Details')
            ->assertSee('ORD-DETAIL01')
            ->assertSee('MDCAT Biology Mastery')
            ->assertSee('24 lessons')
            ->assertSee('12 Weeks')
            ->assertSee('Dr. Ali')
            ->assertSee('Rs 10,000.00')
            ->assertSee('Rs 2,000.00')
            ->assertSee('Rs 8,000.00')
            ->assertSee('SAVE20')
            ->assertSee('Safepay')
            ->assertSee('trk_detail_123')
            ->assertSee('25 Dec 2026, 10:15 AM')
            ->assertSee('Paid')
            ->assertSee('Active')
            ->assertSee(route('student.receipt', ['reference' => $order->reference]))
            ->assertSee(route('student.receipt.download', ['reference' => $order->reference]))
            ->assertSee('View Receipt')
            ->assertSee('Download Receipt')
            ->assertSee(route('student.classroom', $course->slug))
            ->assertDontSee('internal admin note should never show')
            ->assertDontSee('hidden-meta-marker');
    }

    public function test_order_history_handles_paid_pending_failed_and_cancelled_states(): void
    {
        $student = $this->makeStudent();
        $course = $this->makeCourse('mdcat-status-course', null, [
            'title' => 'Status Rules Course',
            'price' => 'Rs. 5,000',
        ]);

        $paid = $this->makeOrder($student, $course, [
            'reference' => 'ORD-ST-PAID',
            'original_amount' => 500000,
            'discount_amount' => 100000,
            'amount' => 400000,
            'coupon_code' => 'SAVE20',
            'status' => Order::STATUS_PAID,
            'paid_at' => now(),
        ]);
        $pending = $this->makeOrder($student, $course, [
            'reference' => 'ORD-ST-PEND',
            'original_amount' => 500000,
            'amount' => 500000,
            'status' => Order::STATUS_PENDING,
        ]);
        $failed = $this->makeOrder($student, $course, [
            'reference' => 'ORD-ST-FAIL',
            'original_amount' => 500000,
            'amount' => 500000,
            'status' => Order::STATUS_FAILED,
        ]);
        $cancelled = $this->makeOrder($student, $course, [
            'reference' => 'ORD-ST-CANC',
            'original_amount' => 500000,
            'amount' => 500000,
            'status' => Order::STATUS_CANCELLED,
        ]);

        $index = $this->actingAs($student)->get(route('student.orders'));
        $index->assertOk()
            ->assertSee('ORD-ST-PAID')
            ->assertSee('ORD-ST-PEND')
            ->assertSee('ORD-ST-FAIL')
            ->assertSee('ORD-ST-CANC')
            ->assertSee('Paid')
            ->assertSee('Payment Pending')
            ->assertSee('Payment Failed')
            ->assertSee('Cancelled')
            ->assertSee(route('student.receipt', ['reference' => $paid->reference]))
            ->assertSee(route('student.receipt.download', ['reference' => $paid->reference]))
            ->assertSee('Payment is pending confirmation')
            ->assertSee('No receipt is available for failed orders')
            ->assertSee('This order was cancelled')
            ->assertDontSee(route('student.receipt', ['reference' => $pending->reference]))
            ->assertDontSee(route('student.receipt', ['reference' => $failed->reference]))
            ->assertDontSee(route('student.receipt', ['reference' => $cancelled->reference]))
            ->assertDontSee(route('student.receipt.download', ['reference' => $pending->reference]))
            ->assertDontSee(route('student.receipt.download', ['reference' => $failed->reference]))
            ->assertDontSee(route('student.receipt.download', ['reference' => $cancelled->reference]));

        $this->actingAs($student)
            ->get(route('student.orders.show', ['reference' => $pending->reference]))
            ->assertOk()
            ->assertSee('Payment Pending')
            ->assertSee('Payment is pending confirmation')
            ->assertDontSee('View Receipt')
            ->assertDontSee(route('student.receipt', ['reference' => $pending->reference]));

        $this->actingAs($student)
            ->get(route('student.orders.show', ['reference' => $failed->reference]))
            ->assertOk()
            ->assertSee('Payment Failed')
            ->assertSee('No receipt is available for failed orders')
            ->assertDontSee('View Receipt')
            ->assertDontSee(route('student.receipt', ['reference' => $failed->reference]));

        $this->actingAs($student)
            ->get(route('student.orders.show', ['reference' => $cancelled->reference]))
            ->assertOk()
            ->assertSee('Cancelled')
            ->assertSee('No receipt is available for cancelled orders')
            ->assertDontSee('View Receipt')
            ->assertDontSee(route('student.receipt', ['reference' => $cancelled->reference]));
    }

    public function test_order_detail_reports_enrollment_status_accurately(): void
    {
        $student = $this->makeStudent();

        $missingCourse = $this->makeCourse('enrollment-missing-course', null, [
            'title' => 'No Enrollment Course',
            'price' => 'Rs. 5,000',
        ]);
        $missingOrder = $this->makeOrder($student, $missingCourse, [
            'reference' => 'ORD-ENR-MISS',
            'status' => Order::STATUS_PAID,
            'paid_at' => now(),
        ]);

        $revokedCourse = $this->makeCourse('enrollment-revoked-course', null, [
            'title' => 'Revoked Enrollment Course',
            'price' => 'Rs. 5,000',
        ]);
        $revokedOrder = $this->makeOrder($student, $revokedCourse, [
            'reference' => 'ORD-ENR-REVOKE',
            'status' => Order::STATUS_PAID,
            'paid_at' => now(),
        ]);
        Enrollment::create([
            'user_id' => $student->id,
            'course_id' => $revokedCourse->id,
            'status' => Enrollment::STATUS_REVOKED,
            'source' => 'payment',
            'order_id' => $revokedOrder->id,
            'enrolled_at' => now()->subMonth(),
        ]);

        $expiredCourse = $this->makeCourse('enrollment-expired-course', null, [
            'title' => 'Expired Enrollment Course',
            'price' => 'Rs. 5,000',
        ]);
        $expiredOrder = $this->makeOrder($student, $expiredCourse, [
            'reference' => 'ORD-ENR-EXPIRED',
            'status' => Order::STATUS_PAID,
            'paid_at' => now(),
        ]);
        Enrollment::create([
            'user_id' => $student->id,
            'course_id' => $expiredCourse->id,
            'status' => Enrollment::STATUS_ACTIVE,
            'source' => 'payment',
            'order_id' => $expiredOrder->id,
            'enrolled_at' => now()->subYear(),
            'expires_at' => now()->subDay(),
        ]);

        $this->actingAs($student)
            ->get(route('student.orders.show', ['reference' => $missingOrder->reference]))
            ->assertOk()
            ->assertSee('Not enrolled')
            ->assertSee('No enrollment is linked to this order.')
            ->assertDontSee(route('student.classroom', $missingCourse->slug));

        $this->actingAs($student)
            ->get(route('student.orders.show', ['reference' => $revokedOrder->reference]))
            ->assertOk()
            ->assertSee('Revoked')
            ->assertSee('has been revoked')
            ->assertDontSee(route('student.classroom', $revokedCourse->slug));

        $this->actingAs($student)
            ->get(route('student.orders.show', ['reference' => $expiredOrder->reference]))
            ->assertOk()
            ->assertSee('Expired')
            ->assertSee('has expired')
            ->assertDontSee(route('student.classroom', $expiredCourse->slug));
    }

    public function test_order_history_is_paginated(): void
    {
        $student = $this->makeStudent();
        $other = $this->makeStudent('Bilal Ahmed', 'bilal@example.com');
        $course = $this->makeCourse('mdcat-paginated-course', null, [
            'title' => 'Paginated Course',
            'price' => 'Rs. 1,000',
        ]);

        for ($i = 1; $i <= 12; $i++) {
            $this->makeOrder($student, $course, [
                'reference' => sprintf('ORD-PAGE-%02d', $i),
                'status' => Order::STATUS_PAID,
                'paid_at' => now(),
            ]);
        }
        $this->makeOrder($other, $course, [
            'reference' => 'ORD-PAGE-OTHER',
            'status' => Order::STATUS_PAID,
            'paid_at' => now(),
        ]);

        $pageOne = $this->actingAs($student)->get(route('student.orders'));
        $pageOne->assertOk()
            ->assertSee('ORD-PAGE-12')
            ->assertSee('ORD-PAGE-03')
            ->assertDontSee('ORD-PAGE-01')
            ->assertDontSee('ORD-PAGE-02')
            ->assertDontSee('ORD-PAGE-OTHER')
            ->assertSee('page=2', false);

        $pageTwo = $this->actingAs($student)->get(route('student.orders', ['page' => 2]));
        $pageTwo->assertOk()
            ->assertSee('ORD-PAGE-02')
            ->assertSee('ORD-PAGE-01')
            ->assertDontSee('ORD-PAGE-12')
            ->assertDontSee('ORD-PAGE-03')
            ->assertDontSee('ORD-PAGE-OTHER');
    }

    public function test_order_history_navigation_is_available_in_student_portal(): void
    {
        $student = $this->makeStudent();

        $this->actingAs($student)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertSee(route('student.orders'))
            ->assertSee('Order History')
            ->assertSee('My Orders');
    }
}
