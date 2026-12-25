<?php

namespace Tests\Feature;

use App\Models\Commission;
use App\Models\CommissionAdjustment;
use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Order;
use App\Models\SalesAgent;
use App\Models\SalesPayout;
use App\Models\User;
use App\Services\CommissionService;
use App\Services\CouponService;
use App\Services\PaymentService;
use App\Services\SafepayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Socialite\Facades\Socialite;
use Mockery;
use Tests\Concerns\RbacTestHelpers;
use Tests\TestCase;

class SalesAgentCouponModuleTest extends TestCase
{
    use RefreshDatabase;
    use RbacTestHelpers;

    protected function makeAgent(string $email = 'agent@example.com', float $rate = 10, bool $active = true): SalesAgent
    {
        $user = User::factory()->create([
            'name' => 'Agent ' . $email,
            'email' => $email,
            'phone' => '03001234567',
            'role' => 'sales_agent',
            'is_active' => $active,
            'password' => Hash::make('secret1234'),
        ]);

        return SalesAgent::create([
            'user_id' => $user->id,
            'commission_rate' => $rate,
            'is_active' => $active,
        ]);
    }

    protected function makeCoupon(SalesAgent $agent, array $attributes = []): Coupon
    {
        return Coupon::create(array_merge([
            'sales_agent_id' => $agent->id,
            'code' => 'SAVE' . strtoupper(substr(uniqid(), -5)),
            'discount_type' => Coupon::TYPE_PERCENTAGE,
            'value' => 20,
            'per_student_limit' => 1,
            'is_active' => true,
        ], $attributes));
    }

    protected function makePaidOrder(
        User $student,
        Course $course,
        ?SalesAgent $agent = null,
        ?Coupon $coupon = null,
        array $overrides = []
    ): Order {
        $amount = array_key_exists('amount', $overrides) ? $overrides['amount'] : 800000;
        $discount = array_key_exists('discount_amount', $overrides) ? $overrides['discount_amount'] : 200000;

        return Order::create(array_merge([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'reference' => 'ORD-' . strtoupper(uniqid()),
            'amount' => $amount,
            'original_amount' => $amount + $discount,
            'discount_amount' => $discount,
            'coupon_id' => $coupon?->id,
            'coupon_code' => $coupon?->code,
            'sales_agent_id' => $agent?->id,
            'currency' => 'PKR',
            'status' => Order::STATUS_PAID,
            'gateway' => 'safepay',
            'gateway_tracker' => 'track_' . uniqid(),
            'paid_at' => now(),
        ], $overrides));
    }

    protected function makeOrder(User $student, Course $course, array $overrides = []): Order
    {
        return Order::create(array_merge([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'reference' => 'ORD-' . strtoupper(uniqid()),
            'amount' => $course->priceInPaisa(),
            'original_amount' => $course->priceInPaisa(),
            'discount_amount' => 0,
            'currency' => 'PKR',
            'status' => Order::STATUS_PENDING,
            'gateway' => 'safepay',
            'gateway_tracker' => 'track_' . uniqid(),
        ], $overrides));
    }

    protected function assertCouponRejected(callable $callback, string $needle): void
    {
        try {
            $callback();
            $this->fail('Expected coupon validation to fail with: ' . $needle);
        } catch (ValidationException $e) {
            $message = collect($e->errors())->flatten()->first();
            $this->assertStringContainsString($needle, (string) $message);
        }
    }

    public function test_admin_can_create_update_deactivate_and_secure_agent_accounts(): void
    {
        $admin = $this->makeSuperAdmin();
        $session = $this->adminSession($admin);

        $session->from(route('admin.sales.index'))->post(route('admin.sales.agents.store'), [
            'name' => 'Ali Raza',
            'email' => 'Ali@Example.com',
            'phone' => '03011112222',
            'password' => 'agentPass123',
            'commission_rate' => 12.5,
            'is_active' => '1',
        ])->assertRedirect(route('admin.sales.index'));

        $user = User::where('email', 'ali@example.com')->first();
        $this->assertNotNull($user);
        $this->assertSame('sales_agent', $user->role);
        $this->assertTrue(Hash::check('agentPass123', $user->password));
        $this->assertTrue((bool) $user->is_active);

        $agent = SalesAgent::where('user_id', $user->id)->first();
        $this->assertNotNull($agent);
        $this->assertSame($admin->id, (int) $agent->created_by);
        $this->assertSame('12.50', $agent->commission_rate);

        // Duplicate email and invalid commission rates are rejected.
        $session->post(route('admin.sales.agents.store'), [
            'name' => 'Duplicate',
            'email' => 'ali@example.com',
            'password' => 'agentPass123',
            'commission_rate' => 5,
        ])->assertSessionHasErrors('email');

        $session->post(route('admin.sales.agents.store'), [
            'name' => 'Bad Rate',
            'email' => 'bad@example.com',
            'password' => 'agentPass123',
            'commission_rate' => 101,
        ])->assertSessionHasErrors('commission_rate');

        // Updating cannot escalate the account back into an admin role.
        $session->put(route('admin.sales.agents.update', $agent), [
            'name' => 'Ali Updated',
            'email' => 'ali@example.com',
            'phone' => '03033334444',
            'commission_rate' => 15,
            'is_active' => '1',
            'role' => 'super_admin',
            'permissions' => ['*'],
        ])->assertRedirect();

        $user->refresh();
        $agent->refresh();
        $this->assertSame('Ali Updated', $user->name);
        $this->assertSame('sales_agent', $user->role);
        $this->assertSame([], $user->permissions);
        $this->assertSame('15.00', $agent->commission_rate);

        // Password is only changed when provided.
        $oldHash = $user->password;
        $session->put(route('admin.sales.agents.update', $agent), [
            'name' => 'Ali Updated',
            'email' => 'ali@example.com',
            'commission_rate' => 15,
            'is_active' => '1',
        ])->assertRedirect();
        $this->assertSame($oldHash, $user->fresh()->password);

        $session->put(route('admin.sales.agents.update', $agent), [
            'name' => 'Ali Updated',
            'email' => 'ali@example.com',
            'password' => 'newAgentPass456',
            'commission_rate' => 15,
            'is_active' => '1',
        ])->assertRedirect();
        $this->assertTrue(Hash::check('newAgentPass456', $user->fresh()->password));

        $session->post(route('admin.sales.agents.toggle', $agent))->assertRedirect();
        $this->assertFalse((bool) $agent->fresh()->is_active);
        $this->assertFalse((bool) $user->fresh()->is_active);

        $session->get(route('admin.sales.agents.show', $agent))->assertOk();
    }

    public function test_sales_agents_are_blocked_from_admin_portal_and_login(): void
    {
        $agent = $this->makeAgent('blocked@example.com');

        $this->post(route('admin.login.submit'), [
            'email' => $agent->user->email,
            'password' => 'secret1234',
        ])->assertSessionHas('error');
        $this->assertFalse(session()->has('admin_user'));

        $this->withSession([
            'admin_user' => [
                'email' => $agent->user->email,
                'role_key' => 'sales_agent',
                'permissions' => [],
            ],
        ])->get(route('admin.sales.index'))
            ->assertRedirect(route('agent.dashboard'));
        $this->assertFalse(session()->has('admin_user'));

        // Agent accounts can sign in to their own portal but are always redirected there.
        $this->post(route('login.submit'), [
            'email' => $agent->user->email,
            'password' => 'secret1234',
            'redirect' => 'https://example.com/elsewhere',
        ])->assertRedirect(route('agent.dashboard'));
    }

    protected function mockGoogleUser(string $id, string $email, string $name): void
    {
        $googleUser = Mockery::mock();
        $googleUser->shouldReceive('getId')->andReturn($id);
        $googleUser->shouldReceive('getEmail')->andReturn($email);
        $googleUser->shouldReceive('getName')->andReturn($name);
        $googleUser->shouldReceive('getAvatar')->andReturn(null);

        $driver = Mockery::mock();
        $driver->shouldReceive('user')->andReturn($googleUser);

        Socialite::shouldReceive('driver')->with('google')->andReturn($driver);
    }

    public function test_active_agent_google_login_routes_to_agent_dashboard(): void
    {
        $agent = $this->makeAgent('googleagent@example.com');
        $this->mockGoogleUser('google-agent-1', $agent->user->email, 'Google Agent');

        $this->withSession(['auth_redirect' => 'https://example.com/elsewhere'])
            ->get(route('auth.google.callback'))
            ->assertRedirect(route('agent.dashboard'));

        $this->assertAuthenticatedAs($agent->user);
        $this->assertSame('google-agent-1', $agent->user->fresh()->google_id);
        $this->assertSame('sales_agent', $agent->user->fresh()->role);
    }

    public function test_inactive_agent_google_login_is_rejected(): void
    {
        $agent = $this->makeAgent('inactivegoogle@example.com', 10, false);
        $this->mockGoogleUser('google-agent-2', $agent->user->email, 'Inactive Agent');

        $this->get(route('auth.google.callback'))
            ->assertRedirect(route('login'))
            ->assertSessionHas('error');

        $this->assertGuest();
        $this->assertNull($agent->user->fresh()->google_id);
    }

    public function test_sales_agents_cannot_escalate_via_staff_routes(): void
    {
        $agent = $this->makeAgent('escalateagent@example.com');
        $admin = $this->makeSuperAdmin();
        $session = $this->adminSession($admin);

        // Sales agents are not staff accounts and are excluded from staff management.
        $session->put(route('admin.staff.update', $agent->user), [
            'name' => 'Escalated',
            'email' => $agent->user->email,
            'role' => 'super_admin',
            'password' => 'escalate123',
            'is_active' => '1',
        ])->assertStatus(404);

        $session->delete(route('admin.staff.destroy', $agent->user))->assertStatus(404);
        $this->assertSame('sales_agent', $agent->user->fresh()->role);
        $this->assertEmpty($agent->user->fresh()->permissions);
        $this->assertTrue($agent->user->fresh()->is_active);
    }

    public function test_admin_sales_permissions_are_enforced_per_route(): void
    {
        $this->makeCustomRole('sales_agents_only', ['sales_agents.view']);
        $viewer = $this->makeStaff('sales_agents_only');
        $session = $this->adminSession($viewer);

        $session->get(route('admin.sales.index'))->assertOk();

        $session->get(route('admin.sales.coupons'))->assertRedirect(route('admin.dashboard'));
        $session->get(route('admin.sales.commissions'))->assertRedirect(route('admin.dashboard'));
        $session->get(route('admin.sales.reports'))->assertRedirect(route('admin.dashboard'));

        $session->post(route('admin.sales.agents.store'), [
            'name' => 'Nope',
            'email' => 'nope@example.com',
            'password' => 'secret1234',
            'commission_rate' => 5,
        ])->assertRedirect(route('admin.dashboard'));
        $this->assertDatabaseMissing('users', ['email' => 'nope@example.com']);

        $agent = $this->makeAgent('permagent@example.com');
        $coupon = $this->makeCoupon($agent);

        $session->put(route('admin.sales.agents.update', $agent), [
            'name' => 'Tampered',
            'email' => $agent->user->email,
            'commission_rate' => 99,
        ])->assertRedirect(route('admin.dashboard'));
        $this->assertSame('10.00', $agent->fresh()->commission_rate);

        $session->get(route('admin.sales.agents.show', $agent))->assertOk();

        $session->post(route('admin.sales.coupons.store'), [
            'sales_agent_id' => $agent->id,
            'code' => 'BLOCKED',
            'discount_type' => 'fixed',
            'value' => 100,
            'per_student_limit' => 1,
        ])->assertRedirect(route('admin.dashboard'));
        $this->assertDatabaseMissing('coupons', ['code' => 'BLOCKED']);

        $session->post(route('admin.sales.coupons.toggle', $coupon))->assertRedirect(route('admin.dashboard'));
        $this->assertTrue((bool) $coupon->fresh()->is_active);

        $session->post(route('admin.sales.agents.toggle', $agent))->assertRedirect(route('admin.dashboard'));
        $this->assertTrue((bool) $agent->fresh()->is_active);

        // Coupons-only role lands on coupon management and cannot manage agents.
        $this->makeCustomRole('coupons_only', ['coupons.view']);
        $couponViewer = $this->makeStaff('coupons_only');
        $this->adminSession($couponViewer)->get(route('admin.sales.index'))
            ->assertRedirect(route('admin.sales.coupons'));
        $this->adminSession($couponViewer)->post(route('admin.sales.coupons.store'), [
            'sales_agent_id' => $agent->id,
            'code' => 'BLOCKED2',
            'discount_type' => 'fixed',
            'value' => 100,
            'per_student_limit' => 1,
        ])->assertRedirect(route('admin.dashboard'));

        // Commission actions require their dedicated permissions.
        $student = User::factory()->create(['role' => 'student']);
        $course = $this->makeCourse('perm-course');
        $order = $this->makePaidOrder($student, $course, $agent, $coupon);
        $commission = Commission::create([
            'sales_agent_id' => $agent->id,
            'coupon_id' => $coupon->id,
            'order_id' => $order->id,
            'user_id' => $student->id,
            'commission_rate' => 10,
            'basis_amount' => 800000,
            'commission_amount' => 80000,
            'status' => Commission::STATUS_PENDING,
        ]);

        $session->post(route('admin.sales.commissions.approve', $commission))
            ->assertRedirect(route('admin.dashboard'));
        $this->assertSame(Commission::STATUS_PENDING, $commission->fresh()->status);

        $session->post(route('admin.sales.commissions.reverse', $commission), ['reason' => 'Nope'])
            ->assertRedirect(route('admin.dashboard'));
        $this->assertSame(Commission::STATUS_PENDING, $commission->fresh()->status);

        $session->post(route('admin.sales.payouts.store'), [
            'sales_agent_id' => $agent->id,
            'commission_ids' => [$commission->id],
            'payout_date' => now()->toDateString(),
            'method' => 'cash',
        ])->assertRedirect(route('admin.dashboard'));
        $this->assertDatabaseCount('sales_payouts', 0);
    }

    public function test_admin_coupon_validation_and_management(): void
    {
        $admin = $this->makeSuperAdmin();
        $session = $this->adminSession($admin);
        $agent = $this->makeAgent('couponagent@example.com');

        $session->post(route('admin.sales.coupons.store'), [
            'sales_agent_id' => $agent->id,
            'code' => '  summer25 ',
            'discount_type' => 'percentage',
            'value' => 25,
            'min_order_amount' => 5000,
            'max_discount_amount' => 1000,
            'starts_at' => now()->subDay()->format('Y-m-d H:i:s'),
            'expires_at' => now()->addMonth()->format('Y-m-d H:i:s'),
            'usage_limit' => 50,
            'per_student_limit' => 2,
            'is_active' => '1',
        ])->assertRedirect();

        $coupon = Coupon::where('code', 'SUMMER25')->first();
        $this->assertNotNull($coupon);
        $this->assertSame('25.00', $coupon->value);
        $this->assertSame($admin->id, (int) $coupon->created_by);
        $this->assertTrue($coupon->is_active);

        // Duplicate after normalization (lowercase) and invalid values are blocked.
        $session->post(route('admin.sales.coupons.store'), [
            'sales_agent_id' => $agent->id,
            'code' => 'summer25',
            'discount_type' => 'fixed',
            'value' => 100,
            'per_student_limit' => 1,
        ])->assertSessionHasErrors('code');

        $session->post(route('admin.sales.coupons.store'), [
            'sales_agent_id' => $agent->id,
            'code' => 'TOOBIG',
            'discount_type' => 'percentage',
            'value' => 101,
            'per_student_limit' => 1,
        ])->assertSessionHasErrors('value');

        $session->post(route('admin.sales.coupons.store'), [
            'sales_agent_id' => $agent->id,
            'code' => 'ZERO',
            'discount_type' => 'fixed',
            'value' => 0,
            'per_student_limit' => 1,
        ])->assertSessionHasErrors('value');

        $session->post(route('admin.sales.coupons.store'), [
            'sales_agent_id' => $agent->id,
            'code' => 'BADDATE',
            'discount_type' => 'fixed',
            'value' => 100,
            'starts_at' => now()->format('Y-m-d H:i:s'),
            'expires_at' => now()->subDay()->format('Y-m-d H:i:s'),
            'per_student_limit' => 1,
        ])->assertSessionHasErrors('expires_at');

        $session->post(route('admin.sales.coupons.store'), [
            'sales_agent_id' => $agent->id,
            'code' => 'BADCHARS!',
            'discount_type' => 'fixed',
            'value' => 100,
            'per_student_limit' => 1,
        ])->assertSessionHasErrors('code');

        $session->post(route('admin.sales.coupons.store'), [
            'sales_agent_id' => 9999,
            'code' => 'NOAGENT',
            'discount_type' => 'fixed',
            'value' => 100,
            'per_student_limit' => 1,
        ])->assertSessionHasErrors('sales_agent_id');

        $session->put(route('admin.sales.coupons.update', $coupon), [
            'sales_agent_id' => $agent->id,
            'code' => 'summer30',
            'discount_type' => 'fixed',
            'value' => 300,
            'usage_limit' => 25,
            'per_student_limit' => 1,
            'is_active' => '1',
        ])->assertRedirect();
        $coupon->refresh();
        $this->assertSame('SUMMER30', $coupon->code);
        $this->assertSame(Coupon::TYPE_FIXED, $coupon->discount_type);
        $this->assertSame('300.00', $coupon->value);
        $this->assertNull($coupon->max_discount_amount);

        $session->post(route('admin.sales.coupons.toggle', $coupon))->assertRedirect();
        $this->assertFalse($coupon->fresh()->is_active);
        $session->post(route('admin.sales.coupons.toggle', $coupon))->assertRedirect();
        $this->assertTrue($coupon->fresh()->is_active);
    }

    public function test_coupon_service_enforces_rules_and_calculates_discounts(): void
    {
        $service = app(CouponService::class);
        $agent = $this->makeAgent('serviceagent@example.com', 10);
        $student = User::factory()->create(['role' => 'student']);
        $studentTwo = User::factory()->create(['role' => 'student']);
        $course = $this->makeCourse('service-course', null, ['price' => 'Rs. 10,000']);
        $amount = $course->priceInPaisa();
        $this->assertSame(1000000, $amount);

        $percent = $this->makeCoupon($agent, [
            'code' => 'PERCENT20',
            'discount_type' => Coupon::TYPE_PERCENTAGE,
            'value' => 20,
            'max_discount_amount' => 1000,
        ]);

        $calc = $service->validateCode('percent20', $student, $amount);
        $this->assertSame(100000, $calc['discount_paisa']);
        $this->assertSame(900000, $calc['final_paisa']);
        $this->assertSame(1000000, $calc['original_paisa']);

        $fixed = $this->makeCoupon($agent, [
            'code' => 'FLAT500',
            'discount_type' => Coupon::TYPE_FIXED,
            'value' => 500,
        ]);
        $calc = $service->validateCode('FLAT500', $student, $amount);
        $this->assertSame(50000, $calc['discount_paisa']);
        $this->assertSame(950000, $calc['final_paisa']);

        // Percentage without a cap.
        $plain = $this->makeCoupon($agent, ['code' => 'PLAIN15', 'value' => 15]);
        $this->assertSame(150000, $service->validateCode('PLAIN15', $student, $amount)['discount_paisa']);

        $this->assertCouponRejected(fn () => $service->validateCode('MISSING', $student, $amount), 'does not exist');

        $inactive = $this->makeCoupon($agent, ['code' => 'INACTIVE', 'is_active' => false]);
        $this->assertCouponRejected(fn () => $service->validateCode('INACTIVE', $student, $amount), 'inactive');

        $expired = $this->makeCoupon($agent, ['code' => 'EXPIRED', 'expires_at' => now()->subMinute()]);
        $this->assertCouponRejected(fn () => $service->validateCode('EXPIRED', $student, $amount), 'expired');

        $future = $this->makeCoupon($agent, ['code' => 'NOTYET', 'starts_at' => now()->addDay()]);
        $this->assertCouponRejected(fn () => $service->validateCode('NOTYET', $student, $amount), 'not active yet');

        $minOrder = $this->makeCoupon($agent, ['code' => 'MIN20000', 'value' => 10, 'min_order_amount' => 20000]);
        $this->assertCouponRejected(fn () => $service->validateCode('MIN20000', $student, $amount), 'minimum course fee');

        $tooMuch = $this->makeCoupon($agent, ['code' => 'TOOMUCH', 'discount_type' => Coupon::TYPE_FIXED, 'value' => 10000]);
        $this->assertCouponRejected(fn () => $service->validateCode('TOOMUCH', $student, $amount), 'cannot cover the full course fee');

        $overfull = $this->makeCoupon($agent, ['code' => 'OVERFULL', 'discount_type' => Coupon::TYPE_FIXED, 'value' => 12000]);
        $this->assertCouponRejected(fn () => $service->validateCode('OVERFULL', $student, $amount), 'cannot cover the full course fee');

        $hundred = $this->makeCoupon($agent, ['code' => 'HUNDRED', 'value' => 100]);
        $this->assertCouponRejected(fn () => $service->validateCode('HUNDRED', $student, $amount), 'cannot cover the full course fee');

        // Free courses cannot use coupons.
        $this->assertCouponRejected(fn () => $service->validateCode('PLAIN15', $student, 0), 'paid courses');

        // Inactive agent disables coupon availability.
        $inactiveAgent = $this->makeAgent('inactiveagent@example.com', 10, false);
        $agentCoupon = $this->makeCoupon($inactiveAgent, ['code' => 'AGENTOFF']);
        $this->assertCouponRejected(fn () => $service->validateCode('AGENTOFF', $student, $amount), 'agent is inactive');

        // Total usage limit is shared across students, including active reservations.
        $limited = $this->makeCoupon($agent, ['code' => 'ONCE', 'usage_limit' => 1, 'per_student_limit' => 5]);
        $calc = $service->calculate($limited, $student, $amount);
        $order = $this->makeOrder($student, $course, [
            'amount' => $calc['final_paisa'],
            'original_amount' => $amount,
            'discount_amount' => $calc['discount_paisa'],
        ]);
        $service->reserve($limited, $order, $student, $calc);
        $this->assertCouponRejected(fn () => $service->validateCode('ONCE', $studentTwo, $amount), 'maximum usage limit');

        // Per-student limit applies per coupon.
        $perStudent = $this->makeCoupon($agent, ['code' => 'PERSTUDENT', 'value' => 5, 'usage_limit' => null, 'per_student_limit' => 1]);
        $calc = $service->calculate($perStudent, $student, $amount);
        $orderTwo = $this->makeOrder($student, $course, [
            'amount' => $calc['final_paisa'],
            'original_amount' => $amount,
            'discount_amount' => $calc['discount_paisa'],
        ]);
        $service->reserve($perStudent, $orderTwo, $student, $calc);
        $this->assertCouponRejected(fn () => $service->validateCode('PERSTUDENT', $student, $amount), 'already reached the usage limit');
        $this->assertSame(950000, $service->validateCode('PERSTUDENT', $studentTwo, $amount)['final_paisa']);

        // Released reservations no longer consume the limit.
        $service->release($orderTwo);
        $this->assertSame(950000, $service->validateCode('PERSTUDENT', $student, $amount)['final_paisa']);

        // Redeemed usage counts even after reservation expiry.
        $redeemed = $this->makeCoupon($agent, ['code' => 'REDEEMED', 'usage_limit' => 1, 'per_student_limit' => 5]);
        $calc = $service->calculate($redeemed, $student, $amount);
        $orderThree = $this->makeOrder($student, $course, [
            'amount' => $calc['final_paisa'],
            'original_amount' => $amount,
            'discount_amount' => $calc['discount_paisa'],
        ]);
        $usage = $service->reserve($redeemed, $orderThree, $student, $calc);
        $service->markRedeemed($orderThree);
        $this->assertCouponRejected(fn () => $service->validateCode('REDEEMED', $studentTwo, $amount), 'maximum usage limit');
    }

    public function test_checkout_coupon_validation_and_redirect(): void
    {
        $agent = $this->makeAgent('checkoutagent@example.com', 10);
        $coupon = $this->makeCoupon($agent, ['code' => 'CHECK20', 'value' => 20]);
        $course = $this->makeCourse('checkout-course', null, ['price' => 'Rs. 10,000']);
        $student = User::factory()->create(['role' => 'student']);

        $this->actingAs($student)
            ->post(route('checkout.coupon', $course->slug), ['coupon_code' => 'check20'])
            ->assertRedirect(route('checkout', ['course' => $course->slug, 'coupon' => 'CHECK20']))
            ->assertSessionHas('success');

        $this->actingAs($student)
            ->get(route('checkout', ['course' => $course->slug, 'coupon' => 'CHECK20']))
            ->assertOk()
            ->assertViewHas('couponCode', 'CHECK20')
            ->assertViewHas('couponCalc', fn ($calc) => $calc['discount_paisa'] === 200000 && $calc['final_paisa'] === 800000);

        $expired = $this->makeCoupon($agent, ['code' => 'OLDCODE', 'expires_at' => now()->subMinute()]);
        $this->actingAs($student)
            ->from(route('checkout', ['course' => $course->slug]))
            ->post(route('checkout.coupon', $course->slug), ['coupon_code' => 'OLDCODE'])
            ->assertRedirect(route('checkout', ['course' => $course->slug]))
            ->assertSessionHasErrors('coupon_code')
            ->assertSessionHas('error');

        $this->actingAs($student)
            ->post(route('checkout.coupon', $course->slug), [])
            ->assertSessionHasErrors('coupon_code');
    }

    public function test_coupon_checkout_uses_backend_amount_and_creates_commission_once(): void
    {
        $agent = $this->makeAgent('payagent@example.com', 10);
        $coupon = $this->makeCoupon($agent, [
            'code' => 'SAVE20',
            'discount_type' => Coupon::TYPE_PERCENTAGE,
            'value' => 20,
            'per_student_limit' => 1,
        ]);
        $course = $this->makeCourse('pay-course', null, ['price' => 'Rs. 10,000']);
        $student = User::factory()->create(['role' => 'student', 'phone' => '03000000000']);

        $fake = Mockery::mock(SafepayService::class);
        $fake->shouldReceive('isConfigured')->andReturn(true);
        $fake->shouldReceive('createTracker')
            ->once()
            ->with(800000, Mockery::type('string'))
            ->andReturn(['tracker' => 'trk_paid_1', 'state' => 'TRACKER_CREATED', 'raw' => []]);
        $fake->shouldReceive('createPassport')->once()->andReturn('tbt_token');
        $fake->shouldReceive('checkoutUrl')->once()->andReturn('https://sandbox.example/pay');
        $this->app->instance(SafepayService::class, $fake);

        $this->actingAs($student)->post(route('checkout.pay', $course->slug), [
            'name' => 'Student One',
            'email' => $student->email,
            'phone' => '03000000000',
            'coupon_code' => ' save20 ',
            'amount' => 1,
            'discount_amount' => 999999,
            'final_amount' => 1,
        ])->assertRedirect('https://sandbox.example/pay');

        $order = Order::first();
        $this->assertNotNull($order);
        $this->assertSame(800000, $order->amount);
        $this->assertSame(1000000, $order->original_amount);
        $this->assertSame(200000, $order->discount_amount);
        $this->assertSame($coupon->id, $order->coupon_id);
        $this->assertSame('SAVE20', $order->coupon_code);
        $this->assertSame($agent->id, $order->sales_agent_id);
        $this->assertSame(Order::STATUS_PENDING, $order->status);
        $this->assertSame('trk_paid_1', $order->gateway_tracker);

        $usage = CouponUsage::where('order_id', $order->id)->first();
        $this->assertNotNull($usage);
        $this->assertSame(CouponUsage::STATUS_RESERVED, $usage->status);
        $this->assertSame(200000, $usage->discount_amount);
        $this->assertSame(800000, $usage->final_amount);
        $this->assertSame(0, Commission::count());

        // Pending tracker state stores state only.
        $payments = app(PaymentService::class);
        $this->assertFalse($payments->applyTracker($order, ['state' => 'TRACKER_PENDING', 'amount' => null]));
        $this->assertSame(Order::STATUS_PENDING, $order->fresh()->status);
        $this->assertSame(0, Commission::count());

        // Confirmed payment: paid order, redeemed usage, enrollment and one pending commission.
        $this->assertTrue($payments->applyTracker($order->fresh(), ['state' => 'TRACKER_ENDED', 'amount' => 800000]));
        $order->refresh();

        $this->assertSame(Order::STATUS_PAID, $order->status);
        $this->assertNotNull($order->paid_at);
        $this->assertSame(CouponUsage::STATUS_REDEEMED, $usage->fresh()->status);
        $this->assertNotNull($usage->fresh()->redeemed_at);
        $this->assertSame(1, Enrollment::count());
        $this->assertTrue($student->fresh()->hasAccessToCourse($course->id));

        $commission = Commission::first();
        $this->assertNotNull($commission);
        $this->assertSame($agent->id, $commission->sales_agent_id);
        $this->assertSame($coupon->id, $commission->coupon_id);
        $this->assertSame($order->id, $commission->order_id);
        $this->assertSame($student->id, $commission->user_id);
        $this->assertSame('trk_paid_1', $commission->payment_reference);
        $this->assertSame('10.00', $commission->commission_rate);
        $this->assertSame(800000, $commission->basis_amount);
        $this->assertSame(80000, $commission->commission_amount);
        $this->assertSame(Commission::STATUS_PENDING, $commission->status);

        // Repeated callbacks are idempotent.
        $this->assertTrue($payments->applyTracker($order->fresh(), ['state' => 'TRACKER_ENDED', 'amount' => 800000]));
        $this->assertSame(1, Enrollment::count());
        $this->assertSame(1, Commission::count());
        $this->assertSame(1, CouponUsage::count());
        $this->assertSame(80000, $commission->fresh()->commission_amount);

        // Same student cannot reuse the coupon after a confirmed redemption.
        $this->assertCouponRejected(
            fn () => app(CouponService::class)->validateCode('SAVE20', $student, 1000000),
            'already reached the usage limit'
        );
        // A second student also cannot use it because per-student limit is per student, but limit is 1 per student and unlimited total.
        $studentTwo = User::factory()->create(['role' => 'student']);
        $this->assertSame(800000, app(CouponService::class)->validateCode('SAVE20', $studentTwo, 1000000)['final_paisa']);
    }

    public function test_cancelled_failed_and_mismatched_payments_release_coupon_without_commission(): void
    {
        $agent = $this->makeAgent('releaseagent@example.com', 10);
        $coupon = $this->makeCoupon($agent, ['code' => 'RELEASE', 'value' => 20, 'per_student_limit' => 1]);
        $course = $this->makeCourse('release-course', null, ['price' => 'Rs. 10,000']);
        $student = User::factory()->create(['role' => 'student', 'phone' => '03000000001']);

        $fake = Mockery::mock(SafepayService::class);
        $fake->shouldReceive('isConfigured')->andReturn(true);
        $fake->shouldReceive('createTracker')->times(2)->andReturnUsing(function () {
            static $i = 0;
            $i++;
            return ['tracker' => 'trk_release_' . $i, 'state' => 'TRACKER_CREATED', 'raw' => []];
        });
        $fake->shouldReceive('createPassport')->times(2)->andReturn('tbt');
        $fake->shouldReceive('checkoutUrl')->times(2)->andReturn('https://sandbox.example/pay');
        $this->app->instance(SafepayService::class, $fake);

        $this->actingAs($student)->post(route('checkout.pay', $course->slug), [
            'name' => 'Student One',
            'email' => $student->email,
            'phone' => '03000000001',
            'coupon_code' => 'RELEASE',
        ])->assertRedirect('https://sandbox.example/pay');

        $order = Order::first();
        $payments = app(PaymentService::class);
        $this->assertFalse($payments->applyTracker($order, ['state' => 'TRACKER_CANCELLED', 'amount' => null]));

        $this->assertSame(Order::STATUS_CANCELLED, $order->fresh()->status);
        $this->assertSame(CouponUsage::STATUS_RELEASED, CouponUsage::where('order_id', $order->id)->first()->status);
        $this->assertSame(0, Commission::count());
        $this->assertSame(0, Enrollment::count());
        $this->assertFalse($student->fresh()->hasAccessToCourse($course->id));

        // The released coupon can be used again by the same student.
        $this->actingAs($student)->post(route('checkout.pay', $course->slug), [
            'name' => 'Student One',
            'email' => $student->email,
            'phone' => '03000000001',
            'coupon_code' => 'RELEASE',
        ])->assertRedirect('https://sandbox.example/pay');

        $secondOrder = Order::orderByDesc('id')->first();
        $this->assertNotSame($order->id, $secondOrder->id);

        // A mismatched paid amount fails the order and releases the reservation.
        $this->assertFalse($payments->applyTracker($secondOrder, ['state' => 'TRACKER_ENDED', 'amount' => 100]));
        $this->assertSame(Order::STATUS_FAILED, $secondOrder->fresh()->status);
        $this->assertSame(CouponUsage::STATUS_RELEASED, CouponUsage::where('order_id', $secondOrder->id)->first()->status);
        $this->assertSame(0, Commission::count());
        $this->assertSame(0, Enrollment::count());
    }

    public function test_late_tracker_events_never_downgrade_paid_order(): void
    {
        $agent = $this->makeAgent('lateagent@example.com', 10);
        $coupon = $this->makeCoupon($agent, ['code' => 'LATE20', 'value' => 20]);
        $course = $this->makeCourse('late-course', null, ['price' => 'Rs. 10,000']);
        $student = User::factory()->create(['role' => 'student', 'phone' => '03000000003']);

        $fake = Mockery::mock(SafepayService::class);
        $fake->shouldReceive('isConfigured')->andReturn(true);
        $fake->shouldReceive('createTracker')->once()->andReturn(['tracker' => 'trk_late_1', 'state' => 'TRACKER_CREATED', 'raw' => []]);
        $fake->shouldReceive('createPassport')->once()->andReturn('tbt');
        $fake->shouldReceive('checkoutUrl')->once()->andReturn('https://sandbox.example/pay');
        $this->app->instance(SafepayService::class, $fake);

        $this->actingAs($student)->post(route('checkout.pay', $course->slug), [
            'name' => 'Student One',
            'email' => $student->email,
            'phone' => '03000000003',
            'coupon_code' => 'LATE20',
        ])->assertRedirect('https://sandbox.example/pay');

        $order = Order::first();
        $payments = app(PaymentService::class);

        $this->assertTrue($payments->applyTracker($order, ['state' => 'TRACKER_ENDED', 'amount' => 800000]));
        $order->refresh();
        $this->assertSame(Order::STATUS_PAID, $order->status);

        $usage = CouponUsage::where('order_id', $order->id)->first();
        $this->assertSame(CouponUsage::STATUS_REDEEMED, $usage->status);
        $redeemedAt = $usage->redeemed_at->toDateTimeString();
        $commissionId = Commission::first()->id;

        // A late mismatch, cancellation or expiry must never rewrite a paid order.
        $this->assertTrue($payments->applyTracker($order, ['state' => 'TRACKER_ENDED', 'amount' => 100]));
        $this->assertFalse($payments->applyTracker($order, ['state' => 'TRACKER_CANCELLED']));
        $this->assertFalse($payments->applyTracker($order, ['state' => 'TRACKER_EXPIRED']));
        $payments->markCancelled($order);

        $order->refresh();
        $this->assertSame(Order::STATUS_PAID, $order->status);
        $this->assertNull($order->failure_reason);
        $this->assertSame(CouponUsage::STATUS_REDEEMED, $usage->fresh()->status);
        $this->assertSame(1, Commission::count());
        $this->assertSame($commissionId, Commission::first()->id);
        $this->assertSame(1, Enrollment::count());

        // Duplicate paid callbacks stay idempotent and preserve the redemption timestamp.
        Carbon::setTestNow(Carbon::now()->addMinutes(5));
        $this->assertTrue($payments->applyTracker($order, ['state' => 'TRACKER_ENDED', 'amount' => 800000]));
        Carbon::setTestNow();

        $this->assertSame($redeemedAt, $usage->fresh()->redeemed_at->toDateTimeString());
        $this->assertSame(1, Commission::count());
        $this->assertSame(1, Enrollment::count());
        $this->assertSame(80000, Commission::first()->commission_amount);
    }

    public function test_released_reservation_redeems_only_with_valid_payment_and_expired_reservations_free_capacity(): void
    {
        $agent = $this->makeAgent('release2agent@example.com', 10);
        $coupon = $this->makeCoupon($agent, [
            'code' => 'RELEASED20',
            'value' => 20,
            'usage_limit' => 1,
            'per_student_limit' => 1,
        ]);
        $course = $this->makeCourse('released-course', null, ['price' => 'Rs. 10,000']);
        $student = User::factory()->create(['role' => 'student', 'phone' => '03000000004']);

        $fake = Mockery::mock(SafepayService::class);
        $fake->shouldReceive('isConfigured')->andReturn(true);
        $fake->shouldReceive('createTracker')->once()->andReturn(['tracker' => 'trk_released_1', 'state' => 'TRACKER_CREATED', 'raw' => []]);
        $fake->shouldReceive('createPassport')->once()->andReturn('tbt');
        $fake->shouldReceive('checkoutUrl')->once()->andReturn('https://sandbox.example/pay');
        $this->app->instance(SafepayService::class, $fake);

        $this->actingAs($student)->post(route('checkout.pay', $course->slug), [
            'name' => 'Student One',
            'email' => $student->email,
            'phone' => '03000000004',
            'coupon_code' => 'RELEASED20',
        ])->assertRedirect('https://sandbox.example/pay');

        $order = Order::first();
        $payments = app(PaymentService::class);
        $couponService = app(CouponService::class);

        $this->assertFalse($payments->applyTracker($order, ['state' => 'TRACKER_CANCELLED']));
        $usage = CouponUsage::where('order_id', $order->id)->first();
        $this->assertSame(Order::STATUS_CANCELLED, $order->fresh()->status);
        $this->assertSame(CouponUsage::STATUS_RELEASED, $usage->status);
        $this->assertSame(0, $couponService->usageCount($coupon));

        // Validation alone does not redeem a released reservation.
        $calc = $couponService->validateCode('RELEASED20', $student, 1000000);
        $this->assertSame(800000, $calc['final_paisa']);
        $this->assertSame(CouponUsage::STATUS_RELEASED, $usage->fresh()->status);

        // Only a valid payment re-activates the reservation as a redemption.
        $this->assertTrue($payments->applyTracker($order, ['state' => 'TRACKER_ENDED', 'amount' => 800000]));
        $this->assertSame(Order::STATUS_PAID, $order->fresh()->status);
        $this->assertSame(CouponUsage::STATUS_REDEEMED, $usage->fresh()->status);
        $this->assertSame(1, Commission::count());

        // A reservation older than the TTL no longer consumes usage capacity.
        $secondAgent = $this->makeAgent('expiredagent@example.com', 10);
        $expiredCoupon = $this->makeCoupon($secondAgent, [
            'code' => 'EXPIRED20',
            'value' => 20,
            'usage_limit' => 1,
            'per_student_limit' => 1,
        ]);
        $otherStudent = User::factory()->create(['role' => 'student']);
        $oldOrder = $this->makeOrder($otherStudent, $course);
        $oldUsage = CouponUsage::create([
            'coupon_id' => $expiredCoupon->id,
            'order_id' => $oldOrder->id,
            'user_id' => $otherStudent->id,
            'sales_agent_id' => $secondAgent->id,
            'status' => CouponUsage::STATUS_RESERVED,
            'original_amount' => 1000000,
            'discount_amount' => 200000,
            'final_amount' => 800000,
        ]);
        CouponUsage::whereKey($oldUsage->id)->update([
            'created_at' => now()->subHours(CouponService::RESERVATION_TTL_HOURS + 1),
        ]);

        $this->assertSame(0, $couponService->usageCount($expiredCoupon));
        $newStudent = User::factory()->create(['role' => 'student']);
        $expiredCalc = $couponService->validateCode('EXPIRED20', $newStudent, 1000000);
        $this->assertSame(800000, $expiredCalc['final_paisa']);
    }

    public function test_final_coupon_usage_is_rejected_for_second_and_repeat_checkout_attempts(): void
    {
        $agent = $this->makeAgent('finalagent@example.com', 10);
        $coupon = $this->makeCoupon($agent, [
            'code' => 'FINAL20',
            'value' => 20,
            'usage_limit' => 1,
            'per_student_limit' => 1,
        ]);
        $course = $this->makeCourse('final-course', null, ['price' => 'Rs. 10,000']);
        $studentA = User::factory()->create(['role' => 'student']);
        $studentB = User::factory()->create(['role' => 'student']);

        $fake = Mockery::mock(SafepayService::class);
        $fake->shouldReceive('isConfigured')->andReturn(true);
        $fake->shouldReceive('createTracker')->once()->andReturn(['tracker' => 'trk_final_1', 'state' => 'TRACKER_CREATED', 'raw' => []]);
        $fake->shouldReceive('createPassport')->once()->andReturn('tbt');
        $fake->shouldReceive('checkoutUrl')->once()->andReturn('https://sandbox.example/pay');
        $this->app->instance(SafepayService::class, $fake);

        $payments = app(PaymentService::class);
        [$order] = $payments->startCheckout($studentA, $course, [
            'name' => 'Student A',
            'email' => $studentA->email,
            'phone' => '03000000005',
        ], 'FINAL20');

        $this->assertSame(Order::STATUS_PENDING, $order->status);
        $this->assertSame(CouponUsage::STATUS_RESERVED, CouponUsage::where('order_id', $order->id)->first()->status);
        $this->assertSame(1, app(CouponService::class)->usageCount($coupon));

        $payerB = [
            'name' => 'Student B',
            'email' => $studentB->email,
            'phone' => '03000000006',
        ];

        $this->assertCouponRejected(
            fn () => app(CouponService::class)->validateCode('FINAL20', $studentB, 1000000),
            'maximum usage limit'
        );
        $this->assertCouponRejected(
            fn () => $payments->startCheckout($studentB, $course, $payerB, 'FINAL20'),
            'maximum usage limit'
        );
        $this->assertCouponRejected(
            fn () => $payments->startCheckout($studentA, $course, [
                'name' => 'Student A',
                'email' => $studentA->email,
                'phone' => '03000000005',
            ], 'FINAL20'),
            'maximum usage limit'
        );

        $this->assertSame(1, Order::count());
        $this->assertSame(1, CouponUsage::count());
        $this->assertSame(0, Commission::count());
    }

    public function test_signed_webhook_confirms_payment_idempotently(): void
    {
        config([
            'services.safepay.webhook_secret' => 'test-sales-webhook-secret',
            'services.safepay.public_key' => 'pub_test',
            'services.safepay.secret_key' => 'sec_test',
        ]);

        $agent = $this->makeAgent('webhookagent@example.com', 10);
        $coupon = $this->makeCoupon($agent, ['code' => 'HOOK20', 'value' => 20]);
        $course = $this->makeCourse('hook-course', null, ['price' => 'Rs. 10,000']);
        $student = User::factory()->create(['role' => 'student', 'phone' => '03000000002']);

        $fake = Mockery::mock(SafepayService::class)->makePartial();
        $fake->shouldReceive('isConfigured')->andReturn(true);
        $fake->shouldReceive('createTracker')->once()->andReturn(['tracker' => 'trk_hook_1', 'state' => 'TRACKER_CREATED', 'raw' => []]);
        $fake->shouldReceive('createPassport')->once()->andReturn('tbt');
        $fake->shouldReceive('checkoutUrl')->once()->andReturn('https://sandbox.example/pay');
        $fake->shouldReceive('fetchTracker')
            ->once()
            ->with('trk_hook_1')
            ->andReturn(['state' => 'TRACKER_ENDED', 'amount' => 800000, 'currency' => 'PKR', 'raw' => []]);
        $this->app->instance(SafepayService::class, $fake);

        $this->actingAs($student)->post(route('checkout.pay', $course->slug), [
            'name' => 'Student One',
            'email' => $student->email,
            'phone' => '03000000002',
            'coupon_code' => 'HOOK20',
        ])->assertRedirect('https://sandbox.example/pay');

        $order = Order::first();
        $this->assertSame(Order::STATUS_PENDING, $order->status);

        $payload = [
            'type' => 'payment.succeeded',
            'data' => [
                'tracker' => ['token' => 'trk_hook_1'],
                'metadata' => ['order_id' => ['value' => $order->reference]],
            ],
        ];
        $raw = json_encode($payload);
        $signature = hash_hmac('sha512', json_encode($payload['data'], JSON_UNESCAPED_SLASHES), 'test-sales-webhook-secret');

        $this->call('POST', route('webhooks.safepay'), [], [], [], [
            'HTTP_X-SFPY-SIGNATURE' => $signature,
            'CONTENT_TYPE' => 'application/json',
        ], $raw)->assertOk();

        $this->assertSame(Order::STATUS_PAID, $order->fresh()->status);
        $this->assertSame(CouponUsage::STATUS_REDEEMED, CouponUsage::where('order_id', $order->id)->first()->status);
        $this->assertSame(1, Commission::count());
        $this->assertSame(80000, Commission::first()->commission_amount);
        $this->assertSame(1, Enrollment::count());

        // Duplicate webhook delivery changes nothing and does not call Safepay again.
        $this->call('POST', route('webhooks.safepay'), [], [], [], [
            'HTTP_X-SFPY-SIGNATURE' => $signature,
            'CONTENT_TYPE' => 'application/json',
        ], $raw)->assertOk();

        $this->assertSame(1, Commission::count());
        $this->assertSame(1, Enrollment::count());
        $this->assertSame(1, CouponUsage::count());
    }

    public function test_commission_review_payout_and_reversal_preserve_ledger(): void
    {
        $admin = $this->makeSuperAdmin();
        $session = $this->adminSession($admin);

        $agent = $this->makeAgent('commissionagent@example.com', 10);
        $otherAgent = $this->makeAgent('otheragent@example.com', 10);
        $coupon = $this->makeCoupon($agent, ['code' => 'COMM20', 'value' => 20]);
        $course = $this->makeCourse('commission-course', null, ['price' => 'Rs. 10,000']);
        $student = User::factory()->create(['role' => 'student']);

        $orderA = $this->makePaidOrder($student, $course, $agent, $coupon);
        $orderB = $this->makePaidOrder($student, $course, $agent, $coupon, [
            'reference' => 'ORD-PAY-B',
            'amount' => 900000,
            'original_amount' => 1000000,
            'discount_amount' => 100000,
        ]);
        $orderOther = $this->makePaidOrder($student, $course, $otherAgent, $coupon, [
            'reference' => 'ORD-PAY-OTHER',
        ]);

        $service = app(CommissionService::class);
        $commissionA = $service->createForPaidOrder($orderA);
        $commissionB = $service->createForPaidOrder($orderB);
        $commissionOther = $service->createForPaidOrder($orderOther);
        $this->assertNotNull($commissionA);
        $this->assertSame($commissionA->id, $service->createForPaidOrder($orderA)->id, 'Commission generation must be idempotent.');
        $this->assertSame(80000, $commissionA->commission_amount);
        $this->assertSame(90000, $commissionB->commission_amount);

        // Approval requires a pending commission and a paid order.
        $session->post(route('admin.sales.commissions.approve', $commissionA))->assertRedirect();
        $this->assertSame(Commission::STATUS_APPROVED, $commissionA->fresh()->status);
        $this->assertSame($admin->id, (int) $commissionA->fresh()->reviewed_by);
        $this->assertNotNull($commissionA->fresh()->reviewed_at);

        $session->post(route('admin.sales.commissions.approve', $commissionA))->assertSessionHasErrors('commission');
        $this->assertSame(Commission::STATUS_APPROVED, $commissionA->fresh()->status);

        // Reject requires a reason and only works from pending.
        $session->post(route('admin.sales.commissions.reject', $commissionA), [])->assertSessionHasErrors('reason');
        $session->post(route('admin.sales.commissions.reject', $commissionA), ['reason' => 'Nope'])
            ->assertSessionHasErrors('commission');
        $this->assertSame(Commission::STATUS_APPROVED, $commissionA->fresh()->status);

        $session->post(route('admin.sales.commissions.reject', $commissionB), ['reason' => 'Not eligible'])
            ->assertRedirect();
        $this->assertSame(Commission::STATUS_REJECTED, $commissionB->fresh()->status);
        $this->assertSame('Not eligible', $commissionB->fresh()->rejection_reason);
        $session->post(route('admin.sales.commissions.approve', $commissionB))->assertSessionHasErrors('commission');

        // Payout only accepts approved commissions owned by the selected agent.
        $session->post(route('admin.sales.commissions.approve', $commissionOther))->assertRedirect();
        $this->assertSame(Commission::STATUS_APPROVED, $commissionOther->fresh()->status);

        $session->post(route('admin.sales.payouts.store'), [
            'sales_agent_id' => $agent->id,
            'commission_ids' => [$commissionA->id, $commissionOther->id],
            'payout_date' => now()->toDateString(),
            'method' => 'bank_transfer',
            'transaction_reference' => 'TXN-BAD',
        ])->assertSessionHasErrors('commission_ids');
        $this->assertDatabaseCount('sales_payouts', 0);

        $session->post(route('admin.sales.payouts.store'), [
            'sales_agent_id' => $agent->id,
            'commission_ids' => [$commissionB->id],
            'payout_date' => now()->toDateString(),
            'method' => 'bank_transfer',
        ])->assertSessionHasErrors('commission_ids');

        $session->post(route('admin.sales.payouts.store'), [
            'sales_agent_id' => $agent->id,
            'payout_date' => now()->toDateString(),
            'method' => 'bank_transfer',
        ])->assertSessionHasErrors('commission_ids');

        $session->post(route('admin.sales.payouts.store'), [
            'sales_agent_id' => $agent->id,
            'commission_ids' => [$commissionA->id],
            'payout_date' => now()->toDateString(),
            'method' => 'bank_transfer',
            'transaction_reference' => 'TXN-001',
            'notes' => 'Monthly payout',
        ])->assertSessionHasNoErrors();

        $payout = SalesPayout::first();
        $this->assertNotNull($payout);
        $this->assertSame(80000, $payout->amount);
        $this->assertSame($agent->id, $payout->sales_agent_id);
        $this->assertSame($admin->id, (int) $payout->recorded_by);
        $this->assertSame('bank_transfer', $payout->method);
        $this->assertSame('TXN-001', $payout->transaction_reference);

        $commissionA->refresh();
        $this->assertSame(Commission::STATUS_PAID, $commissionA->status);
        $this->assertSame($payout->id, $commissionA->payout_id);
        $this->assertNotNull($commissionA->paid_at);

        // Re-submitting the same commission cannot create a second payout or alter the paid row.
        $session->post(route('admin.sales.payouts.store'), [
            'sales_agent_id' => $agent->id,
            'commission_ids' => [$commissionA->id],
            'payout_date' => now()->toDateString(),
            'method' => 'cash',
        ])->assertSessionHasErrors('commission_ids');
        $this->assertDatabaseCount('sales_payouts', 1);
        $this->assertSame($payout->id, $commissionA->fresh()->payout_id);

        // Paid commissions can no longer be approved, rejected or paid again.
        $session->post(route('admin.sales.commissions.approve', $commissionA))->assertSessionHasErrors('commission');
        $session->post(route('admin.sales.commissions.reject', $commissionA), ['reason' => 'Late'])->assertSessionHasErrors('commission');
        $this->assertSame(Commission::STATUS_PAID, $commissionA->fresh()->status);

        // Reversal preserves the row and its payout link with an audit reason.
        $session->post(route('admin.sales.commissions.reverse', $commissionA), [])->assertSessionHasErrors('reason');
        $session->post(route('admin.sales.commissions.reverse', $commissionA), ['reason' => 'Chargeback'])
            ->assertRedirect();

        $reversed = $commissionA->fresh();
        $this->assertSame(Commission::STATUS_REVERSED, $reversed->status);
        $this->assertSame(Commission::STATUS_PAID, $reversed->reversed_from_status);
        $this->assertSame($payout->id, $reversed->payout_id);
        $this->assertSame('Chargeback', $reversed->reversal_reason);
        $this->assertSame($admin->id, (int) $reversed->reversed_by);
        $this->assertNotNull($reversed->reversed_at);
        $this->assertDatabaseCount('sales_payouts', 1);
        $this->assertDatabaseCount('commissions', 3);

        // Post-payout reversal creates a traceable debit without altering the payout row.
        $adjustment = CommissionAdjustment::where('commission_id', $commissionA->id)->first();
        $this->assertNotNull($adjustment);
        $this->assertSame($agent->id, $adjustment->sales_agent_id);
        $this->assertSame($payout->id, $adjustment->payout_id);
        $this->assertSame(CommissionAdjustment::TYPE_DEBIT, $adjustment->type);
        $this->assertSame(80000, $adjustment->amount);
        $this->assertSame('Chargeback', $adjustment->reason);
        $this->assertSame($admin->id, (int) $adjustment->created_by);
        $this->assertSame(80000, (int) $payout->fresh()->amount);
        $this->assertSame(1, CommissionAdjustment::count());

        // Admin and agent views reflect the debit while payout history stays gross.
        $session->get(route('admin.sales.agents.show', $agent))
            ->assertOk()
            ->assertViewHas('stats', function (array $stats) {
                return $stats['post_payout_adjustments'] === 80000
                    && $stats['available_balance'] === -80000;
            })
            ->assertSee('Post-payout debits: Rs 800.00');

        $session->get(route('admin.sales.reports'))
            ->assertOk()
            ->assertViewHas('postPayoutAdjustments', 80000);

        $this->actingAs($agent->user)
            ->get(route('agent.dashboard'))
            ->assertOk()
            ->assertViewHas('adjustmentTotal', 80000)
            ->assertViewHas('availableBalance', -80000)
            ->assertSee('Post-payout debits: Rs 800.00');

        // Reversing an approved (unpaid) commission creates no debit adjustment.
        $session->post(route('admin.sales.commissions.reverse', $commissionOther), ['reason' => 'Unpaid correction'])
            ->assertRedirect();
        $this->assertSame(Commission::STATUS_REVERSED, $commissionOther->fresh()->status);
        $this->assertSame(Commission::STATUS_APPROVED, $commissionOther->fresh()->reversed_from_status);
        $this->assertSame(1, CommissionAdjustment::count());

        $session->post(route('admin.sales.commissions.reverse', $commissionA), ['reason' => 'Again'])
            ->assertSessionHasErrors('commission');
        $session->post(route('admin.sales.commissions.reverse', $commissionB), ['reason' => 'Again'])
            ->assertSessionHasErrors('commission');
        $this->assertSame(1, CommissionAdjustment::count());
    }

    public function test_agent_dashboard_is_restricted_and_shows_only_own_records(): void
    {
        $agentA = $this->makeAgent('agenta@example.com', 10);
        $agentB = $this->makeAgent('agentb@example.com', 12);
        $couponA = $this->makeCoupon($agentA, ['code' => 'CODEA']);
        $couponB = $this->makeCoupon($agentB, ['code' => 'CODEB']);
        $course = $this->makeCourse('agent-course', null, ['price' => 'Rs. 10,000']);
        $student = User::factory()->create(['role' => 'student']);

        $orderA = $this->makePaidOrder($student, $course, $agentA, $couponA, ['reference' => 'ORD-AGENT-A']);
        $orderB = $this->makePaidOrder($student, $course, $agentB, $couponB, ['reference' => 'ORD-AGENT-B']);

        $commissionA = Commission::create([
            'sales_agent_id' => $agentA->id,
            'coupon_id' => $couponA->id,
            'order_id' => $orderA->id,
            'user_id' => $student->id,
            'commission_rate' => 10,
            'basis_amount' => 800000,
            'commission_amount' => 80000,
            'status' => Commission::STATUS_PENDING,
        ]);
        Commission::create([
            'sales_agent_id' => $agentB->id,
            'coupon_id' => $couponB->id,
            'order_id' => $orderB->id,
            'user_id' => $student->id,
            'commission_rate' => 12,
            'basis_amount' => 800000,
            'commission_amount' => 96000,
            'status' => Commission::STATUS_PENDING,
        ]);
        $payoutA = SalesPayout::create([
            'sales_agent_id' => $agentA->id,
            'amount' => 50000,
            'method' => 'cash',
            'payout_date' => now()->toDateString(),
        ]);
        SalesPayout::create([
            'sales_agent_id' => $agentB->id,
            'amount' => 70000,
            'method' => 'cash',
            'payout_date' => now()->toDateString(),
        ]);

        // Guest and non-agent users are blocked.
        $this->get(route('agent.dashboard'))->assertRedirect();
        $otherUser = User::factory()->create(['role' => 'student']);
        $this->actingAs($otherUser)->get(route('agent.dashboard'))->assertStatus(403);

        $this->actingAs($agentA->user)
            ->get(route('agent.dashboard'))
            ->assertOk()
            ->assertViewHas('coupons', fn ($coupons) => $coupons->pluck('code')->all() === ['CODEA'])
            ->assertViewHas('orders', fn ($orders) => $orders->pluck('reference')->all() === ['ORD-AGENT-A'])
            ->assertViewHas('commissions', fn ($commissions) => $commissions->pluck('id')->all() === [$commissionA->id])
            ->assertViewHas('payouts', fn ($payouts) => $payouts->pluck('id')->all() === [$payoutA->id])
            ->assertDontSee('CODEB')
            ->assertDontSee('ORD-AGENT-B');

        // Agents cannot use the admin portal even with a forged admin session.
        $this->actingAs($agentA->user)
            ->withSession([
                'admin_user' => [
                    'email' => $agentA->user->email,
                    'role_key' => 'sales_agent',
                    'permissions' => [],
                ],
            ])
            ->get(route('admin.sales.index'))
            ->assertRedirect(route('agent.dashboard'));

        // Direct admin write endpoints are not reachable without a staff session.
        $this->actingAs($agentA->user)
            ->post(route('admin.sales.coupons.store'), [
                'sales_agent_id' => $agentA->id,
                'code' => 'HACKED',
                'discount_type' => 'fixed',
                'value' => 100,
                'per_student_limit' => 1,
            ])->assertRedirect(route('admin.login'));
        $this->assertDatabaseMissing('coupons', ['code' => 'HACKED']);

        // Deactivating the agent immediately locks the dashboard.
        $agentA->update(['is_active' => false]);
        $this->actingAs($agentA->user->fresh())
            ->get(route('agent.dashboard'))
            ->assertRedirect(route('login'))
            ->assertSessionHas('error');
        $this->assertGuest();
    }

    public function test_reports_use_only_paid_orders_and_support_filters(): void
    {
        $admin = $this->makeSuperAdmin();
        $agentA = $this->makeAgent('reporta@example.com', 10);
        $agentB = $this->makeAgent('reportb@example.com', 10);
        $couponA = $this->makeCoupon($agentA, ['code' => 'REPORTA', 'value' => 20]);
        $couponB = $this->makeCoupon($agentB, ['code' => 'REPORTB', 'value' => 10]);
        $course = $this->makeCourse('report-course', null, ['price' => 'Rs. 10,000']);
        $student = User::factory()->create(['role' => 'student']);

        $orderA1 = $this->makePaidOrder($student, $course, $agentA, $couponA, [
            'reference' => 'ORD-REP-A1',
            'paid_at' => Carbon::parse('2026-12-01 10:00:00'),
        ]);
        $orderA2 = $this->makePaidOrder($student, $course, $agentA, $couponA, [
            'reference' => 'ORD-REP-A2',
            'amount' => 900000,
            'original_amount' => 1000000,
            'discount_amount' => 100000,
            'paid_at' => Carbon::parse('2026-12-10 10:00:00'),
        ]);
        $orderB1 = $this->makePaidOrder($student, $course, $agentB, $couponB, [
            'reference' => 'ORD-REP-B1',
            'amount' => 500000,
            'original_amount' => 500000,
            'discount_amount' => 0,
            'paid_at' => Carbon::parse('2026-12-05 10:00:00'),
        ]);
        $pendingOrder = $this->makeOrder($student, $course, [
            'reference' => 'ORD-REP-PENDING',
            'sales_agent_id' => $agentA->id,
            'coupon_id' => $couponA->id,
            'coupon_code' => $couponA->code,
            'status' => Order::STATUS_PENDING,
            'amount' => 800000,
            'original_amount' => 1000000,
            'discount_amount' => 200000,
        ]);
        $this->makeOrder($student, $course, [
            'reference' => 'ORD-REP-FAILED',
            'sales_agent_id' => $agentA->id,
            'coupon_id' => $couponA->id,
            'coupon_code' => $couponA->code,
            'status' => Order::STATUS_FAILED,
        ]);

        $commissionA1 = Commission::create([
            'sales_agent_id' => $agentA->id, 'coupon_id' => $couponA->id, 'order_id' => $orderA1->id,
            'user_id' => $student->id, 'commission_rate' => 10, 'basis_amount' => 800000,
            'commission_amount' => 80000, 'status' => Commission::STATUS_PENDING,
        ]);
        Commission::create([
            'sales_agent_id' => $agentA->id, 'coupon_id' => $couponA->id, 'order_id' => $orderA2->id,
            'user_id' => $student->id, 'commission_rate' => 10, 'basis_amount' => 900000,
            'commission_amount' => 90000, 'status' => Commission::STATUS_PAID,
        ]);
        Commission::create([
            'sales_agent_id' => $agentB->id, 'coupon_id' => $couponB->id, 'order_id' => $orderB1->id,
            'user_id' => $student->id, 'commission_rate' => 10, 'basis_amount' => 500000,
            'commission_amount' => 50000, 'status' => Commission::STATUS_APPROVED,
        ]);
        Commission::create([
            'sales_agent_id' => $agentA->id, 'coupon_id' => $couponA->id, 'order_id' => $pendingOrder->id,
            'user_id' => $student->id, 'commission_rate' => 10, 'basis_amount' => 800000,
            'commission_amount' => 80000, 'status' => Commission::STATUS_PENDING,
        ]);

        $session = $this->adminSession($admin);

        $session->get(route('admin.sales.reports'))
            ->assertOk()
            ->assertViewHas('totals', fn ($totals) => $totals === [
                'orders' => 3,
                'revenue' => 2200000,
                'discount' => 300000,
            ])
            ->assertViewHas('commissionTotals', function ($totals) {
                return $totals['pending']['amount'] === 80000
                    && $totals['approved']['amount'] === 50000
                    && $totals['paid']['amount'] === 90000
                    && $totals['reversed']['amount'] === 0;
            });

        // Date range filter.
        $session->get(route('admin.sales.reports', [
            'date_from' => '2026-12-05',
            'date_to' => '2026-12-10',
        ]))->assertOk()->assertViewHas('totals', fn ($totals) => $totals === [
            'orders' => 2,
            'revenue' => 1400000,
            'discount' => 100000,
        ]);

        // Agent filter.
        $session->get(route('admin.sales.reports', ['agent_id' => $agentA->id]))
            ->assertOk()
            ->assertViewHas('totals', fn ($totals) => $totals === [
                'orders' => 2,
                'revenue' => 1700000,
                'discount' => 300000,
            ]);

        // Coupon filter.
        $session->get(route('admin.sales.reports', ['coupon_id' => $couponB->id]))
            ->assertOk()
            ->assertViewHas('totals', fn ($totals) => $totals === [
                'orders' => 1,
                'revenue' => 500000,
                'discount' => 0,
            ])
            ->assertViewHas('commissionTotals', function ($totals) {
                return $totals['pending']['amount'] === 0
                    && $totals['approved']['amount'] === 50000
                    && $totals['paid']['amount'] === 0;
            });

        // Combined filters.
        $session->get(route('admin.sales.reports', [
            'date_from' => '2026-12-02',
            'date_to' => '2026-12-31',
            'agent_id' => $agentA->id,
            'coupon_id' => $couponA->id,
        ]))->assertOk()->assertViewHas('totals', fn ($totals) => $totals === [
            'orders' => 1,
            'revenue' => 900000,
            'discount' => 100000,
        ]);
    }

    public function test_admin_sales_pages_render_for_super_admin(): void
    {
        $admin = $this->makeSuperAdmin();
        $session = $this->adminSession($admin);

        $agent = $this->makeAgent('renderagent@example.com', 10);
        $coupon = $this->makeCoupon($agent, ['code' => 'RENDER10']);
        $course = $this->makeCourse('render-course', null, ['price' => 'Rs. 10,000']);
        $student = User::factory()->create(['role' => 'student']);
        $order = $this->makePaidOrder($student, $course, $agent, $coupon, ['reference' => 'ORD-RENDER']);
        Commission::create([
            'sales_agent_id' => $agent->id, 'coupon_id' => $coupon->id, 'order_id' => $order->id,
            'user_id' => $student->id, 'commission_rate' => 10, 'basis_amount' => 800000,
            'commission_amount' => 80000, 'status' => Commission::STATUS_PENDING,
        ]);

        $session->get(route('admin.sales.index'))->assertOk()->assertSee('Sales Agents')->assertSee('renderagent@example.com');
        $session->get(route('admin.sales.agents.show', $agent))->assertOk()->assertSee('RENDER10')->assertSee('ORD-RENDER');
        $session->get(route('admin.sales.coupons'))->assertOk()->assertSee('RENDER10');
        $session->get(route('admin.sales.reports'))->assertOk()->assertSee('Agent-wise Sales');
        $session->get(route('admin.sales.commissions'))->assertOk()->assertSee('Commission Ledger');
    }
}
