<?php

namespace Tests\Feature;

use App\Mail\PaymentConfirmationMail;
use App\Models\AuditLog;
use App\Models\Enrollment;
use App\Models\Order;
use App\Models\User;
use App\Services\PaymentConfirmationMailer;
use App\Services\PermissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\Concerns\RbacTestHelpers;
use Tests\TestCase;

class PaymentConfirmationRecoveryTest extends TestCase
{
    use RefreshDatabase;
    use RbacTestHelpers;

    private function actorSession(User $actor, array $permissions = []): self
    {
        app(PermissionService::class)->flushCache();

        return $this->withSession([
            'admin_user' => [
                'email' => $actor->email,
                'role_key' => $actor->role,
                'permissions' => $permissions,
                'is_super_admin' => $actor->role === 'super_admin',
            ],
        ]);
    }

    private function makeStudent(string $email = 'recovery-student@example.com'): User
    {
        return User::factory()->create([
            'name' => 'Recovery Student',
            'email' => $email,
            'role' => 'student',
            'is_active' => true,
        ]);
    }

    private function makeOrder(User $student, int $courseId, array $overrides = []): Order
    {
        return Order::create(array_merge([
            'user_id' => $student->id,
            'course_id' => $courseId,
            'reference' => 'ORD-RECOVERY-' . strtoupper(uniqid()),
            'amount' => 400000,
            'original_amount' => 400000,
            'discount_amount' => 0,
            'currency' => 'PKR',
            'status' => Order::STATUS_PAID,
            'gateway' => 'manual',
            'gateway_tracker' => 'trk_' . strtolower(uniqid()),
            'payer_name' => $student->name,
            'payer_email' => $student->email,
            'paid_at' => now()->subHour(),
        ], $overrides));
    }

    private function failedMeta(): array
    {
        return [
            PaymentConfirmationMailer::META_KEY => [
                'status' => 'failed',
                'failed_at' => now()->subMinutes(30)->toIso8601String(),
                'error_class' => RuntimeException::class,
            ],
        ];
    }

    public function test_failed_confirmation_email_can_be_retried_once_with_audit_and_paid_order_unchanged(): void
    {
        Mail::fake();

        $admin = $this->makeSuperAdmin(['email' => 'recovery-admin@example.com']);
        $student = $this->makeStudent();
        $course = $this->makeCourse('recovery-course', $admin->id, ['title' => 'Recovery Course']);
        $order = $this->makeOrder($student, $course->id, [
            'reference' => 'ORD-RETRY-OK',
            'meta' => $this->failedMeta(),
        ]);
        $paidAt = $order->paid_at->toDateTimeString();
        $enrollment = Enrollment::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'order_id' => $order->id,
            'status' => Enrollment::STATUS_ACTIVE,
            'source' => 'payment',
            'enrolled_at' => now(),
        ]);

        $this->actorSession($admin, ['orders.view'])
            ->get(route('admin.orders.show', $order->reference))
            ->assertOk()
            ->assertSee('Retry Confirmation Email');

        $this->actorSession($admin, ['orders.view'])
            ->post(route('admin.orders.retry-confirmation-email', $order->reference))
            ->assertSessionHas('success');

        Mail::assertSent(PaymentConfirmationMail::class, function (PaymentConfirmationMail $mail) use ($student, $order) {
            return $mail->hasTo($student->email) && $mail->order->is($order);
        });
        Mail::assertSentCount(1);

        $order->refresh();
        $this->assertSame(Order::STATUS_PAID, $order->status);
        $this->assertSame($paidAt, $order->paid_at->toDateTimeString());
        $state = $order->meta[PaymentConfirmationMailer::META_KEY] ?? [];
        $this->assertSame('sent', $state['status'] ?? null);
        $this->assertSame(1, $state['retry_count'] ?? null);
        $this->assertNotEmpty($state['sent_at'] ?? null);
        $this->assertSame(1, Enrollment::count());
        $this->assertSame(Enrollment::STATUS_ACTIVE, $enrollment->fresh()->status);
        $this->assertTrue($student->fresh()->hasAccessToCourse($course->id));

        $audit = AuditLog::where('action', 'order.confirmation_email_retried')->firstOrFail();
        $this->assertSame($admin->id, (int) $audit->actor_admin_id);
        $this->assertSame($order->id, (int) $audit->target_id);
        $this->assertSame('failed', $audit->before['email_status']);
        $this->assertSame('sent', $audit->after['email_status']);
        $this->assertSame(1, $audit->after['retry_count']);
        $this->assertSame('sent', $audit->after['outcome']);
        $this->assertSame($order->reference, $audit->metadata['reference']);

        // A second retry must not duplicate the message or increment the counter.
        $this->actorSession($admin, ['orders.view'])
            ->post(route('admin.orders.retry-confirmation-email', $order->reference))
            ->assertSessionHas('error');
        Mail::assertSentCount(1);
        $this->assertSame(1, ($order->fresh()->meta[PaymentConfirmationMailer::META_KEY]['retry_count'] ?? null));
        $this->assertSame(2, AuditLog::where('action', 'order.confirmation_email_retried')->count());

        $this->actorSession($admin, ['orders.view'])
            ->get(route('admin.orders.show', $order->reference))
            ->assertOk()
            ->assertDontSee('Retry Confirmation Email');
    }

    public function test_retry_mail_failure_keeps_order_paid_enrollment_active_and_audits_failure(): void
    {
        Mail::shouldReceive('to')
            ->once()
            ->andThrow(new RuntimeException('SMTP unavailable during retry'));

        $admin = $this->makeSuperAdmin(['email' => 'recovery-fail-admin@example.com']);
        $student = $this->makeStudent('recovery-fail-student@example.com');
        $course = $this->makeCourse('recovery-fail-course', $admin->id, ['title' => 'Recovery Fail Course']);
        $order = $this->makeOrder($student, $course->id, [
            'reference' => 'ORD-RETRY-FAIL',
            'meta' => $this->failedMeta(),
        ]);
        $paidAt = $order->paid_at->toDateTimeString();
        $enrollment = Enrollment::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'order_id' => $order->id,
            'status' => Enrollment::STATUS_ACTIVE,
            'source' => 'payment',
            'enrolled_at' => now(),
        ]);

        $this->actorSession($admin, ['orders.view'])
            ->post(route('admin.orders.retry-confirmation-email', $order->reference))
            ->assertSessionHas('error');

        $order->refresh();
        $this->assertSame(Order::STATUS_PAID, $order->status);
        $this->assertSame($paidAt, $order->paid_at->toDateTimeString());
        $this->assertSame(1, Enrollment::count());
        $this->assertSame(Enrollment::STATUS_ACTIVE, $enrollment->fresh()->status);
        $this->assertTrue($student->fresh()->hasAccessToCourse($course->id));

        $state = $order->meta[PaymentConfirmationMailer::META_KEY] ?? [];
        $this->assertSame('failed', $state['status'] ?? null);
        $this->assertSame(1, $state['retry_count'] ?? null);
        $this->assertSame(RuntimeException::class, $state['error_class'] ?? null);

        $audit = AuditLog::where('action', 'order.confirmation_email_retried')->firstOrFail();
        $this->assertSame('failed', $audit->before['email_status']);
        $this->assertSame('failed', $audit->after['email_status']);
        $this->assertSame(1, $audit->after['retry_count']);
        $this->assertSame('failed', $audit->after['outcome']);
    }

    public function test_retry_rejects_unpaid_or_non_failed_orders_without_sending_mail(): void
    {
        Mail::fake();

        $admin = $this->makeSuperAdmin(['email' => 'recovery-ineligible-admin@example.com']);
        $student = $this->makeStudent('recovery-ineligible-student@example.com');
        $course = $this->makeCourse('recovery-ineligible-course', $admin->id);

        $pending = $this->makeOrder($student, $course->id, [
            'reference' => 'ORD-RETRY-PENDING',
            'status' => Order::STATUS_PENDING,
            'paid_at' => null,
            'meta' => $this->failedMeta(),
        ]);

        $this->actorSession($admin, ['orders.view'])
            ->post(route('admin.orders.retry-confirmation-email', $pending->reference))
            ->assertNotFound();
        $this->assertSame(Order::STATUS_PENDING, $pending->fresh()->status);
        $this->assertSame(0, AuditLog::where('action', 'order.confirmation_email_retried')->count());

        foreach (['pending', 'sent', 'sending'] as $status) {
            $order = $this->makeOrder($student, $course->id, [
                'reference' => 'ORD-RETRY-STATUS-' . strtoupper($status),
                'meta' => [
                    PaymentConfirmationMailer::META_KEY => ['status' => $status],
                ],
            ]);

            $this->actorSession($admin, ['orders.view'])
                ->post(route('admin.orders.retry-confirmation-email', $order->reference))
                ->assertSessionHas('error');

            $state = $order->fresh()->meta[PaymentConfirmationMailer::META_KEY] ?? [];
            $this->assertSame($status, $state['status'] ?? null);
            $this->assertArrayNotHasKey('retry_count', $state);
        }

        Mail::assertNothingSent();
        $audit = AuditLog::where('action', 'order.confirmation_email_retried')->orderBy('id')->get();
        $this->assertCount(3, $audit);
        $this->assertSame(['not_eligible', 'not_eligible', 'not_eligible'], $audit->pluck('after.outcome')->all());
    }

    public function test_retry_requires_order_permission_and_respects_data_scope(): void
    {
        Mail::fake();

        $owner = $this->makeSuperAdmin(['email' => 'recovery-scope-owner@example.com']);
        $student = $this->makeStudent('recovery-scope-student@example.com');
        $course = $this->makeCourse('recovery-scope-course', $owner->id);
        $order = $this->makeOrder($student, $course->id, [
            'reference' => 'ORD-RETRY-SCOPE',
            'meta' => $this->failedMeta(),
        ]);

        $this->makeCustomRole('no_orders', ['students.view']);
        $noAccess = $this->makeStaff('no_orders', ['email' => 'recovery-no-access@example.com']);
        $this->actorSession($noAccess, ['students.view'])
            ->post(route('admin.orders.retry-confirmation-email', $order->reference))
            ->assertRedirect(route('admin.dashboard'))
            ->assertSessionHas('error');

        $this->makeCustomRole('own_orders', ['orders.view'], ['data_scope' => 'own']);
        $scoped = $this->makeStaff('own_orders', ['email' => 'recovery-scoped@example.com']);
        $this->actorSession($scoped, ['orders.view'])
            ->post(route('admin.orders.retry-confirmation-email', $order->reference))
            ->assertNotFound();

        Mail::assertNothingSent();
        $state = $order->fresh()->meta[PaymentConfirmationMailer::META_KEY] ?? [];
        $this->assertSame('failed', $state['status'] ?? null);
        $this->assertArrayNotHasKey('retry_count', $state);
        $this->assertSame(0, AuditLog::where('action', 'order.confirmation_email_retried')->count());
    }
}
