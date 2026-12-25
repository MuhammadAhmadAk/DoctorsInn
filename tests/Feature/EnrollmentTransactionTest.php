<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Notification;
use App\Models\User;
use App\Services\EnrollmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RbacTestHelpers;
use Tests\TestCase;

class EnrollmentTransactionTest extends TestCase
{
    use RefreshDatabase;
    use RbacTestHelpers;

    private function makeStudent(string $email, array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'email' => $email,
            'role' => 'student',
            'is_active' => true,
        ], $attributes));
    }

    private function forceNotificationFailure(): void
    {
        DB::statement("CREATE TRIGGER notify_fail BEFORE INSERT ON notifications BEGIN SELECT RAISE(ABORT, 'forced notification failure'); END;");
    }

    private function dropForcedFailure(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS notify_fail');
    }

    public function test_enroll_rolls_back_new_enrollment_when_notification_write_fails(): void
    {
        $admin = $this->makeSuperAdmin(['email' => 'tx-enroll-admin@example.com']);
        $student = $this->makeStudent('tx-enroll-student@example.com');
        $course = $this->makeCourse('tx-enroll-course', $admin->id);

        $this->forceNotificationFailure();
        try {
            app(EnrollmentService::class)->enroll($student, $course);
            $this->fail('Expected notification insert failure to abort enrollment.');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('forced notification failure', $e->getMessage());
        } finally {
            $this->dropForcedFailure();
        }

        $this->assertSame(0, Enrollment::where('user_id', $student->id)->where('course_id', $course->id)->count());
        $this->assertSame(0, Notification::where('user_id', $student->id)->count());
    }

    public function test_revoke_rolls_back_status_and_notification_together(): void
    {
        $admin = $this->makeSuperAdmin(['email' => 'tx-revoke-admin@example.com']);
        $student = $this->makeStudent('tx-revoke-student@example.com');
        $course = $this->makeCourse('tx-revoke-course', $admin->id);
        $enrollment = Enrollment::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'status' => Enrollment::STATUS_ACTIVE,
            'source' => 'manual',
            'enrolled_at' => now(),
        ]);
        Cache::put('lecture-access:' . $student->id . ':' . $course->id, true, 60);

        $this->forceNotificationFailure();
        try {
            app(EnrollmentService::class)->revoke($enrollment);
            $this->fail('Expected notification insert failure to abort revoke.');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('forced notification failure', $e->getMessage());
        } finally {
            $this->dropForcedFailure();
        }

        $this->assertSame(Enrollment::STATUS_ACTIVE, $enrollment->fresh()->status);
        $this->assertSame(0, Notification::where('user_id', $student->id)->count());
        $this->assertTrue(Cache::has('lecture-access:' . $student->id . ':' . $course->id));
    }

    public function test_manual_enrollment_rejects_unknown_staff_inactive_and_deleted_targets(): void
    {
        $admin = $this->makeSuperAdmin(['email' => 'manual-admin@example.com']);
        $course = $this->makeCourse('manual-course', $admin->id);
        $inactive = $this->makeStudent('manual-inactive@example.com', ['is_active' => false]);
        $deleted = $this->makeStudent('manual-deleted@example.com', ['deleted_at' => now()]);

        $targets = [
            'missing@example.com',
            $admin->email,
            $inactive->email,
            $deleted->email,
        ];

        foreach ($targets as $email) {
            $this->adminSession($admin)
                ->post(route('admin.enrollments.store'), [
                    'email' => $email,
                    'course_id' => $course->id,
                ])
                ->assertSessionHas('error');
        }

        $this->assertSame(0, Enrollment::count());
        $this->assertSame(0, Notification::count());
        $this->assertSame(0, AuditLog::where('action', 'enrollment.created')->count());
    }

    public function test_manual_enrollment_creates_enrollment_notification_audit_and_clears_cache(): void
    {
        $admin = $this->makeSuperAdmin(['email' => 'manual-ok-admin@example.com']);
        $student = $this->makeStudent('manual-ok-student@example.com', ['name' => 'Manual Student']);
        $course = $this->makeCourse('manual-ok-course', $admin->id, ['title' => 'Manual Course']);
        Cache::put('lecture-access:' . $student->id . ':' . $course->id, true, 60);

        $this->adminSession($admin)
            ->post(route('admin.enrollments.store'), [
                'email' => 'MANUAL-OK-STUDENT@example.com',
                'course_id' => $course->id,
                'notes' => 'Manual grant',
            ])
            ->assertSessionHas('success');

        $enrollment = Enrollment::firstOrFail();
        $this->assertSame($student->id, $enrollment->user_id);
        $this->assertSame($course->id, $enrollment->course_id);
        $this->assertSame(Enrollment::STATUS_ACTIVE, $enrollment->status);
        $this->assertSame('manual', $enrollment->source);
        $this->assertSame('Manual grant', $enrollment->notes);
        $this->assertFalse(Cache::has('lecture-access:' . $student->id . ':' . $course->id));

        $notification = Notification::where('user_id', $student->id)->firstOrFail();
        $this->assertSame('course', $notification->type);
        $this->assertStringContainsString('Manual Course', $notification->message);

        $audit = AuditLog::where('action', 'enrollment.created')->firstOrFail();
        $this->assertSame($enrollment->id, (int) $audit->target_id);
        $this->assertSame(Enrollment::STATUS_ACTIVE, $audit->after['status']);
        $this->assertSame('manual', $audit->after['source']);
        $this->assertSame($student->email, $audit->metadata['student_email']);
    }

    public function test_revoke_and_restore_reject_invalid_targets_and_audit_valid_lifecycle(): void
    {
        $admin = $this->makeSuperAdmin(['email' => 'lifecycle-admin@example.com']);
        $student = $this->makeStudent('lifecycle-student@example.com', ['name' => 'Lifecycle Student']);
        $course = $this->makeCourse('lifecycle-course', $admin->id, ['title' => 'Lifecycle Course']);
        $enrollment = Enrollment::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'status' => Enrollment::STATUS_ACTIVE,
            'source' => 'manual',
            'enrolled_at' => now(),
        ]);
        Cache::put('lecture-access:' . $student->id . ':' . $course->id, true, 60);

        $this->adminSession($admin)
            ->post(route('admin.enrollments.revoke', $enrollment))
            ->assertSessionHas('success');
        $this->assertSame(Enrollment::STATUS_REVOKED, $enrollment->fresh()->status);
        $this->assertFalse(Cache::has('lecture-access:' . $student->id . ':' . $course->id));
        $this->assertSame(1, AuditLog::where('action', 'enrollment.revoked')->count());
        $this->assertSame(1, Notification::where('user_id', $student->id)->count());

        $student->update(['is_active' => false]);
        $this->adminSession($admin)
            ->post(route('admin.enrollments.restore', $enrollment))
            ->assertSessionHas('error');
        $this->assertSame(Enrollment::STATUS_REVOKED, $enrollment->fresh()->status);
        $this->assertSame(0, AuditLog::where('action', 'enrollment.restored')->count());
        $this->assertSame(1, Notification::where('user_id', $student->id)->count());

        $student->update(['is_active' => true]);
        Cache::put('lecture-access:' . $student->id . ':' . $course->id, true, 60);
        $this->adminSession($admin)
            ->post(route('admin.enrollments.restore', $enrollment))
            ->assertSessionHas('success');
        $this->assertSame(Enrollment::STATUS_ACTIVE, $enrollment->fresh()->status);
        $this->assertFalse(Cache::has('lecture-access:' . $student->id . ':' . $course->id));
        $this->assertSame(1, AuditLog::where('action', 'enrollment.restored')->count());
        $this->assertSame(2, Notification::where('user_id', $student->id)->count());
    }
}
