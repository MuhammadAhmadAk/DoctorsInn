<?php

namespace Tests\Feature;

use App\Models\Enrollment;
use App\Models\LectureVideo;
use App\Models\User;
use App\Services\EnrollmentService;
use App\Services\LectureStreamService;
use App\Services\PermissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\RbacTestHelpers;
use Tests\TestCase;

class LearningAccessConsistencyTest extends TestCase
{
    use RefreshDatabase;
    use RbacTestHelpers;

    protected function makeStudent(string $email): User
    {
        return User::factory()->create([
            'name' => 'Learning Access Student',
            'email' => $email,
            'role' => 'student',
            'is_active' => true,
            'email_verified_at' => now(),
            'password' => 'StudentPass123!',
        ]);
    }

    protected function enroll(User $student, $course, array $overrides = []): Enrollment
    {
        $enrollment = Enrollment::create(array_merge([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'status' => Enrollment::STATUS_ACTIVE,
            'source' => 'manual',
            'enrolled_at' => now(),
        ], $overrides));

        Cache::forget('lecture-access:' . $student->id . ':' . $course->id);
        Cache::forget('lecture-access:' . $student->id . ':0');

        return $enrollment;
    }

    public function test_admin_role_helper_recognizes_only_administrative_roles(): void
    {
        $rbac = app(PermissionService::class);

        $this->assertTrue($rbac->isAdminRole('admin'));
        $this->assertTrue($rbac->isAdminRole('super_admin'));

        foreach (['staff', 'instructor', 'student', 'sales_agent', 'admin_assistant', '', null] as $role) {
            $this->assertFalse($rbac->isAdminRole($role), 'Role should not be administrative: ' . (string) $role);
        }
    }

    public function test_admin_and_super_admin_get_consistent_learning_access_without_granting_staff_or_students_unrestricted_access(): void
    {
        $super = $this->makeSuperAdmin(['email' => 'access-super@example.com']);
        $admin = $this->makeStaff('admin', ['email' => 'access-admin@example.com']);
        $staff = $this->makeStaff('staff', ['email' => 'access-staff@example.com']);
        $instructor = $this->makeStaff('instructor', ['email' => 'access-instructor@example.com']);
        $course = $this->makeCourse('learning-access-course', $super->id);
        $lecture = $this->makeLecture($course->id, $super->id, [
            'status' => 'ready',
            'progress' => 100,
            'original_path' => 'originals/access.mp4',
            'mime_type' => 'video/mp4',
            'processed_at' => now(),
        ]);

        $enrollmentService = app(EnrollmentService::class);
        $streamService = app(LectureStreamService::class);

        foreach ([$admin, $super] as $user) {
            $this->assertTrue($user->isAdminRole());
            $this->assertTrue($user->hasAccessToCourse($course->id));
            $this->assertTrue($user->hasLearningAccess());
            $this->assertTrue($enrollmentService->userCanAccess($user, $course->id));

            $access = $streamService->courseAccess($user->id, $course->id);
            $this->assertTrue($access['allowed']);
            $this->assertNull($access['expires_at']);
            $this->assertTrue($streamService->canView($lecture, false, true, $user->id));

            $this->actingAs($user)
                ->postJson(route('student.lectures.url', $lecture))
                ->assertOk()
                ->assertJsonPath('ready', true);
        }

        foreach ([$staff, $instructor] as $user) {
            $this->assertFalse($user->isAdminRole());
            $this->assertFalse($user->hasAccessToCourse($course->id));
            $this->assertFalse($enrollmentService->userCanAccess($user, $course->id));
            $this->assertFalse($streamService->courseAccess($user->id, $course->id)['allowed']);
            $this->assertFalse($streamService->canView($lecture, false, true, $user->id));

            $this->actingAs($user)
                ->postJson(route('student.lectures.url', $lecture))
                ->assertForbidden();
        }
    }

    public function test_inactive_admin_roles_do_not_bypass_account_active_check(): void
    {
        $course = $this->makeCourse('inactive-admin-access-course');
        $lecture = $this->makeLecture($course->id, $this->makeSuperAdmin()->id, [
            'status' => 'ready',
            'progress' => 100,
            'original_path' => 'originals/inactive-access.mp4',
            'processed_at' => now(),
        ]);

        $inactiveAdmin = $this->makeStaff('admin', [
            'email' => 'inactive-admin-access@example.com',
            'is_active' => false,
        ]);
        $inactiveSuper = $this->makeSuperAdmin([
            'email' => 'inactive-super-access@example.com',
            'is_active' => false,
        ]);

        $enrollmentService = app(EnrollmentService::class);
        $streamService = app(LectureStreamService::class);

        foreach ([$inactiveAdmin, $inactiveSuper] as $user) {
            $this->assertTrue($user->isAdminRole());
            $this->assertFalse($user->hasAccessToCourse($course->id));
            $this->assertFalse($user->hasLearningAccess());
            $this->assertFalse($enrollmentService->userCanAccess($user, $course->id));
            $this->assertFalse($streamService->courseAccess($user->id, $course->id)['allowed']);
            $this->assertFalse($streamService->canView($lecture, false, true, $user->id));

            $this->actingAs($user)
                ->postJson(route('student.lectures.url', $lecture))
                ->assertForbidden();
        }
    }

    public function test_student_enrollment_allows_access_while_expired_and_revoked_enrollments_deny_it(): void
    {
        $super = $this->makeSuperAdmin(['email' => 'enrollment-super@example.com']);
        $course = $this->makeCourse('student-enrollment-access-course', $super->id);
        $lecture = $this->makeLecture($course->id, $super->id, [
            'status' => 'ready',
            'progress' => 100,
            'original_path' => 'originals/student-access.mp4',
            'processed_at' => now(),
        ]);

        $enrollmentService = app(EnrollmentService::class);
        $streamService = app(LectureStreamService::class);

        $activeStudent = $this->makeStudent('active-access-student@example.com');
        $this->enroll($activeStudent, $course);

        $expiredStudent = $this->makeStudent('expired-access-student@example.com');
        $this->enroll($expiredStudent, $course, [
            'status' => Enrollment::STATUS_EXPIRED,
            'expires_at' => now()->subDay(),
        ]);

        $revokedStudent = $this->makeStudent('revoked-access-student@example.com');
        $this->enroll($revokedStudent, $course, [
            'status' => Enrollment::STATUS_REVOKED,
            'expires_at' => now()->addDays(30),
        ]);

        $this->assertTrue($activeStudent->hasAccessToCourse($course->id));
        $this->assertTrue($activeStudent->hasLearningAccess());
        $this->assertTrue($enrollmentService->userCanAccess($activeStudent, $course->id));
        $this->assertTrue($streamService->courseAccess($activeStudent->id, $course->id)['allowed']);
        $this->assertTrue($streamService->canView($lecture, false, true, $activeStudent->id));
        $this->actingAs($activeStudent)
            ->postJson(route('student.lectures.url', $lecture))
            ->assertOk();

        foreach ([$expiredStudent, $revokedStudent] as $student) {
            $this->assertFalse($student->hasAccessToCourse($course->id));
            $this->assertFalse($student->hasLearningAccess());
            $this->assertFalse($enrollmentService->userCanAccess($student, $course->id));
            $this->assertFalse($streamService->courseAccess($student->id, $course->id)['allowed']);
            $this->assertFalse($streamService->canView($lecture, false, true, $student->id));
            $this->actingAs($student)
                ->postJson(route('student.lectures.url', $lecture))
                ->assertForbidden();
        }
    }
}
