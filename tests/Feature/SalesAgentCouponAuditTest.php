<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Commission;
use App\Models\Coupon;
use App\Models\Course;
use App\Models\Order;
use App\Models\SalesAgent;
use App\Models\SalesPayout;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Mockery;
use RuntimeException;
use Tests\Concerns\RbacTestHelpers;
use Tests\TestCase;

class SalesAgentCouponAuditTest extends TestCase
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
            'password' => Hash::make('initialAgentSecret123'),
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
        SalesAgent $agent,
        Coupon $coupon,
        string $reference
    ): Order {
        return Order::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'reference' => $reference,
            'amount' => 800000,
            'original_amount' => 1000000,
            'discount_amount' => 200000,
            'coupon_id' => $coupon->id,
            'coupon_code' => $coupon->code,
            'sales_agent_id' => $agent->id,
            'currency' => 'PKR',
            'status' => Order::STATUS_PAID,
            'gateway' => 'safepay',
            'gateway_tracker' => 'track_' . uniqid(),
            'paid_at' => now(),
        ]);
    }

    protected function makeCommission(SalesAgent $agent, Coupon $coupon, Order $order, User $student, int $amount = 80000): Commission
    {
        return Commission::create([
            'sales_agent_id' => $agent->id,
            'coupon_id' => $coupon->id,
            'order_id' => $order->id,
            'user_id' => $student->id,
            'commission_rate' => 10,
            'basis_amount' => 800000,
            'commission_amount' => $amount,
            'status' => Commission::STATUS_PENDING,
        ]);
    }

    protected function rawAuditJson(AuditLog $log): string
    {
        return (string) json_encode(DB::table('audit_logs')->where('id', $log->id)->first());
    }

    public function test_agent_creation_and_update_audit_events_capture_actor_target_and_safe_snapshots(): void
    {
        $admin = $this->makeSuperAdmin([
            'name' => 'Sales Auditor',
            'email' => 'sales.auditor@example.com',
        ]);
        $session = $this->adminSession($admin)
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.40'])
            ->withHeaders(['User-Agent' => 'SalesAuditBrowser/1.0']);

        $session->post(route('admin.sales.agents.store'), [
            'name' => 'Ali Agent',
            'email' => 'Ali.Agent@Example.com',
            'phone' => '03011112222',
            'password' => 'SecretAgentPass!123',
            'commission_rate' => 12.5,
            'is_active' => '1',
        ])->assertRedirect();

        $user = User::where('email', 'ali.agent@example.com')->firstOrFail();
        $agent = SalesAgent::where('user_id', $user->id)->firstOrFail();

        $createdLogs = AuditLog::where('action', 'sales_agent.created')->get();
        $this->assertCount(1, $createdLogs);
        $created = $createdLogs->first();
        $this->assertSame($admin->id, $created->actor_admin_id);
        $this->assertSame('Sales Auditor', $created->actor_name);
        $this->assertSame('sales.auditor@example.com', $created->actor_email);
        $this->assertSame('SalesAgent', $created->target_type);
        $this->assertSame($agent->id, $created->target_id);
        $this->assertSame('203.0.113.40', $created->ip_address);
        $this->assertSame('SalesAuditBrowser/1.0', $created->user_agent);
        $this->assertNotNull($created->created_at);
        $this->assertNull($created->before);
        $this->assertSame([
            'user_id' => $user->id,
            'name' => 'Ali Agent',
            'email' => 'ali.agent@example.com',
            'phone' => '03011112222',
            'role' => 'sales_agent',
            'account_active' => true,
            'is_active' => true,
            'commission_rate' => '12.50',
            'created_by' => $admin->id,
        ], $created->after);
        $this->assertSame(['user_id' => $user->id], $created->metadata);

        $createdRaw = $this->rawAuditJson($created);
        $this->assertStringNotContainsString('SecretAgentPass!123', $createdRaw);
        $this->assertStringNotContainsString((string) $user->password, $createdRaw);
        $this->assertStringNotContainsString('"password"', $createdRaw);

        $session->put(route('admin.sales.agents.update', $agent), [
            'name' => 'Ali Updated',
            'email' => 'ali.agent@example.com',
            'phone' => '03033334444',
            'password' => 'NewSecretPass!456',
            'commission_rate' => 15,
            'is_active' => '1',
            'role' => 'super_admin',
            'permissions' => ['*'],
        ])->assertRedirect();

        $updatedLogs = AuditLog::where('action', 'sales_agent.updated')->get();
        $this->assertCount(1, $updatedLogs);
        $updated = $updatedLogs->first();
        $this->assertSame($admin->id, $updated->actor_admin_id);
        $this->assertSame('SalesAgent', $updated->target_type);
        $this->assertSame($agent->id, $updated->target_id);
        $this->assertSame('Ali Agent', $updated->before['name']);
        $this->assertSame('03011112222', $updated->before['phone']);
        $this->assertSame('12.50', $updated->before['commission_rate']);
        $this->assertSame('sales_agent', $updated->before['role']);
        $this->assertSame('sales_agent', $updated->after['role']);
        $this->assertSame('Ali Updated', $updated->after['name']);
        $this->assertSame('03033334444', $updated->after['phone']);
        $this->assertSame('15.00', $updated->after['commission_rate']);
        $this->assertTrue($updated->after['is_active']);
        $this->assertTrue($updated->after['account_active']);
        $this->assertSame(['user_id' => $user->id, 'credentials_changed' => true], $updated->metadata);

        $updatedRaw = $this->rawAuditJson($updated);
        $this->assertStringNotContainsString('NewSecretPass!456', $updatedRaw);
        $this->assertStringNotContainsString('SecretAgentPass!123', $updatedRaw);
        $this->assertStringNotContainsString((string) $user->fresh()->password, $updatedRaw);
        $this->assertStringNotContainsString('"password"', $updatedRaw);

        $session->put(route('admin.sales.agents.update', $agent), [
            'name' => 'Ali Updated Again',
            'email' => 'ali.agent@example.com',
            'commission_rate' => 16,
            'is_active' => '1',
        ])->assertRedirect();

        $secondUpdate = AuditLog::where('action', 'sales_agent.updated')->latest('id')->firstOrFail();
        $this->assertSame(['user_id' => $user->id, 'credentials_changed' => false], $secondUpdate->metadata);
        $this->assertSame('Ali Updated Again', $secondUpdate->after['name']);
        $this->assertSame('16.00', $secondUpdate->after['commission_rate']);
    }

    public function test_agent_activation_toggle_records_before_and_after_states(): void
    {
        $admin = $this->makeSuperAdmin();
        $session = $this->adminSession($admin);
        $agent = $this->makeAgent('toggle.agent@example.com', 10, true);

        $session->post(route('admin.sales.agents.toggle', $agent))->assertRedirect();

        $deactivatedLogs = AuditLog::where('action', 'sales_agent.deactivated')->get();
        $this->assertCount(1, $deactivatedLogs);
        $deactivated = $deactivatedLogs->first();
        $this->assertSame($admin->id, $deactivated->actor_admin_id);
        $this->assertSame('SalesAgent', $deactivated->target_type);
        $this->assertSame($agent->id, $deactivated->target_id);
        $this->assertTrue($deactivated->before['is_active']);
        $this->assertTrue($deactivated->before['account_active']);
        $this->assertFalse($deactivated->after['is_active']);
        $this->assertFalse($deactivated->after['account_active']);
        $this->assertSame(['user_id' => $agent->user_id], $deactivated->metadata);
        $this->assertFalse((bool) $agent->fresh()->is_active);
        $this->assertFalse((bool) $agent->user->fresh()->is_active);

        $session->post(route('admin.sales.agents.toggle', $agent))->assertRedirect();

        $activatedLogs = AuditLog::where('action', 'sales_agent.activated')->get();
        $this->assertCount(1, $activatedLogs);
        $activated = $activatedLogs->first();
        $this->assertSame($admin->id, $activated->actor_admin_id);
        $this->assertSame('SalesAgent', $activated->target_type);
        $this->assertSame($agent->id, $activated->target_id);
        $this->assertFalse($activated->before['is_active']);
        $this->assertFalse($activated->before['account_active']);
        $this->assertTrue($activated->after['is_active']);
        $this->assertTrue($activated->after['account_active']);
        $this->assertSame(['user_id' => $agent->user_id], $activated->metadata);
        $this->assertTrue((bool) $agent->fresh()->is_active);
        $this->assertTrue((bool) $agent->user->fresh()->is_active);

        $this->assertSame(2, AuditLog::whereIn('action', ['sales_agent.activated', 'sales_agent.deactivated'])->count());
    }

    public function test_coupon_creation_and_update_audit_events_capture_actor_target_and_redacted_snapshots(): void
    {
        $admin = $this->makeSuperAdmin([
            'name' => 'Coupon Auditor',
            'email' => 'coupon.auditor@example.com',
        ]);
        $agent = $this->makeAgent('coupon.agent@example.com');
        $session = $this->adminSession($admin)
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.41'])
            ->withHeaders(['User-Agent' => 'CouponAuditBrowser/1.0']);

        $session->post(route('admin.sales.coupons.store'), [
            'sales_agent_id' => $agent->id,
            'code' => '  audit25 ',
            'discount_type' => 'percentage',
            'value' => 25,
            'min_order_amount' => 5000,
            'max_discount_amount' => 1000,
            'starts_at' => '2026-12-01 09:30:00',
            'expires_at' => '2027-01-31 18:45:00',
            'usage_limit' => 50,
            'per_student_limit' => 2,
            'is_active' => '1',
        ])->assertRedirect();

        $coupon = Coupon::where('code', 'AUDIT25')->firstOrFail();
        $createdLogs = AuditLog::where('action', 'coupon.created')->get();
        $this->assertCount(1, $createdLogs);
        $created = $createdLogs->first();
        $this->assertSame($admin->id, $created->actor_admin_id);
        $this->assertSame('Coupon Auditor', $created->actor_name);
        $this->assertSame('Coupon', $created->target_type);
        $this->assertSame($coupon->id, $created->target_id);
        $this->assertSame('203.0.113.41', $created->ip_address);
        $this->assertSame('CouponAuditBrowser/1.0', $created->user_agent);
        $this->assertNotNull($created->created_at);
        $this->assertNull($created->before);
        $this->assertSame([
            'sales_agent_id' => $agent->id,
            'code' => '[REDACTED]',
            'discount_type' => 'percentage',
            'value' => '25.00',
            'min_order_amount' => '5000.00',
            'max_discount_amount' => '1000.00',
            'starts_at' => '2026-12-01 09:30:00',
            'expires_at' => '2027-01-31 18:45:00',
            'usage_limit' => 50,
            'per_student_limit' => 2,
            'is_active' => true,
            'created_by' => $admin->id,
        ], $created->after);
        $this->assertSame(['sales_agent_id' => $agent->id], $created->metadata);
        $this->assertStringNotContainsString('AUDIT25', $this->rawAuditJson($created));

        $session->put(route('admin.sales.coupons.update', $coupon), [
            'sales_agent_id' => $agent->id,
            'code' => ' secret30 ',
            'discount_type' => 'fixed',
            'value' => 300,
            'usage_limit' => 25,
            'per_student_limit' => 1,
            'is_active' => '0',
        ])->assertRedirect();

        $coupon->refresh();
        $this->assertSame('SECRET30', $coupon->code);
        $updatedLogs = AuditLog::where('action', 'coupon.updated')->get();
        $this->assertCount(1, $updatedLogs);
        $updated = $updatedLogs->first();
        $this->assertSame($admin->id, $updated->actor_admin_id);
        $this->assertSame('Coupon', $updated->target_type);
        $this->assertSame($coupon->id, $updated->target_id);
        $this->assertSame('[REDACTED]', $updated->before['code']);
        $this->assertSame('percentage', $updated->before['discount_type']);
        $this->assertSame('25.00', $updated->before['value']);
        $this->assertSame('5000.00', $updated->before['min_order_amount']);
        $this->assertSame('1000.00', $updated->before['max_discount_amount']);
        $this->assertTrue($updated->before['is_active']);
        $this->assertSame('[REDACTED]', $updated->after['code']);
        $this->assertSame('fixed', $updated->after['discount_type']);
        $this->assertSame('300.00', $updated->after['value']);
        $this->assertNull($updated->after['min_order_amount']);
        $this->assertNull($updated->after['max_discount_amount']);
        $this->assertNull($updated->after['starts_at']);
        $this->assertNull($updated->after['expires_at']);
        $this->assertSame(25, $updated->after['usage_limit']);
        $this->assertSame(1, $updated->after['per_student_limit']);
        $this->assertFalse($updated->after['is_active']);
        $this->assertSame([
            'sales_agent_id' => $agent->id,
            'code_changed' => true,
        ], $updated->metadata);

        $updatedRaw = $this->rawAuditJson($updated);
        $this->assertStringNotContainsString('AUDIT25', $updatedRaw);
        $this->assertStringNotContainsString('SECRET30', $updatedRaw);

        $session->put(route('admin.sales.coupons.update', $coupon), [
            'sales_agent_id' => $agent->id,
            'code' => 'secret30',
            'discount_type' => 'fixed',
            'value' => 350,
            'usage_limit' => 25,
            'per_student_limit' => 1,
            'is_active' => '0',
        ])->assertRedirect();

        $secondUpdate = AuditLog::where('action', 'coupon.updated')->latest('id')->firstOrFail();
        $this->assertSame([
            'sales_agent_id' => $agent->id,
            'code_changed' => false,
        ], $secondUpdate->metadata);
        $this->assertSame('350.00', $secondUpdate->after['value']);
        $this->assertSame('[REDACTED]', $secondUpdate->after['code']);
        $this->assertStringNotContainsString('SECRET30', $this->rawAuditJson($secondUpdate));
    }

    public function test_coupon_activation_toggle_records_before_and_after_states(): void
    {
        $admin = $this->makeSuperAdmin();
        $session = $this->adminSession($admin);
        $agent = $this->makeAgent('coupon.toggle@example.com');
        $coupon = $this->makeCoupon($agent, ['code' => 'TOGGLE50', 'is_active' => true]);

        $session->post(route('admin.sales.coupons.toggle', $coupon))->assertRedirect();

        $deactivatedLogs = AuditLog::where('action', 'coupon.deactivated')->get();
        $this->assertCount(1, $deactivatedLogs);
        $deactivated = $deactivatedLogs->first();
        $this->assertSame($admin->id, $deactivated->actor_admin_id);
        $this->assertSame('Coupon', $deactivated->target_type);
        $this->assertSame($coupon->id, $deactivated->target_id);
        $this->assertTrue($deactivated->before['is_active']);
        $this->assertFalse($deactivated->after['is_active']);
        $this->assertSame('[REDACTED]', $deactivated->before['code']);
        $this->assertSame('[REDACTED]', $deactivated->after['code']);
        $this->assertSame(['sales_agent_id' => $agent->id], $deactivated->metadata);
        $this->assertStringNotContainsString('TOGGLE50', $this->rawAuditJson($deactivated));
        $this->assertFalse((bool) $coupon->fresh()->is_active);

        $session->post(route('admin.sales.coupons.toggle', $coupon))->assertRedirect();

        $activatedLogs = AuditLog::where('action', 'coupon.activated')->get();
        $this->assertCount(1, $activatedLogs);
        $activated = $activatedLogs->first();
        $this->assertSame($admin->id, $activated->actor_admin_id);
        $this->assertSame('Coupon', $activated->target_type);
        $this->assertSame($coupon->id, $activated->target_id);
        $this->assertFalse($activated->before['is_active']);
        $this->assertTrue($activated->after['is_active']);
        $this->assertSame(['sales_agent_id' => $agent->id], $activated->metadata);
        $this->assertStringNotContainsString('TOGGLE50', $this->rawAuditJson($activated));
        $this->assertTrue((bool) $coupon->fresh()->is_active);

        $this->assertSame(2, AuditLog::whereIn('action', ['coupon.activated', 'coupon.deactivated'])->count());
    }

    public function test_validation_failures_do_not_create_audit_events(): void
    {
        $admin = $this->makeSuperAdmin();
        $session = $this->adminSession($admin);
        $agent = $this->makeAgent('existing.agent@example.com');
        $coupon = $this->makeCoupon($agent, ['code' => 'EXISTING20']);
        $otherCoupon = $this->makeCoupon($agent, ['code' => 'OTHER20']);
        $couponCount = Coupon::count();
        $userCount = User::count();

        $session->post(route('admin.sales.agents.store'), [
            'name' => 'Duplicate Agent',
            'email' => 'existing.agent@example.com',
            'password' => 'agentPass123',
            'commission_rate' => 10,
        ])->assertSessionHasErrors('email');

        $session->post(route('admin.sales.agents.store'), [
            'name' => 'Bad Rate Agent',
            'email' => 'bad.rate@example.com',
            'password' => 'agentPass123',
            'commission_rate' => 101,
        ])->assertSessionHasErrors('commission_rate');

        $session->put(route('admin.sales.agents.update', $agent), [
            'name' => 'Bad Update',
            'email' => 'existing.agent@example.com',
            'commission_rate' => 101,
            'is_active' => '1',
        ])->assertSessionHasErrors('commission_rate');

        $session->put(route('admin.sales.agents.update', $agent), [
            'name' => 'Short Password',
            'email' => 'existing.agent@example.com',
            'password' => 'short',
            'commission_rate' => 10,
            'is_active' => '1',
        ])->assertSessionHasErrors('password');

        $session->post(route('admin.sales.coupons.store'), [
            'sales_agent_id' => $agent->id,
            'code' => 'BADDATE',
            'discount_type' => 'fixed',
            'value' => 100,
            'starts_at' => '2026-12-25 10:00:00',
            'expires_at' => '2026-12-24 10:00:00',
            'per_student_limit' => 1,
        ])->assertSessionHasErrors('expires_at');

        $session->post(route('admin.sales.coupons.store'), [
            'sales_agent_id' => $agent->id,
            'code' => 'TOOHIGH',
            'discount_type' => 'percentage',
            'value' => 101,
            'per_student_limit' => 1,
        ])->assertSessionHasErrors('value');

        $session->put(route('admin.sales.coupons.update', $coupon), [
            'sales_agent_id' => $agent->id,
            'code' => 'VALIDCODE',
            'discount_type' => 'percentage',
            'value' => 101,
            'per_student_limit' => 1,
        ])->assertSessionHasErrors('value');

        $session->put(route('admin.sales.coupons.update', $coupon), [
            'sales_agent_id' => $agent->id,
            'code' => 'VALIDCODE',
            'discount_type' => 'fixed',
            'value' => 100,
            'starts_at' => '2026-12-25 10:00:00',
            'expires_at' => '2026-12-24 10:00:00',
            'per_student_limit' => 1,
        ])->assertSessionHasErrors('expires_at');

        $session->put(route('admin.sales.coupons.update', $coupon), [
            'sales_agent_id' => $agent->id,
            'code' => $otherCoupon->code,
            'discount_type' => 'fixed',
            'value' => 100,
            'per_student_limit' => 1,
        ])->assertSessionHasErrors('code');

        $this->assertSame(0, AuditLog::count());
        $this->assertSame($couponCount, Coupon::count());
        $this->assertSame($userCount, User::count());
        $this->assertSame('EXISTING20', $coupon->fresh()->code);
        $this->assertSame('20.00', $coupon->fresh()->value);
        $this->assertSame('10.00', $agent->fresh()->commission_rate);
        $this->assertDatabaseMissing('users', ['email' => 'bad.rate@example.com']);
    }

    public function test_unauthorized_users_cannot_mutate_or_generate_audit_events(): void
    {
        $agent = $this->makeAgent('protected.agent@example.com');
        $coupon = $this->makeCoupon($agent, ['code' => 'PROTECTED20']);

        $this->makeCustomRole('sales_agents_viewer', ['sales_agents.view']);
        $salesViewer = $this->makeStaff('sales_agents_viewer');
        $this->makeCustomRole('coupons_viewer', ['coupons.view']);
        $couponViewer = $this->makeStaff('coupons_viewer');
        $userCount = User::count();
        $agentCount = SalesAgent::count();
        $couponCount = Coupon::count();

        $salesSession = $this->adminSession($salesViewer);

        $salesSession->post(route('admin.sales.agents.store'), [
            'name' => 'Blocked Agent',
            'email' => 'blocked.agent@example.com',
            'password' => 'agentPass123',
            'commission_rate' => 10,
        ])->assertRedirect(route('admin.dashboard'));

        $salesSession->put(route('admin.sales.agents.update', $agent), [
            'name' => 'Tampered Agent',
            'email' => $agent->user->email,
            'commission_rate' => 99,
            'is_active' => '1',
        ])->assertRedirect(route('admin.dashboard'));

        $salesSession->post(route('admin.sales.agents.toggle', $agent))
            ->assertRedirect(route('admin.dashboard'));

        $couponSession = $this->adminSession($couponViewer);

        $couponSession->post(route('admin.sales.coupons.store'), [
            'sales_agent_id' => $agent->id,
            'code' => 'BLOCKED20',
            'discount_type' => 'fixed',
            'value' => 100,
            'per_student_limit' => 1,
        ])->assertRedirect(route('admin.dashboard'));

        $couponSession->put(route('admin.sales.coupons.update', $coupon), [
            'sales_agent_id' => $agent->id,
            'code' => 'TAMPERED20',
            'discount_type' => 'fixed',
            'value' => 500,
            'per_student_limit' => 1,
            'is_active' => '1',
        ])->assertRedirect(route('admin.dashboard'));

        $couponSession->post(route('admin.sales.coupons.toggle', $coupon))
            ->assertRedirect(route('admin.dashboard'));

        $this->assertSame($userCount, User::count());
        $this->assertSame($agentCount, SalesAgent::count());
        $this->assertSame($couponCount, Coupon::count());
        $this->assertSame('Agent protected.agent@example.com', $agent->user->fresh()->name);
        $this->assertSame('10.00', $agent->fresh()->commission_rate);
        $this->assertTrue((bool) $agent->fresh()->is_active);
        $this->assertSame('PROTECTED20', $coupon->fresh()->code);
        $this->assertSame('20.00', $coupon->fresh()->value);
        $this->assertTrue((bool) $coupon->fresh()->is_active);
        $this->assertDatabaseMissing('users', ['email' => 'blocked.agent@example.com']);
        $this->assertDatabaseMissing('coupons', ['code' => 'BLOCKED20']);
        $this->assertSame(0, AuditLog::count());
    }

    public function test_sensitive_data_is_never_written_to_audit_logs(): void
    {
        $admin = $this->makeSuperAdmin();
        $agent = $this->makeAgent('sensitive.agent@example.com');
        $user = $agent->user;
        $coupon = $this->makeCoupon($agent, ['code' => 'TOPSECRET50']);
        $oldHash = $user->password;
        $session = $this->adminSession($admin);

        $session->put(route('admin.sales.agents.update', $agent), [
            'name' => 'Sensitive Updated',
            'email' => $user->email,
            'password' => 'ReplacedAgentSecret!654',
            'commission_rate' => 11,
            'is_active' => '1',
            'permissions' => ['*'],
        ])->assertRedirect();

        $newHash = $user->fresh()->password;
        $this->assertNotSame($oldHash, $newHash);

        $session->put(route('admin.sales.coupons.update', $coupon), [
            'sales_agent_id' => $agent->id,
            'code' => 'NEWSECRET60',
            'discount_type' => 'fixed',
            'value' => 250,
            'per_student_limit' => 1,
            'is_active' => '1',
        ])->assertRedirect();

        $logs = AuditLog::whereIn('action', ['sales_agent.updated', 'coupon.updated'])->get();
        $this->assertCount(2, $logs);
        $agentLog = $logs->firstWhere('action', 'sales_agent.updated');
        $couponLog = $logs->firstWhere('action', 'coupon.updated');
        $this->assertNotNull($agentLog);
        $this->assertNotNull($couponLog);

        $this->assertArrayNotHasKey('password', $agentLog->before);
        $this->assertArrayNotHasKey('password', $agentLog->after);
        $this->assertArrayNotHasKey('password', $agentLog->metadata);
        $this->assertTrue($agentLog->metadata['credentials_changed']);
        $this->assertSame('[REDACTED]', $couponLog->before['code']);
        $this->assertSame('[REDACTED]', $couponLog->after['code']);
        $this->assertTrue($couponLog->metadata['code_changed']);

        foreach ($logs as $log) {
            $raw = $this->rawAuditJson($log);
            foreach ([
                'ReplacedAgentSecret!654',
                'initialAgentSecret123',
                $oldHash,
                $newHash,
                'TOPSECRET50',
                'NEWSECRET60',
                '"password"',
            ] as $secret) {
                $this->assertStringNotContainsString($secret, $raw);
            }
        }
    }

    public function test_existing_commission_and_payout_audit_events_are_unchanged_and_not_duplicated(): void
    {
        $admin = $this->makeSuperAdmin([
            'name' => 'Commission Auditor',
            'email' => 'commission.auditor@example.com',
        ]);
        $session = $this->adminSession($admin);
        $agent = $this->makeAgent('commission.audit@example.com');
        $coupon = $this->makeCoupon($agent, ['code' => 'COMMAUDIT20']);
        $course = $this->makeCourse('commission-audit-course', null, ['price' => 'Rs. 10,000']);
        $student = User::factory()->create(['role' => 'student']);

        $orderA = $this->makePaidOrder($student, $course, $agent, $coupon, 'ORD-AUDIT-A');
        $orderB = $this->makePaidOrder($student, $course, $agent, $coupon, 'ORD-AUDIT-B');
        $commissionA = $this->makeCommission($agent, $coupon, $orderA, $student, 80000);
        $commissionB = $this->makeCommission($agent, $coupon, $orderB, $student, 85000);

        $session->post(route('admin.sales.commissions.approve', $commissionA))->assertRedirect();
        $approved = AuditLog::where('action', 'commission.approved')->get();
        $this->assertCount(1, $approved);
        $approvedLog = $approved->first();
        $this->assertSame($admin->id, $approvedLog->actor_admin_id);
        $this->assertSame('Commission', $approvedLog->target_type);
        $this->assertSame($commissionA->id, $approvedLog->target_id);
        $this->assertSame(['status' => Commission::STATUS_PENDING], $approvedLog->before);
        $this->assertSame(['status' => Commission::STATUS_APPROVED], $approvedLog->after);
        $this->assertSame([
            'order_id' => $orderA->id,
            'sales_agent_id' => $agent->id,
        ], $approvedLog->metadata);

        $session->post(route('admin.sales.commissions.approve', $commissionA))
            ->assertSessionHasErrors('commission');
        $this->assertSame(1, AuditLog::where('action', 'commission.approved')->count());

        $session->post(route('admin.sales.commissions.reject', $commissionB), [])
            ->assertSessionHasErrors('reason');
        $this->assertSame(0, AuditLog::where('action', 'commission.rejected')->count());

        $session->post(route('admin.sales.commissions.reject', $commissionB), ['reason' => 'Not eligible'])
            ->assertRedirect();
        $rejected = AuditLog::where('action', 'commission.rejected')->get();
        $this->assertCount(1, $rejected);
        $rejectedLog = $rejected->first();
        $this->assertSame($admin->id, $rejectedLog->actor_admin_id);
        $this->assertSame('Commission', $rejectedLog->target_type);
        $this->assertSame($commissionB->id, $rejectedLog->target_id);
        $this->assertSame(['status' => Commission::STATUS_PENDING], $rejectedLog->before);
        $this->assertSame([
            'status' => Commission::STATUS_REJECTED,
            'rejection_reason' => 'Not eligible',
        ], $rejectedLog->after);
        $this->assertSame([
            'order_id' => $orderB->id,
            'sales_agent_id' => $agent->id,
        ], $rejectedLog->metadata);

        $payoutDate = now()->toDateString();
        $session->post(route('admin.sales.payouts.store'), [
            'sales_agent_id' => $agent->id,
            'commission_ids' => [$commissionA->id],
            'payout_date' => $payoutDate,
            'method' => 'bank_transfer',
            'transaction_reference' => 'AUDIT-TXN-1',
            'notes' => 'Audit payout',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $payout = SalesPayout::firstOrFail();
        $recorded = AuditLog::where('action', 'payout.recorded')->get();
        $this->assertCount(1, $recorded);
        $payoutLog = $recorded->first();
        $this->assertSame($admin->id, $payoutLog->actor_admin_id);
        $this->assertSame('SalesPayout', $payoutLog->target_type);
        $this->assertSame($payout->id, $payoutLog->target_id);
        $this->assertNull($payoutLog->before);
        $this->assertSame([
            'sales_agent_id' => $agent->id,
            'amount' => 80000,
            'method' => 'bank_transfer',
            'payout_date' => $payoutDate,
            'commission_ids' => [$commissionA->id],
        ], $payoutLog->after);
        $this->assertNull($payoutLog->metadata);

        $session->post(route('admin.sales.payouts.store'), [
            'sales_agent_id' => $agent->id,
            'commission_ids' => [$commissionA->id],
            'payout_date' => $payoutDate,
            'method' => 'cash',
        ])->assertSessionHasErrors('commission_ids');
        $this->assertSame(1, AuditLog::where('action', 'payout.recorded')->count());

        $this->assertSame(3, AuditLog::count());
        $this->assertSame(0, AuditLog::where('action', 'like', 'sales_agent.%')->count());
        $this->assertSame(0, AuditLog::where('action', 'like', 'coupon.%')->count());
    }

    public function test_audit_failure_rolls_back_agent_and_coupon_mutations_without_orphan_records(): void
    {
        $admin = $this->makeSuperAdmin();
        $agent = $this->makeAgent('rollback.agent@example.com', 10, true);
        $coupon = $this->makeCoupon($agent, [
            'code' => 'ROLLBACK20',
            'discount_type' => Coupon::TYPE_PERCENTAGE,
            'value' => 20,
            'per_student_limit' => 1,
            'is_active' => true,
        ]);

        $failingAudit = Mockery::mock(AuditLogger::class);
        $failingAudit->shouldReceive('record')->andThrow(new RuntimeException('Simulated audit failure'));
        $this->app->instance(AuditLogger::class, $failingAudit);
        $this->withoutExceptionHandling();

        $attempt = function (string $method, string $uri, array $payload = []) use ($admin) {
            try {
                $this->adminSession($admin)->{$method}($uri, $payload);
                $this->fail('Expected simulated audit failure for ' . $uri);
            } catch (RuntimeException $e) {
                $this->assertSame('Simulated audit failure', $e->getMessage());
            }
        };

        $userCount = User::count();
        $agentCount = SalesAgent::count();
        $attempt('post', route('admin.sales.agents.store'), [
            'name' => 'Rollback New Agent',
            'email' => 'rollback.new@example.com',
            'password' => 'agentPass123',
            'commission_rate' => 12,
            'is_active' => '1',
        ]);
        $this->assertSame($userCount, User::count());
        $this->assertSame($agentCount, SalesAgent::count());
        $this->assertDatabaseMissing('users', ['email' => 'rollback.new@example.com']);

        $attempt('put', route('admin.sales.agents.update', $agent), [
            'name' => 'Rollback Updated Agent',
            'email' => 'rollback.agent@example.com',
            'commission_rate' => 33,
            'is_active' => '1',
        ]);
        $this->assertSame('Agent rollback.agent@example.com', $agent->user->fresh()->name);
        $this->assertSame('10.00', $agent->fresh()->commission_rate);

        $attempt('post', route('admin.sales.agents.toggle', $agent));
        $this->assertTrue((bool) $agent->fresh()->is_active);
        $this->assertTrue((bool) $agent->user->fresh()->is_active);

        $couponCount = Coupon::count();
        $attempt('post', route('admin.sales.coupons.store'), [
            'sales_agent_id' => $agent->id,
            'code' => 'ROLLBACKNEW',
            'discount_type' => 'fixed',
            'value' => 100,
            'per_student_limit' => 1,
            'is_active' => '1',
        ]);
        $this->assertSame($couponCount, Coupon::count());
        $this->assertDatabaseMissing('coupons', ['code' => 'ROLLBACKNEW']);

        $attempt('put', route('admin.sales.coupons.update', $coupon), [
            'sales_agent_id' => $agent->id,
            'code' => 'ROLLBACKCHANGED',
            'discount_type' => 'fixed',
            'value' => 500,
            'per_student_limit' => 1,
            'is_active' => '0',
        ]);
        $coupon->refresh();
        $this->assertSame('ROLLBACK20', $coupon->code);
        $this->assertSame('percentage', $coupon->discount_type);
        $this->assertSame('20.00', $coupon->value);
        $this->assertTrue((bool) $coupon->is_active);

        $attempt('post', route('admin.sales.coupons.toggle', $coupon));
        $this->assertTrue((bool) $coupon->fresh()->is_active);
        $this->assertSame(0, AuditLog::count());
    }
}
