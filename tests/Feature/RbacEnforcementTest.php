<?php

namespace Tests\Feature;

use App\Models\Blog;
use App\Models\Course;
use App\Models\CourseReview;
use App\Models\ElibraryResource;
use App\Models\Enrollment;
use App\Models\MockTest;
use App\Models\MockTestQuestion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\RbacTestHelpers;
use Tests\TestCase;

class RbacEnforcementTest extends TestCase
{
    use RefreshDatabase;
    use RbacTestHelpers;

    public function test_unauthorized_staff_is_redirected_for_html_and_blocked_with_403_for_json(): void
    {
        $this->makeCustomRole('students_only', ['students.view']);
        $staff = $this->makeStaff('students_only');

        $this->adminSession($staff)->get(route('admin.courses'))
            ->assertRedirect(route('admin.dashboard'))
            ->assertSessionHas('error');

        $this->adminSession($staff)->getJson(route('admin.courses'))
            ->assertStatus(403);

        $this->adminSession($staff)->postJson(route('admin.courses'), [
            'title' => 'Injected Course',
            'category' => 'mdcat',
            'price' => 'Free',
            'duration' => '4 weeks',
        ])->assertStatus(403);

        $this->assertDatabaseCount('courses', 0);
    }

    public function test_course_create_requires_permission_and_sets_owner(): void
    {
        $this->makeCustomRole('course_viewer', ['courses.view']);
        $viewer = $this->makeStaff('course_viewer');

        $this->adminSession($viewer)->post(route('admin.courses.store'), [
            'title' => 'Blocked Course',
            'category' => 'mdcat',
            'price' => 'Free',
            'duration' => '4 weeks',
            'slug' => 'blocked-course',
        ])->assertRedirect(route('admin.dashboard'));

        $this->assertDatabaseMissing('courses', ['slug' => 'blocked-course']);

        $this->makeCustomRole('course_creator', ['courses.view', 'courses.create']);
        $creator = $this->makeStaff('course_creator');

        $this->adminSession($creator)->post(route('admin.courses.store'), [
            'title' => 'Created Course',
            'category' => 'mdcat',
            'price' => 'Free',
            'duration' => '4 weeks',
            'slug' => 'created-course',
        ])->assertRedirect(route('admin.courses'));

        $course = Course::where('slug', 'created-course')->first();
        $this->assertNotNull($course);
        $this->assertSame($creator->id, (int) $course->created_by);
    }

    public function test_own_scope_staff_only_sees_and_edits_own_courses(): void
    {
        $this->makeCustomRole('own_course_manager', [
            'courses.view', 'courses.create', 'courses.edit', 'courses.delete',
        ], ['data_scope' => 'own']);

        $owner = $this->makeStaff('own_course_manager');
        $other = $this->makeStaff('own_course_manager');

        $ownCourse = $this->makeCourse('own-course', $owner->id);
        $otherCourse = $this->makeCourse('other-course', $other->id);

        $this->adminSession($owner)->get(route('admin.courses'))
            ->assertOk()
            ->assertViewHas('courses', fn ($courses) => array_keys($courses) === ['own-course']);

        $this->adminSession($owner)->get(route('admin.courses.edit', 'other-course'))->assertStatus(403);
        $this->adminSession($owner)->get(route('admin.courses.edit', 'own-course'))->assertOk();

        $this->adminSession($owner)->deleteJson(route('admin.courses.delete', 'other-course'))->assertStatus(403);
        $this->assertNotNull($otherCourse->fresh());

        // Attempting to overwrite another owner's course through the store endpoint.
        $this->adminSession($owner)->post(route('admin.courses.store'), [
            'title' => 'Hijacked',
            'category' => 'mdcat',
            'price' => 'Free',
            'duration' => '4 weeks',
            'slug' => 'other-course',
        ])->assertStatus(403);
        $this->assertSame('Other course', $otherCourse->fresh()->title);

        $this->adminSession($owner)->post(route('admin.courses.store'), [
            'title' => 'Second Own Course',
            'category' => 'mdcat',
            'price' => 'Free',
            'duration' => '4 weeks',
            'slug' => 'second-own-course',
        ])->assertRedirect(route('admin.courses'));

        $second = Course::where('slug', 'second-own-course')->first();
        $this->assertSame($owner->id, (int) $second->created_by);

        $this->adminSession($owner)->delete(route('admin.courses.delete', 'own-course'))
            ->assertRedirect(route('admin.courses'));
        $this->assertNull($ownCourse->fresh());
    }

    public function test_own_scope_staff_cannot_manage_other_users_mock_tests_or_questions(): void
    {
        $this->makeCustomRole('own_test_manager', [
            'tests.view', 'tests.create', 'tests.edit', 'tests.delete',
        ], ['data_scope' => 'own']);

        $owner = $this->makeStaff('own_test_manager');
        $other = $this->makeStaff('own_test_manager');

        $ownTest = $this->makeMockTest('own-test', $owner->id);
        $otherTest = $this->makeMockTest('other-test', $other->id);

        $questionB = $otherTest->questionBank()->create([
            'subject' => 'Biology',
            'question' => 'Other question?',
            'options' => ['A' => 'a', 'B' => 'b', 'C' => 'c', 'D' => 'd'],
            'correct_option' => 'A',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        $questionA = $ownTest->questionBank()->create([
            'subject' => 'Biology',
            'question' => 'Own question?',
            'options' => ['A' => 'a', 'B' => 'b', 'C' => 'c', 'D' => 'd'],
            'correct_option' => 'A',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        $this->adminSession($owner)->get(route('admin.tests'))
            ->assertOk()
            ->assertViewHas('tests', fn ($tests) => array_keys($tests) === ['own-test']);

        $this->adminSession($owner)->get(route('admin.tests.questions', 'other-test'))->assertStatus(403);
        $this->adminSession($owner)->get(route('admin.tests.questions', 'own-test'))->assertOk();

        $payload = [
            'subject' => 'Chemistry',
            'question' => 'New question?',
            'options' => ['A' => 'a', 'B' => 'b', 'C' => 'c', 'D' => 'd'],
            'correct_option' => 'B',
        ];

        $this->adminSession($owner)->post(route('admin.tests.questions.store', 'other-test'), $payload)
            ->assertStatus(403);
        $this->adminSession($owner)->post(route('admin.tests.questions.store', 'own-test'), $payload)
            ->assertRedirect(route('admin.tests.questions', 'own-test'));
        $this->assertSame(2, $ownTest->questionBank()->count());

        $this->adminSession($owner)->delete(route('admin.tests.questions.destroy', ['slug' => 'other-test', 'question' => $questionB->id]))
            ->assertStatus(403);
        $this->assertNotNull($questionB->fresh());

        $this->adminSession($owner)->delete(route('admin.tests.questions.destroy', ['slug' => 'own-test', 'question' => $questionA->id]))
            ->assertRedirect(route('admin.tests.questions', 'own-test'));
        $this->assertNull($questionA->fresh());

        $this->adminSession($owner)->delete(route('admin.tests.delete', 'other-test'))->assertStatus(403);
        $this->assertNotNull($otherTest->fresh());
    }

    public function test_own_scope_staff_cannot_modify_other_users_blogs_or_library_resources(): void
    {
        $this->makeCustomRole('own_content_manager', [
            'blogs.view', 'blogs.create', 'blogs.edit', 'blogs.delete',
            'library.view', 'library.create', 'library.edit', 'library.delete',
        ], ['data_scope' => 'own']);

        $owner = $this->makeStaff('own_content_manager');
        $other = $this->makeStaff('own_content_manager');

        $ownBlog = $this->makeBlog('own-blog', $owner->id);
        $otherBlog = $this->makeBlog('other-blog', $other->id);
        $ownResource = $this->makeResource('own-resource', $owner->id);
        $otherResource = $this->makeResource('other-resource', $other->id);

        $this->adminSession($owner)->get(route('admin.blogs'))
            ->assertOk()
            ->assertViewHas('blogs', fn ($blogs) => array_keys($blogs) === ['own-blog']);

        $this->adminSession($owner)->get(route('admin.elibrary'))
            ->assertOk()
            ->assertViewHas('resources', function ($resources) {
                $slugs = array_column($resources, 'slug');
                return $slugs === ['own-resource'];
            });

        $this->adminSession($owner)->post(route('admin.blogs.store'), [
            'title' => 'Attempted Blog Hijack',
            'category' => 'MDCAT Preparation',
            'slug' => 'other-blog',
        ])->assertStatus(403);
        $this->assertSame('Other blog', $otherBlog->fresh()->title);

        $this->adminSession($owner)->delete(route('admin.blogs.delete', 'other-blog'))->assertStatus(403);
        $this->assertNotNull($otherBlog->fresh());

        $this->adminSession($owner)->delete(route('admin.blogs.delete', 'own-blog'))
            ->assertRedirect(route('admin.blogs'));
        $this->assertNull($ownBlog->fresh());

        $this->adminSession($owner)->delete(route('admin.elibrary.delete', 'other-resource'))->assertStatus(403);
        $this->assertNotNull($otherResource->fresh());

        $this->adminSession($owner)->delete(route('admin.elibrary.delete', 'own-resource'))
            ->assertRedirect(route('admin.elibrary'));
        $this->assertNull($ownResource->fresh());
    }

    public function test_own_scope_enrollment_and_review_actions_are_scoped_by_course_ownership(): void
    {
        $this->makeCustomRole('own_academic_manager', [
            'courses.view', 'courses.approve', 'courses.delete',
            'enrollments.view', 'enrollments.create', 'enrollments.revoke', 'enrollments.restore',
        ], ['data_scope' => 'own']);

        $owner = $this->makeStaff('own_academic_manager');
        $other = $this->makeStaff('own_academic_manager');
        $student = User::factory()->create(['role' => 'student', 'name' => 'Student One']);
        $studentTwo = User::factory()->create(['role' => 'student', 'name' => 'Student Two']);

        $ownCourse = $this->makeCourse('own-course', $owner->id);
        $otherCourse = $this->makeCourse('other-course', $other->id);

        $ownReview = CourseReview::create([
            'course_id' => $ownCourse->id,
            'name' => 'Reviewer A',
            'rating' => 5,
            'comment' => 'Great course',
            'status' => 'approved',
        ]);
        $otherReview = CourseReview::create([
            'course_id' => $otherCourse->id,
            'name' => 'Reviewer B',
            'rating' => 4,
            'comment' => 'Other course review',
            'status' => 'approved',
        ]);

        $ownEnrollment = Enrollment::create([
            'user_id' => $student->id,
            'course_id' => $ownCourse->id,
            'status' => 'active',
            'source' => 'manual',
            'enrolled_at' => now(),
        ]);
        $otherEnrollment = Enrollment::create([
            'user_id' => $student->id,
            'course_id' => $otherCourse->id,
            'status' => 'active',
            'source' => 'manual',
            'enrolled_at' => now(),
        ]);

        // Review approval/delete is restricted by course ownership.
        $this->adminSession($owner)->post(route('admin.reviews.toggle', $otherReview))->assertStatus(403);
        $this->adminSession($owner)->delete(route('admin.reviews.delete', $otherReview))->assertStatus(403);
        $this->assertSame('approved', $otherReview->fresh()->status);

        $this->adminSession($owner)->post(route('admin.reviews.toggle', $ownReview))->assertStatus(302);
        $this->assertSame('rejected', $ownReview->fresh()->status);

        $this->adminSession($owner)->delete(route('admin.reviews.delete', $ownReview))->assertStatus(302);
        $this->assertNull($ownReview->fresh());

        // Enrollment index is scoped.
        $this->adminSession($owner)->get(route('admin.enrollments'))
            ->assertOk()
            ->assertViewHas('enrollments', function ($enrollments) use ($ownCourse) {
                $rows = collect($enrollments->items());
                return $enrollments->total() === 1
                    && $rows->first()->course_id === $ownCourse->id;
            });

        // Revoke/restore record-level checks.
        $this->adminSession($owner)->post(route('admin.enrollments.revoke', $otherEnrollment))->assertStatus(403);
        $this->assertSame('active', $otherEnrollment->fresh()->status);

        $this->adminSession($owner)->post(route('admin.enrollments.revoke', $ownEnrollment))->assertStatus(302);
        $this->assertSame('revoked', $ownEnrollment->fresh()->status);

        $this->adminSession($owner)->post(route('admin.enrollments.restore', $otherEnrollment))->assertStatus(403);
        $this->adminSession($owner)->post(route('admin.enrollments.restore', $ownEnrollment))->assertStatus(302);
        $this->assertSame('active', $ownEnrollment->fresh()->status);

        // Manual enrollment cannot target a course outside own scope.
        $this->adminSession($owner)->post(route('admin.enrollments.store'), [
            'email' => $studentTwo->email,
            'course_id' => $otherCourse->id,
        ])->assertStatus(403);

        $this->adminSession($owner)->post(route('admin.enrollments.store'), [
            'email' => $studentTwo->email,
            'course_id' => $ownCourse->id,
        ])->assertStatus(302);

        $this->assertDatabaseHas('enrollments', [
            'user_id' => $studentTwo->id,
            'course_id' => $ownCourse->id,
            'status' => 'active',
        ]);
    }

    public function test_own_scope_lecture_endpoints_enforce_record_and_course_ownership(): void
    {
        $this->makeCustomRole('own_lecture_manager', [
            'courses.view', 'courses.edit', 'courses.delete',
        ], ['data_scope' => 'own']);

        $owner = $this->makeStaff('own_lecture_manager');
        $other = $this->makeStaff('own_lecture_manager');

        $ownCourse = $this->makeCourse('own-course', $owner->id);
        $otherCourse = $this->makeCourse('other-course', $other->id);

        $ownLecture = $this->makeLecture($ownCourse->id, $owner->id);
        $otherLecture = $this->makeLecture($otherCourse->id, $other->id);

        $this->adminSession($owner)->getJson(route('admin.lectures.status', $otherLecture))->assertStatus(403);
        $this->adminSession($owner)->deleteJson(route('admin.lectures.destroy', $otherLecture))->assertStatus(403);
        $this->adminSession($owner)->getJson(route('admin.lectures.preview', $otherLecture))->assertStatus(403);
        $this->assertNotNull($otherLecture->fresh());

        $this->adminSession($owner)->getJson(route('admin.lectures.status', $ownLecture))->assertOk();
        $this->adminSession($owner)->getJson(route('admin.lectures.preview', $ownLecture))->assertStatus(409);
        $this->adminSession($owner)->deleteJson(route('admin.lectures.destroy', $ownLecture))->assertOk();
        $this->assertNull($ownLecture->fresh());

        // Upload route rejects staff without courses.edit before touching storage.
        $this->makeCustomRole('lecture_viewer', ['courses.view']);
        $viewer = $this->makeStaff('lecture_viewer');
        $this->adminSession($viewer)->postJson(route('admin.lectures.store'), [
            'course_id' => $ownCourse->id,
        ])->assertStatus(403);
    }

    public function test_admin_library_download_requires_library_view_permission(): void
    {
        $this->makeCustomRole('no_library', ['students.view']);
        $blocked = $this->makeStaff('no_library');

        $this->adminSession($blocked)->get(route('e-library.download', 'any-book'))
            ->assertStatus(403);

        $this->makeCustomRole('library_viewer', ['library.view']);
        $allowed = $this->makeStaff('library_viewer');

        $response = $this->adminSession($allowed)->get(route('e-library.download', 'any-book'));
        $this->assertNotSame(403, $response->getStatusCode());
        $response->assertRedirect(route('e-library'));
    }

    public function test_approval_and_enrollment_permissions_are_enforced_separately(): void
    {
        $course = $this->makeCourse('review-course', null);
        $review = CourseReview::create([
            'course_id' => $course->id,
            'name' => 'Reviewer',
            'rating' => 5,
            'comment' => 'Nice',
            'status' => 'approved',
        ]);

        $this->makeCustomRole('viewer_only', ['courses.view', 'enrollments.view']);
        $viewer = $this->makeStaff('viewer_only');

        $this->adminSession($viewer)->post(route('admin.reviews.toggle', $review))
            ->assertRedirect(route('admin.dashboard'));
        $this->assertSame('approved', $review->fresh()->status);

        $student = User::factory()->create(['role' => 'student']);
        $enrollment = Enrollment::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'status' => 'active',
            'source' => 'manual',
            'enrolled_at' => now(),
        ]);

        $this->adminSession($viewer)->post(route('admin.enrollments.revoke', $enrollment))
            ->assertRedirect(route('admin.dashboard'));
        $this->assertSame('active', $enrollment->fresh()->status);

        $this->adminSession($viewer)->postJson(route('admin.reviews.toggle', $review))
            ->assertStatus(403);
    }
}
