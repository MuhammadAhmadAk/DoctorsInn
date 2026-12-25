<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Commission;
use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Order;
use App\Models\SalesAgent;
use App\Models\SalesPayout;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\RbacTestHelpers;
use Tests\TestCase;

class AdminOrdersTest extends TestCase
{
    use RefreshDatabase;
    use RbacTestHelpers;

    protected function makeStudent(string $email, string $name): User
    {
        return User::factory()->create([
            'name' => $name,
            'email' => $email,
            'role' => 'student',
            'is_active' => true,
            'password' => Hash::make('password'),
        ]);
    }

    protected function makeOrder(User $student, Course $course, array $overrides = []): Order
    {
        return Order::create(array_merge([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'reference' => 'ORD-' . strtoupper(uniqid()),
            'amount' => 400000,
            'original_amount' => 500000,
            'discount_amount' => 100000,
            'currency' => 'PKR',
            'status' => Order::STATUS_PAID,
            'gateway' => 'safepay',
            'gateway_tracker' => 'trk_' . strtolower(uniqid()),
            'payer_name' => $student->name,
            'payer_email' => $student->email,
            'paid_at' => now(),
        ], $overrides));
    }

    protected function setCreatedAt(Order $order, Carbon $at): void
    {
        $order->timestamps = false;
        $order->created_at = $at;
        $order->save();
        $order->timestamps = true;
    }

    protected function listedReferences($response): array
    {
        return $response->viewData('orders')->getCollection()->pluck('reference')->all();
    }

    public function test_order_list_supports_search_filters_summary_and_pagination(): void
    {
        $admin = $this->makeSuperAdmin();
        $alice = $this->makeStudent('alice@example.com', 'Alice Student');
        $bob = $this->makeStudent('bob@example.com', 'Bob Student');
        $courseA = $this->makeCourse('order-course-a', $admin->id, ['title' => 'Anatomy Mastery']);
        $courseB = $this->makeCourse('order-course-b', $admin->id, ['title' => 'Physiology Pro']);

        $paid = $this->makeOrder($alice, $courseA, [
            'reference' => 'ORD-ALPHA-PAID',
            'amount' => 400000,
            'original_amount' => 500000,
            'discount_amount' => 100000,
            'coupon_code' => 'SAVE20',
            'gateway' => 'safepay',
            'gateway_tracker' => 'trk_paid_alpha',
            'payer_name' => 'Alice Payer',
            'payer_email' => 'alice.payer@example.com',
        ]);
        $this->setCreatedAt($paid, now()->subDays(2));

        $pending = $this->makeOrder($bob, $courseB, [
            'reference' => 'ORD-BETA-PENDING',
            'amount' => 300000,
            'original_amount' => 300000,
            'discount_amount' => 0,
            'status' => Order::STATUS_PENDING,
            'gateway' => 'bank',
            'gateway_tracker' => 'trk_pending_beta',
            'paid_at' => null,
            'coupon_code' => null,
        ]);
        $this->setCreatedAt($pending, now()->subHours(1));

        $failed = $this->makeOrder($alice, $courseB, [
            'reference' => 'ORD-GAMMA-FAILED',
            'amount' => 200000,
            'status' => Order::STATUS_FAILED,
            'gateway' => 'safepay',
            'gateway_tracker' => 'trk_failed_gamma',
            'paid_at' => null,
            'failure_reason' => 'Card declined',
            'coupon_code' => null,
        ]);
        $this->setCreatedAt($failed, now()->subDays(10));

        $cancelled = $this->makeOrder($bob, $courseA, [
            'reference' => 'ORD-DELTA-CANCELLED',
            'amount' => 150000,
            'status' => Order::STATUS_CANCELLED,
            'gateway' => 'safepay',
            'gateway_tracker' => 'trk_cancelled_delta',
            'paid_at' => null,
            'coupon_code' => null,
        ]);
        $this->setCreatedAt($cancelled, now()->subDays(5));

        $base = $this->adminSession($admin)->get(route('admin.orders'));
        $base->assertOk()
            ->assertSee('ORD-ALPHA-PAID')
            ->assertSee('ORD-BETA-PENDING')
            ->assertSee('ORD-GAMMA-FAILED')
            ->assertSee('ORD-DELTA-CANCELLED')
            ->assertSee('Read-only')
            ->assertSee('Anatomy Mastery')
            ->assertSee('Physiology Pro');
        $base->assertViewHas('summary', function ($summary) {
            return $summary['total'] === 4
                && $summary['paid'] === 1
                && $summary['pending'] === 1
                && $summary['failed'] === 1
                && $summary['cancelled'] === 1
                && $summary['paid_total'] === 400000;
        });

        $cases = [
            [['search' => 'ORD-ALPHA-PAID'], ['ORD-ALPHA-PAID']],
            [['search' => 'Alice Student'], ['ORD-GAMMA-FAILED', 'ORD-ALPHA-PAID']],
            [['search' => 'bob@example.com'], ['ORD-BETA-PENDING', 'ORD-DELTA-CANCELLED']],
            [['search' => 'Alice Payer'], ['ORD-ALPHA-PAID']],
            [['search' => 'trk_paid_alpha'], ['ORD-ALPHA-PAID']],
            [['search' => 'Physiology Pro'], ['ORD-GAMMA-FAILED', 'ORD-BETA-PENDING']],
            [['search' => 'SAVE20'], ['ORD-ALPHA-PAID']],
            [['status' => 'paid'], ['ORD-ALPHA-PAID']],
            [['status' => 'pending'], ['ORD-BETA-PENDING']],
            [['status' => 'failed'], ['ORD-GAMMA-FAILED']],
            [['status' => 'cancelled'], ['ORD-DELTA-CANCELLED']],
            [['course_id' => $courseB->id], ['ORD-GAMMA-FAILED', 'ORD-BETA-PENDING']],
            [['gateway' => 'bank'], ['ORD-BETA-PENDING']],
            [
                ['date_from' => now()->subDays(3)->toDateString(), 'date_to' => now()->subDays(1)->toDateString()],
                ['ORD-ALPHA-PAID'],
            ],
        ];

        foreach ($cases as [$params, $expected]) {
            $response = $this->adminSession($admin)->get(route('admin.orders', $params));
            $response->assertOk();
            $this->assertEqualsCanonicalizing(
                $expected,
                $this->listedReferences($response),
                'Failed asserting filter result for ' . json_encode($params)
            );
        }

        $invalidFilters = $this->adminSession($admin)->get(route('admin.orders', [
            'status' => 'bogus',
            'date_from' => 'not-a-date',
            'date_to' => 'also-bad',
        ]));
        $invalidFilters->assertOk();
        $this->assertCount(4, $this->listedReferences($invalidFilters));

        for ($i = 1; $i <= 12; $i++) {
            $extra = $this->makeOrder($alice, $courseA, [
                'reference' => 'ORD-PAGE-' . str_pad((string) $i, 2, '0', STR_PAD_LEFT),
                'status' => Order::STATUS_PENDING,
                'paid_at' => null,
                'coupon_code' => null,
            ]);
            $this->setCreatedAt($extra, now()->subMinutes($i));
        }

        $pageOne = $this->adminSession($admin)->get(route('admin.orders'));
        $pageOne->assertOk();
        $this->assertSame(16, $pageOne->viewData('orders')->total());
        $this->assertCount(15, $this->listedReferences($pageOne));
        $this->assertSame(16, $pageOne->viewData('summary')['total']);

        $pageTwo = $this->adminSession($admin)->get(route('admin.orders', ['page' => 2]));
        $pageTwo->assertOk();
        $this->assertCount(1, $this->listedReferences($pageTwo));
        $this->assertSame(16, $pageTwo->viewData('orders')->total());
    }

    public function test_order_detail_shows_full_attribution_and_receipts_are_audited_without_mutating_history(): void
    {
        $admin = $this->makeSuperAdmin();
        $student = $this->makeStudent('detail.student@example.com', 'Detail Student');
        $course = $this->makeCourse('detail-course', $admin->id, ['title' => 'Detail Medicine Course']);

        $agentUser = $this->makeStaff('sales_agent', [
            'name' => 'Agent Detail',
            'email' => 'agent.detail@example.com',
        ]);
        $agent = SalesAgent::create([
            'user_id' => $agentUser->id,
            'commission_rate' => 10,
            'is_active' => true,
        ]);
        $coupon = Coupon::create([
            'sales_agent_id' => $agent->id,
            'code' => 'DETAIL20',
            'discount_type' => Coupon::TYPE_PERCENTAGE,
            'value' => 20,
            'per_student_limit' => 1,
            'is_active' => true,
        ]);
        $order = $this->makeOrder($student, $course, [
            'reference' => 'ORD-DETAIL-FULL',
            'amount' => 400000,
            'original_amount' => 500000,
            'discount_amount' => 100000,
            'coupon_id' => $coupon->id,
            'coupon_code' => $coupon->code,
            'sales_agent_id' => $agent->id,
            'gateway_state' => 'completed',
            'gateway_tracker' => 'trk_detail_123',
            'paid_at' => Carbon::parse('2026-12-20 10:30:00'),
        ]);
        $enrollment = Enrollment::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'order_id' => $order->id,
            'status' => Enrollment::STATUS_ACTIVE,
            'source' => 'safepay',
            'enrolled_at' => Carbon::parse('2026-12-20 10:31:00'),
            'expires_at' => Carbon::parse('2027-12-20 10:31:00'),
        ]);
        CouponUsage::create([
            'coupon_id' => $coupon->id,
            'order_id' => $order->id,
            'user_id' => $student->id,
            'sales_agent_id' => $agent->id,
            'status' => CouponUsage::STATUS_REDEEMED,
            'original_amount' => 500000,
            'discount_amount' => 100000,
            'final_amount' => 400000,
            'redeemed_at' => Carbon::parse('2026-12-20 10:30:00'),
        ]);
        $payout = SalesPayout::create([
            'sales_agent_id' => $agent->id,
            'amount' => 40000,
            'method' => 'cash',
            'payout_date' => '2026-12-21',
        ]);
        Commission::create([
            'sales_agent_id' => $agent->id,
            'coupon_id' => $coupon->id,
            'order_id' => $order->id,
            'user_id' => $student->id,
            'commission_rate' => 10,
            'basis_amount' => 400000,
            'commission_amount' => 40000,
            'status' => Commission::STATUS_PAID,
            'payout_id' => $payout->id,
            'paid_at' => Carbon::parse('2026-12-21 09:00:00'),
        ]);

        $snapshot = $order->fresh()->only([
            'reference', 'amount', 'original_amount', 'discount_amount', 'status',
            'gateway', 'gateway_tracker', 'coupon_id', 'coupon_code', 'sales_agent_id', 'paid_at',
        ]);

        $detail = $this->adminSession($admin)->get(route('admin.orders.show', $order->reference));
        $detail->assertOk()
            ->assertSee('ORD-DETAIL-FULL')
            ->assertSee('Detail Student')
            ->assertSee('detail.student@example.com')
            ->assertSee('Detail Medicine Course')
            ->assertSee('Rs 5,000.00')
            ->assertSee('Rs 1,000.00')
            ->assertSee('Rs 4,000.00')
            ->assertSee('Safepay')
            ->assertSee('trk_detail_123')
            ->assertSee('20 Dec 2026, 10:30')
            ->assertSee('Active')
            ->assertSee('DETAIL20')
            ->assertSee('Percentage — 20%')
            ->assertSee('Redeemed')
            ->assertSee('Agent Detail')
            ->assertSee('Commission')
            ->assertSee('Rs 400.00')
            ->assertSee('Open Student')
            ->assertSee(route('admin.orders.receipt', $order->reference))
            ->assertSee(route('admin.orders.receipt.download', $order->reference));
        $detail->assertViewHas('canViewCommission', true);
        $detail->assertViewHas('canViewStudent', true);

        $receipt = $this->adminSession($admin)->get(route('admin.orders.receipt', $order->reference));
        $receipt->assertOk();
        $receipt->assertSee('ORD-DETAIL-FULL');
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'order.receipt_viewed',
            'actor_admin_id' => $admin->id,
            'target_type' => 'Order',
            'target_id' => $order->id,
        ]);
        $viewLog = AuditLog::where('action', 'order.receipt_viewed')->firstOrFail();
        $this->assertSame(['reference' => 'ORD-DETAIL-FULL'], $viewLog->metadata);

        $download = $this->adminSession($admin)->get(route('admin.orders.receipt.download', $order->reference));
        $download->assertOk();
        $download->assertHeader('Content-Disposition', 'attachment; filename="DoctorsInnElite-Receipt-ORD-DETAIL-FULL.html"');
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'order.receipt_downloaded',
            'actor_admin_id' => $admin->id,
            'target_type' => 'Order',
            'target_id' => $order->id,
        ]);

        $this->assertDatabaseHas('enrollments', ['id' => $enrollment->id, 'status' => Enrollment::STATUS_ACTIVE]);
        $this->assertEquals($snapshot, $order->fresh()->only(array_keys($snapshot)));

        $pending = $this->makeOrder($student, $course, [
            'reference' => 'ORD-DETAIL-PENDING',
            'status' => Order::STATUS_PENDING,
            'paid_at' => null,
        ]);
        $this->adminSession($admin)
            ->get(route('admin.orders.show', $pending->reference))
            ->assertOk()
            ->assertDontSee(route('admin.orders.receipt', $pending->reference))
            ->assertDontSee(route('admin.orders.receipt.download', $pending->reference));
        $this->adminSession($admin)
            ->get(route('admin.orders.receipt', $pending->reference))
            ->assertNotFound();
        $this->adminSession($admin)
            ->get(route('admin.orders.receipt.download', $pending->reference))
            ->assertNotFound();

        $mutationRoutes = collect(app('router')->getRoutes())->filter(function ($route) {
            return str_starts_with($route->uri(), 'admin/orders')
                && count(array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE'])) > 0;
        })->map(fn ($route) => $route->methods()[0] . ' ' . $route->uri())->values()->all();
        $this->assertSame(['POST admin/orders/{reference}/retry-confirmation-email'], $mutationRoutes);
    }

    public function test_orders_enforce_permissions_own_scope_and_detail_gating(): void
    {
        $admin = $this->makeSuperAdmin();
        $student = $this->makeStudent('scope.student@example.com', 'Scope Student');

        $this->makeCustomRole('order_owner', ['orders.view', 'commissions.view', 'students.view'], ['data_scope' => 'own']);
        $owner = $this->makeStaff('order_owner', ['name' => 'Order Owner']);
        $ownCourse = $this->makeCourse('order-own-course', $owner->id, ['title' => 'Owned Course']);
        $otherCourse = $this->makeCourse('order-other-course', $admin->id, ['title' => 'Foreign Course']);

        $agentUser = $this->makeStaff('sales_agent', ['name' => 'Scope Agent', 'email' => 'scope.agent@example.com']);
        $agent = SalesAgent::create(['user_id' => $agentUser->id, 'commission_rate' => 5, 'is_active' => true]);

        $ownOrder = $this->makeOrder($student, $ownCourse, [
            'reference' => 'ORD-OWN-100',
            'sales_agent_id' => $agent->id,
        ]);
        $otherOrder = $this->makeOrder($student, $otherCourse, ['reference' => 'ORD-OTHER-200']);

        Commission::create([
            'sales_agent_id' => $agent->id,
            'order_id' => $ownOrder->id,
            'user_id' => $student->id,
            'commission_rate' => 5,
            'basis_amount' => 400000,
            'commission_amount' => 20000,
            'status' => Commission::STATUS_PENDING,
        ]);

        $list = $this->adminSession($owner)->get(route('admin.orders'));
        $list->assertOk()
            ->assertSee('ORD-OWN-100')
            ->assertDontSee('ORD-OTHER-200');
        $this->assertSame(1, $list->viewData('summary')['total']);
        $this->assertSame(1, $list->viewData('summary')['paid']);
        $this->assertSame(['Owned Course'], $list->viewData('courses')->pluck('title')->all());

        $filtered = $this->adminSession($owner)->get(route('admin.orders', ['search' => 'ORD-OTHER-200']));
        $filtered->assertOk();
        $this->assertSame([], $this->listedReferences($filtered));

        $this->adminSession($owner)
            ->get(route('admin.orders.show', $otherOrder->reference))
            ->assertNotFound();
        $this->adminSession($owner)
            ->get(route('admin.orders.receipt', $otherOrder->reference))
            ->assertNotFound();
        $this->adminSession($owner)
            ->get(route('admin.orders.receipt.download', $otherOrder->reference))
            ->assertNotFound();
        $this->assertDatabaseMissing('audit_logs', ['action' => 'order.receipt_viewed', 'actor_admin_id' => $owner->id]);

        $ownDetail = $this->adminSession($owner)->get(route('admin.orders.show', $ownOrder->reference));
        $ownDetail->assertOk()
            ->assertSee('ORD-OWN-100')
            ->assertSee('Commission')
            ->assertSee('Scope Agent')
            ->assertSee('Open Student');
        $ownDetail->assertViewHas('canViewCommission', true);
        $ownDetail->assertViewHas('canViewStudent', true);

        $ownReceipt = $this->adminSession($owner)->get(route('admin.orders.receipt', $ownOrder->reference));
        $ownReceipt->assertOk();
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'order.receipt_viewed',
            'actor_admin_id' => $owner->id,
            'target_type' => 'Order',
            'target_id' => $ownOrder->id,
        ]);

        $this->makeCustomRole('order_viewer_only', ['orders.view'], ['data_scope' => 'all']);
        $viewer = $this->makeStaff('order_viewer_only');
        $viewerDetail = $this->adminSession($viewer)->get(route('admin.orders.show', $ownOrder->reference));
        $viewerDetail->assertOk()
            ->assertSee('ORD-OWN-100')
            ->assertDontSee('Commission Amount')
            ->assertDontSee('Open Student');
        $viewerDetail->assertViewHas('canViewCommission', false);
        $viewerDetail->assertViewHas('canViewStudent', false);

        $this->makeCustomRole('no_orders', ['announcements.view'], ['data_scope' => 'all']);
        $denied = $this->makeStaff('no_orders');
        foreach ([
            route('admin.orders'),
            route('admin.orders.show', $ownOrder->reference),
            route('admin.orders.receipt', $ownOrder->reference),
            route('admin.orders.receipt.download', $ownOrder->reference),
        ] as $url) {
            $this->adminSession($denied)
                ->get($url)
                ->assertRedirect(route('admin.dashboard'))
                ->assertSessionHas('error');
        }
        $this->assertDatabaseMissing('audit_logs', ['action' => 'order.receipt_viewed', 'actor_admin_id' => $denied->id]);

        $this->flushSession();
        $this->get(route('admin.orders'))->assertRedirect(route('admin.login'));
        $this->get(route('admin.orders.show', $ownOrder->reference))->assertRedirect(route('admin.login'));
    }
}
