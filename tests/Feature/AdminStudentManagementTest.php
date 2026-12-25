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
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\RbacTestHelpers;
use Tests\TestCase;

class AdminStudentManagementTest extends TestCase
{
    use RefreshDatabase;
    use RbacTestHelpers;

    protected function makeStudent(string $email = 'student@example.com', array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'name' => 'Test Student',
            'email' => $email,
            'role' => 'student',
            'is_active' => true,
            'password' => Hash::make('password'),
        ], $attributes));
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

    protected function makeEnrollment(User $student, Course $course, array $attributes = []): Enrollment
    {
        return Enrollment::create(array_merge([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'status' => Enrollment::STATUS_ACTIVE,
            'source' => 'manual',
            'enrolled_at' => now()->subDay(),
        ], $attributes));
    }

    protected function makeFinancialScenario(User $student, Course $course): array
    {
        $agentUser = User::factory()->create([
            'name' => 'Sales Agent',
            'email' => 'agent-' . uniqid() . '@example.com',
            'role' => 'sales_agent',
            'is_active' => true,
        ]);
        $agent = SalesAgent::create([
            'user_id' => $agentUser->id,
            'commission_rate' => 10,
            'is_active' => true,
        ]);
        $coupon = Coupon::create([
            'sales_agent_id' => $agent->id,
            'code' => 'SAVE' . strtoupper(substr(uniqid(), -5)),
            'discount_type' => Coupon::TYPE_PERCENTAGE,
            'value' => 20,
            'per_student_limit' => 1,
            'is_active' => true,
        ]);
        $order = $this->makeOrder($student, $course, [
            'coupon_id' => $coupon->id,
            'coupon_code' => $coupon->code,
            'sales_agent_id' => $agent->id,
        ]);
        $enrollment = $this->makeEnrollment($student, $course, ['order_id' => $order->id]);
        $couponUsage = CouponUsage::create([
            'coupon_id' => $coupon->id,
            'order_id' => $order->id,
            'user_id' => $student->id,
            'sales_agent_id' => $agent->id,
            'status' => CouponUsage::STATUS_REDEEMED,
            'original_amount' => 500000,
            'discount_amount' => 100000,
            'final_amount' => 400000,
            'redeemed_at' => now(),
        ]);
        $payout = SalesPayout::create([
            'sales_agent_id' => $agent->id,
            'amount' => 40000,
            'method' => 'cash',
            'payout_date' => now()->toDateString(),
        ]);
        $commission = Commission::create([
            'sales_agent_id' => $agent->id,
            'coupon_id' => $coupon->id,
            'order_id' => $order->id,
            'user_id' => $student->id,
            'commission_rate' => 10,
            'basis_amount' => 400000,
            'commission_amount' => 40000,
            'status' => Commission::STATUS_PAID,
            'payout_id' => $payout->id,
            'paid_at' => now(),
        ]);

        return compact('agent', 'coupon', 'order', 'enrollment', 'couponUsage', 'payout', 'commission');
    }

    public function test_authorized_admin_can_view_student_profile_history_and_totals(): void
    {
        $admin = $this->makeSuperAdmin();
        $student = $this->makeStudent('profile@example.com', ['name' => 'Profile Student']);
        $course = $this->makeCourse('profile-course', null, ['title' => 'Profile Course']);
        $paid = $this->makeOrder($student, $course, [
            'reference' => 'ORD-PROFILE-PAID',
            'amount' => 400000,
            'original_amount' => 500000,
            'discount_amount' => 100000,
        ]);
        $pending = $this->makeOrder($student, $course, [
            'reference' => 'ORD-PROFILE-PENDING',
            'amount' => 300000,
            'original_amount' => 300000,
            'discount_amount' => 0,
            'status' => Order::STATUS_PENDING,
            'paid_at' => null,
        ]);
        $this->makeEnrollment($student, $course, ['order_id' => $paid->id]);

        $response = $this->adminSession($admin)->get(route('admin.students.show', $student));
        $response->assertOk()
            ->assertSee('Profile Student')
            ->assertSee('profile@example.com')
            ->assertSee('Profile Course')
            ->assertSee('ORD-PROFILE-PAID')
            ->assertSee('ORD-PROFILE-PENDING')
            ->assertSee('Deactivate Account')
            ->assertSee('Force Logout All Sessions');

        $response->assertViewHas('totals', function ($totals) {
            return $totals['orders'] === 2
                && $totals['paid'] === 400000
                && $totals['active_enrollments'] === 1;
        });

        $this->adminSession($admin)
            ->get(route('admin.students.show', $admin))
            ->assertNotFound();

        $this->flushSession();
        $unauthenticated = $this->get(route('admin.students.show', $student));
        $unauthenticated->assertRedirect(route('admin.login'));
    }

    public function test_deactivation_invalidates_student_sessions_and_preserves_financial_records(): void
    {
        $admin = $this->makeSuperAdmin();
        $student = $this->makeStudent('deactivate@example.com', [
            'name' => 'Deactivate Student',
            'remember_token' => 'remember-me-token',
        ]);
        $course = $this->makeCourse('financial-course', null, ['title' => 'Financial Course']);
        $records = $this->makeFinancialScenario($student, $course);

        $this->adminSession($admin)
            ->post(route('admin.students.status', $student), ['action' => 'deactivate'])
            ->assertSessionHas('success');

        $student->refresh();
        $this->assertFalse((bool) $student->is_active);
        $this->assertSame(1, (int) $student->session_epoch);
        $this->assertNull($student->remember_token);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'student.deactivated',
            'actor_admin_id' => $admin->id,
            'target_type' => 'User',
            'target_id' => $student->id,
        ]);
        $log = AuditLog::where('action', 'student.deactivated')->where('target_id', $student->id)->firstOrFail();
        $this->assertTrue($log->before['is_active']);
        $this->assertFalse($log->after['is_active']);

        $this->assertDatabaseHas('orders', [
            'id' => $records['order']->id,
            'status' => Order::STATUS_PAID,
            'amount' => 400000,
            'discount_amount' => 100000,
        ]);
        $this->assertDatabaseHas('enrollments', [
            'id' => $records['enrollment']->id,
            'status' => Enrollment::STATUS_ACTIVE,
        ]);
        $this->assertDatabaseHas('coupon_usages', ['id' => $records['couponUsage']->id, 'status' => CouponUsage::STATUS_REDEEMED]);
        $this->assertDatabaseHas('commissions', [
            'id' => $records['commission']->id,
            'status' => Commission::STATUS_PAID,
            'commission_amount' => 40000,
        ]);
        $this->assertDatabaseHas('sales_payouts', ['id' => $records['payout']->id, 'amount' => 40000]);

        $this->adminSession($admin)
            ->get(route('admin.students.show', $student))
            ->assertOk()
            ->assertSee('student.deactivated')
            ->assertSee($admin->name);

        $this->actingAs($student)
            ->withSession(['student_session_epoch' => 0])
            ->get(route('student.announcements'))
            ->assertRedirect(route('login'))
            ->assertSessionHas('error');

        $this->adminSession($admin)
            ->post(route('admin.students.status', $student), ['action' => 'activate'])
            ->assertSessionHas('success');

        $student->refresh();
        $this->assertTrue((bool) $student->is_active);
        $this->assertSame(1, (int) $student->session_epoch);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'student.activated',
            'actor_admin_id' => $admin->id,
            'target_id' => $student->id,
        ]);

        $this->actingAs($student)
            ->withSession(['student_session_epoch' => 1])
            ->get(route('student.announcements'))
            ->assertOk();

        // Deactivating an already inactive student is a no-op and not audited as a new change.
        $this->adminSession($admin)
            ->post(route('admin.students.status', $student), ['action' => 'deactivate'])
            ->assertSessionHas('success');
        $deactivatedCount = AuditLog::where('action', 'student.deactivated')->count();
        $this->adminSession($admin)
            ->post(route('admin.students.status', $student), ['action' => 'deactivate'])
            ->assertSessionHas('warning');
        $this->assertSame($deactivatedCount, AuditLog::where('action', 'student.deactivated')->count());
    }

    public function test_force_logout_increments_epoch_and_requires_permission(): void
    {
        $this->makeCustomRole('session_manager', [
            'students.view',
            'student_management.manage_sessions',
        ], ['data_scope' => 'all']);
        $manager = $this->makeStaff('session_manager');
        $student = $this->makeStudent('sessions@example.com', ['remember_token' => 'remember-token']);

        $this->adminSession($manager)
            ->post(route('admin.students.logout-sessions', $student))
            ->assertSessionHas('success');

        $student->refresh();
        $this->assertTrue((bool) $student->is_active);
        $this->assertSame(1, (int) $student->session_epoch);
        $this->assertNull($student->remember_token);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'student.sessions_invalidated',
            'actor_admin_id' => $manager->id,
            'target_type' => 'User',
            'target_id' => $student->id,
        ]);

        $this->actingAs($student)
            ->withSession(['student_session_epoch' => 0])
            ->get(route('student.announcements'))
            ->assertRedirect(route('login'))
            ->assertSessionHas('error');

        $this->makeCustomRole('student_viewer_only', ['students.view'], ['data_scope' => 'all']);
        $viewer = $this->makeStaff('student_viewer_only');
        $beforeEpoch = (int) $student->fresh()->session_epoch;

        $this->adminSession($viewer)
            ->post(route('admin.students.logout-sessions', $student))
            ->assertRedirect(route('admin.dashboard'))
            ->assertSessionHas('error');

        $this->assertSame($beforeEpoch, (int) $student->fresh()->session_epoch);
    }

    public function test_enrollment_revoke_and_restore_are_audited_and_keep_orders_intact(): void
    {
        $admin = $this->makeSuperAdmin();
        $student = $this->makeStudent('revoke@example.com');
        $course = $this->makeCourse('revoke-course', null, ['title' => 'Revoke Course']);
        $order = $this->makeOrder($student, $course);
        $enrollment = $this->makeEnrollment($student, $course, ['order_id' => $order->id]);

        $this->adminSession($admin)
            ->get(route('admin.students.show', $student))
            ->assertOk()
            ->assertSee('Revoke');

        $this->adminSession($admin)
            ->post(route('admin.enrollments.revoke', $enrollment))
            ->assertSessionHas('success');

        $this->assertSame(Enrollment::STATUS_REVOKED, $enrollment->fresh()->status);
        $this->assertFalse($student->fresh()->hasAccessToCourse($course->id));
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'enrollment.revoked',
            'actor_admin_id' => $admin->id,
            'target_type' => 'Enrollment',
            'target_id' => $enrollment->id,
        ]);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => Order::STATUS_PAID, 'amount' => 400000]);

        $this->adminSession($admin)
            ->get(route('admin.students.show', $student))
            ->assertOk()
            ->assertSee('Restore');

        $this->adminSession($admin)
            ->post(route('admin.enrollments.restore', $enrollment))
            ->assertSessionHas('success');

        $enrollment->refresh();
        $this->assertSame(Enrollment::STATUS_ACTIVE, $enrollment->status);
        $this->assertTrue($student->fresh()->hasAccessToCourse($course->id));
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'enrollment.restored',
            'actor_admin_id' => $admin->id,
            'target_type' => 'Enrollment',
            'target_id' => $enrollment->id,
        ]);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => Order::STATUS_PAID, 'amount' => 400000]);
        $this->assertDatabaseHas('enrollments', ['id' => $enrollment->id, 'order_id' => $order->id]);
    }

    public function test_student_actions_enforce_permissions_own_scope_and_protect_privileged_accounts(): void
    {
        $admin = $this->makeSuperAdmin();

        $this->makeCustomRole('student_owner', [
            'students.view',
            'student_management.edit',
            'student_management.manage_sessions',
            'enrollments.revoke',
            'enrollments.restore',
        ], ['data_scope' => 'own']);
        $owner = $this->makeStaff('student_owner');

        $ownCourse = $this->makeCourse('owner-student-course', $owner->id);
        $otherCourse = $this->makeCourse('other-student-course', $admin->id);

        $ownStudent = $this->makeStudent('own-student@example.com', ['name' => 'Own Student']);
        $otherStudent = $this->makeStudent('other-student@example.com', ['name' => 'Other Student']);
        $noEnrollment = $this->makeStudent('no-enrollment@example.com', ['name' => 'No Enrollment']);

        $ownEnrollment = $this->makeEnrollment($ownStudent, $ownCourse);
        $otherEnrollment = $this->makeEnrollment($otherStudent, $otherCourse);

        $this->adminSession($owner)
            ->get(route('admin.students.show', $ownStudent))
            ->assertOk()
            ->assertSee('Own Student');

        $this->adminSession($owner)
            ->get(route('admin.students.show', $otherStudent))
            ->assertForbidden();

        $this->adminSession($owner)
            ->get(route('admin.students.show', $noEnrollment))
            ->assertForbidden();

        $this->adminSession($owner)
            ->post(route('admin.students.status', $otherStudent), ['action' => 'deactivate'])
            ->assertForbidden();

        $this->adminSession($owner)
            ->post(route('admin.students.logout-sessions', $otherStudent))
            ->assertForbidden();

        $this->adminSession($owner)
            ->post(route('admin.enrollments.revoke', $otherEnrollment))
            ->assertForbidden();

        $this->assertTrue((bool) $otherStudent->fresh()->is_active);
        $this->assertSame(Enrollment::STATUS_ACTIVE, $otherEnrollment->fresh()->status);

        $this->adminSession($owner)
            ->post(route('admin.students.status', $ownStudent), ['action' => 'deactivate'])
            ->assertSessionHas('success');
        $this->assertFalse((bool) $ownStudent->fresh()->is_active);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'student.deactivated',
            'actor_admin_id' => $owner->id,
            'target_id' => $ownStudent->id,
        ]);

        $this->adminSession($owner)
            ->post(route('admin.enrollments.revoke', $ownEnrollment))
            ->assertSessionHas('success');
        $this->assertSame(Enrollment::STATUS_REVOKED, $ownEnrollment->fresh()->status);

        $this->adminSession($owner)
            ->post(route('admin.enrollments.restore', $ownEnrollment))
            ->assertSessionHas('error');
        $this->assertSame(Enrollment::STATUS_REVOKED, $ownEnrollment->fresh()->status);

        $this->adminSession($owner)
            ->post(route('admin.students.status', $ownStudent), ['action' => 'activate'])
            ->assertSessionHas('success');

        $this->adminSession($owner)
            ->post(route('admin.enrollments.restore', $ownEnrollment))
            ->assertSessionHas('success');
        $this->assertSame(Enrollment::STATUS_ACTIVE, $ownEnrollment->fresh()->status);

        $this->adminSession($owner)
            ->get(route('admin.students.show', $admin))
            ->assertNotFound();

        $this->adminSession($owner)
            ->post(route('admin.students.status', $admin), ['action' => 'deactivate'])
            ->assertNotFound();

        $deleted = $this->makeStudent('closed@example.com', ['deleted_at' => now()]);
        $this->adminSession($admin)
            ->post(route('admin.students.status', $deleted), ['action' => 'activate'])
            ->assertSessionHas('error');
        $this->assertTrue((bool) $deleted->fresh()->is_active);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'student.activated',
            'target_id' => $deleted->id,
        ]);
    }
}
