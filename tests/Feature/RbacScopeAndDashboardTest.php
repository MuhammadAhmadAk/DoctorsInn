<?php

namespace Tests\Feature;

use App\Models\Blog;
use App\Models\Course;
use App\Models\CourseReview;
use App\Models\ElibraryResource;
use App\Models\Enrollment;
use App\Models\MockTest;
use App\Models\TestAttempt;
use App\Models\User;
use App\Services\PermissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\RbacTestHelpers;
use Tests\TestCase;

class RbacScopeAndDashboardTest extends TestCase
{
    use RefreshDatabase;
    use RbacTestHelpers;

    public function test_own_scope_lists_and_record_actions_exclude_other_and_legacy_null_owner_records(): void
    {
        $this->makeCustomRole('own_content_manager', [
            'courses.view', 'courses.create', 'courses.edit', 'courses.delete', 'courses.approve',
            'tests.view', 'tests.create', 'tests.edit', 'tests.delete',
            'blogs.view', 'blogs.create', 'blogs.edit', 'blogs.delete',
            'library.view', 'library.create', 'library.edit', 'library.delete',
            'students.view',
            'enrollments.view', 'enrollments.create', 'enrollments.revoke', 'enrollments.restore',
        ], ['data_scope' => 'own']);

        $owner = $this->makeStaff('own_content_manager');
        $other = $this->makeStaff('own_content_manager');

        $ownCourse = $this->makeCourse('own-course', $owner->id);
        $otherCourse = $this->makeCourse('other-course', $other->id);
        $legacyCourse = $this->makeCourse('legacy-course', null);

        $ownTest = $this->makeMockTest('own-test', $owner->id);
        $otherTest = $this->makeMockTest('other-test', $other->id);
        $legacyTest = $this->makeMockTest('legacy-test', null);

        $ownBlog = $this->makeBlog('own-blog', $owner->id);
        $otherBlog = $this->makeBlog('other-blog', $other->id);
        $legacyBlog = $this->makeBlog('legacy-blog', null);

        $ownResource = $this->makeResource('own-resource', $owner->id);
        $otherResource = $this->makeResource('other-resource', $other->id);
        $legacyResource = $this->makeResource('legacy-resource', null);

        $this->adminSession($owner)->get(route('admin.courses'))
            ->assertOk()
            ->assertViewHas('courses', fn ($courses) => array_keys($courses) === ['own-course']);

        $this->adminSession($owner)->get(route('admin.tests'))
            ->assertOk()
            ->assertViewHas('tests', fn ($tests) => array_keys($tests) === ['own-test']);

        $this->adminSession($owner)->get(route('admin.blogs'))
            ->assertOk()
            ->assertViewHas('blogs', fn ($blogs) => array_keys($blogs) === ['own-blog']);

        $this->adminSession($owner)->get(route('admin.elibrary'))
            ->assertOk()
            ->assertViewHas('resources', function ($resources) {
                return array_column($resources, 'slug') === ['own-resource'];
            });

        foreach ([$otherCourse, $legacyCourse] as $course) {
            $this->adminSession($owner)->get(route('admin.courses.edit', $course->slug))->assertStatus(403);
            $this->adminSession($owner)->deleteJson(route('admin.courses.delete', $course->slug))->assertStatus(403);
            $this->assertNotNull($course->fresh());
        }

        $this->adminSession($owner)->get(route('admin.courses.edit', 'own-course'))->assertOk();
        $this->adminSession($owner)->delete(route('admin.courses.delete', 'own-course'))->assertRedirect(route('admin.courses'));
        $this->assertNull($ownCourse->fresh());

        foreach ([$otherTest, $legacyTest] as $test) {
            $this->adminSession($owner)->get(route('admin.tests.questions', $test->slug))->assertStatus(403);
            $this->adminSession($owner)->post(route('admin.tests.questions.store', $test->slug), [
                'subject' => 'Biology',
                'question' => 'Blocked?',
                'options' => ['A' => 'a', 'B' => 'b', 'C' => 'c', 'D' => 'd'],
                'correct_option' => 'A',
            ])->assertStatus(403);
            $this->adminSession($owner)->deleteJson(route('admin.tests.delete', $test->slug))->assertStatus(403);
            $this->assertNotNull($test->fresh());
        }

        $this->adminSession($owner)->get(route('admin.tests.questions', 'own-test'))->assertOk();
        $this->adminSession($owner)->delete(route('admin.tests.delete', 'own-test'))->assertRedirect(route('admin.tests'));
        $this->assertNull($ownTest->fresh());

        foreach ([$otherBlog, $legacyBlog] as $blog) {
            $this->adminSession($owner)->deleteJson(route('admin.blogs.delete', $blog->slug))->assertStatus(403);
            $this->assertNotNull($blog->fresh());
        }

        $this->adminSession($owner)->delete(route('admin.blogs.delete', 'own-blog'))->assertRedirect(route('admin.blogs'));
        $this->assertNull($ownBlog->fresh());

        foreach ([$otherResource, $legacyResource] as $resource) {
            $this->adminSession($owner)->deleteJson(route('admin.elibrary.delete', $resource->slug))->assertStatus(403);
            $this->assertNotNull($resource->fresh());
        }

        $this->adminSession($owner)->delete(route('admin.elibrary.delete', 'own-resource'))->assertRedirect(route('admin.elibrary'));
        $this->assertNull($ownResource->fresh());

        // Legacy reviews and enrollments attached to unowned courses are invisible and immutable.
        $ownReview = CourseReview::create([
            'course_id' => $otherCourse->id,
            'name' => 'Legacy Reviewer',
            'rating' => 5,
            'comment' => 'Legacy course review',
            'status' => 'approved',
        ]);

        $this->adminSession($owner)->get(route('admin.reviews'))
            ->assertOk()
            ->assertViewHas('totalReviews', 0);
        $this->adminSession($owner)->post(route('admin.reviews.toggle', $ownReview))->assertStatus(403);
        $this->adminSession($owner)->delete(route('admin.reviews.delete', $ownReview))->assertStatus(403);
        $this->assertSame('approved', $ownReview->fresh()->status);

        $student = User::factory()->create(['role' => 'student']);
        $legacyEnrollment = Enrollment::create([
            'user_id' => $student->id,
            'course_id' => $legacyCourse->id,
            'status' => 'active',
            'source' => 'manual',
            'enrolled_at' => now(),
        ]);

        $this->adminSession($owner)->get(route('admin.enrollments'))
            ->assertOk()
            ->assertViewHas('enrollments', fn ($enrollments) => $enrollments->total() === 0);
        $this->adminSession($owner)->post(route('admin.enrollments.revoke', $legacyEnrollment))->assertStatus(403);
        $this->adminSession($owner)->post(route('admin.enrollments.restore', $legacyEnrollment))->assertStatus(403);
        $this->assertSame('active', $legacyEnrollment->fresh()->status);

        // Student directory also excludes students whose only enrollments are on legacy/unowned courses.
        $this->adminSession($owner)->get(route('admin.students'))
            ->assertOk()
            ->assertViewHas('totals', fn ($totals) => $totals['students'] === 0);
    }

    public function test_dashboard_aggregates_follow_own_scope_and_permission_gating(): void
    {
        $this->makeCustomRole('own_dashboard_manager', [
            'courses.view', 'tests.view', 'library.view', 'students.view',
        ], ['data_scope' => 'own']);

        $owner = $this->makeStaff('own_dashboard_manager');
        $other = $this->makeStaff('own_dashboard_manager');

        $ownCourse = $this->makeCourse('own-course', $owner->id);
        $otherCourse = $this->makeCourse('other-course', $other->id);

        $ownTest = $this->makeMockTest('own-test', $owner->id);
        $otherTest = $this->makeMockTest('other-test', $other->id);

        $this->makeResource('own-resource', $owner->id, ['downloads' => 3]);
        $this->makeResource('other-resource', $other->id, ['downloads' => 7]);

        $ownStudent = User::factory()->create(['role' => 'student', 'name' => 'Own Student']);
        $otherStudent = User::factory()->create(['role' => 'student', 'name' => 'Other Student']);

        Enrollment::create([
            'user_id' => $ownStudent->id,
            'course_id' => $ownCourse->id,
            'status' => 'active',
            'source' => 'manual',
            'enrolled_at' => now(),
        ]);
        Enrollment::create([
            'user_id' => $otherStudent->id,
            'course_id' => $otherCourse->id,
            'status' => 'active',
            'source' => 'manual',
            'enrolled_at' => now(),
        ]);

        TestAttempt::create([
            'user_id' => $ownStudent->id,
            'mock_test_id' => $ownTest->id,
            'test_slug' => $ownTest->slug,
            'test_title' => $ownTest->title,
            'total_questions' => 10,
            'score' => 8,
            'total_marks' => 10,
            'percentage' => 80,
            'passed' => true,
        ]);
        TestAttempt::create([
            'user_id' => $otherStudent->id,
            'mock_test_id' => $otherTest->id,
            'test_slug' => $otherTest->slug,
            'test_title' => $otherTest->title,
            'total_questions' => 10,
            'score' => 4,
            'total_marks' => 10,
            'percentage' => 40,
            'passed' => false,
        ]);

        $ownResponse = $this->adminSession($owner)->get(route('admin.dashboard'));

        $ownResponse->assertOk();
        $ownResponse->assertViewHas('totalStudents', 1);
        $ownResponse->assertViewHas('totalAttempts', 1);
        $ownResponse->assertViewHas('totalDownloads', 3);
        $ownResponse->assertViewHas('courses', fn ($courses) => array_keys($courses) === ['own-course']);
        $ownResponse->assertViewHas('recentAttempts', fn ($attempts) => $attempts->count() === 1
            && $attempts->first()->test_slug === 'own-test');
        $ownResponse->assertViewHas('chartData', function ($chartData) {
            return array_sum($chartData['students']) === 1
                && array_sum($chartData['attempts']) === 1;
        });

        $super = $this->makeSuperAdmin();
        $globalResponse = $this->adminSession($super)->get(route('admin.dashboard'));

        $globalResponse->assertOk();
        $globalResponse->assertViewHas('totalStudents', 2);
        $globalResponse->assertViewHas('totalAttempts', 2);
        $globalResponse->assertViewHas('totalDownloads', 10);
        $globalResponse->assertViewHas('courses', fn ($courses) => count($courses) === 2);
        $globalResponse->assertViewHas('recentAttempts', fn ($attempts) => $attempts->count() === 2);

        // A staff member without tests/library/students permissions receives no scoped aggregates.
        $this->makeCustomRole('courses_only_viewer', ['courses.view']);
        $viewer = $this->makeStaff('courses_only_viewer');
        $this->makeCourse('viewer-own-course', $viewer->id);

        $restricted = $this->adminSession($viewer)->get(route('admin.dashboard'));

        $restricted->assertOk();
        $restricted->assertViewHas('canViewStudents', false);
        $restricted->assertViewHas('canViewTests', false);
        $restricted->assertViewHas('canViewLibrary', false);
        $restricted->assertViewHas('totalStudents', 0);
        $restricted->assertViewHas('totalAttempts', 0);
        $restricted->assertViewHas('totalDownloads', 0);
        $restricted->assertViewHas('recentAttempts', fn ($attempts) => $attempts->count() === 0);
        $restricted->assertViewHas('chartData', function ($chartData) {
            return array_sum($chartData['students']) === 0
                && array_sum($chartData['attempts']) === 0;
        });
        $restricted->assertDontSee('Total Enrolled Students');
        $restricted->assertDontSee('Mock Tests Attempted');
        $restricted->assertDontSee('E-Library Downloads');
    }

    public function test_admin_library_download_is_scoped_and_rejects_null_owner_legacy_resources(): void
    {
        $dir = public_path('uploads/elibrary');
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $token = 'rbac-test-' . uniqid();
        $files = [];
        $makeFile = function (string $name) use ($dir, $token, &$files) {
            $filename = $token . '-' . $name . '.pdf';
            $files[] = $dir . DIRECTORY_SEPARATOR . $filename;
            file_put_contents($dir . DIRECTORY_SEPARATOR . $filename, '%PDF-1.4 test');

            return $filename;
        };

        try {
            $this->makeCustomRole('own_library_manager', ['library.view'], ['data_scope' => 'own']);
            $owner = $this->makeStaff('own_library_manager');
            $other = $this->makeStaff('own_library_manager');

            $ownFile = $makeFile('own');
            $otherFile = $makeFile('other');
            $legacyFile = $makeFile('legacy');

            $ownResource = $this->makeResource('own-book', $owner->id, [
                'file_path' => 'uploads/elibrary/' . $ownFile,
                'file_name' => $ownFile,
                'downloads' => 0,
            ]);
            $otherResource = $this->makeResource('other-book', $other->id, [
                'file_path' => 'uploads/elibrary/' . $otherFile,
                'file_name' => $otherFile,
                'downloads' => 0,
            ]);
            $legacyResource = $this->makeResource('legacy-book', null, [
                'file_path' => 'uploads/elibrary/' . $legacyFile,
                'file_name' => $legacyFile,
                'downloads' => 0,
            ]);

            $this->adminSession($owner)->get(route('e-library.download', 'own-book'))->assertOk();
            $this->assertSame(1, $ownResource->fresh()->downloads);

            $this->adminSession($owner)->get(route('e-library.download', 'other-book'))->assertStatus(403);
            $this->assertSame(0, $otherResource->fresh()->downloads);

            $this->adminSession($owner)->get(route('e-library.download', 'legacy-book'))->assertStatus(403);
            $this->assertSame(0, $legacyResource->fresh()->downloads);

            // A student session cannot bypass the admin session's ownership restriction.
            $student = User::factory()->create(['role' => 'student']);
            $this->actingAs($student)
                ->adminSession($owner)
                ->get(route('e-library.download', 'other-book'))
                ->assertStatus(403);

            $super = $this->makeSuperAdmin();
            $this->adminSession($super)->get(route('e-library.download', 'legacy-book'))->assertOk();
            $this->assertSame(1, $legacyResource->fresh()->downloads);
        } finally {
            foreach ($files as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
        }
    }

    public function test_edit_only_staff_cannot_create_records_through_combined_store_routes(): void
    {
        $this->makeCustomRole('edit_only_editor', [
            'courses.view', 'courses.edit',
            'tests.view', 'tests.edit',
            'blogs.view', 'blogs.edit',
            'library.view', 'library.edit',
        ]);

        $editor = $this->makeStaff('edit_only_editor');

        $this->adminSession($editor)->post(route('admin.courses.store'), [
            'title' => 'Sneaky Course',
            'category' => 'mdcat',
            'price' => 'Free',
            'duration' => '4 weeks',
            'slug' => 'sneaky-course',
        ])->assertStatus(403);
        $this->assertDatabaseMissing('courses', ['slug' => 'sneaky-course']);

        $this->adminSession($editor)->post(route('admin.tests.store'), [
            'title' => 'Sneaky Test',
            'category' => 'mdcat',
            'duration_minutes' => 30,
            'passing_percentage' => 50,
            'slug' => 'sneaky-test',
        ])->assertStatus(403);
        $this->assertDatabaseMissing('mock_tests', ['slug' => 'sneaky-test']);

        $this->adminSession($editor)->post(route('admin.elibrary.store'), [
            'title' => 'Sneaky Resource',
            'category' => 'mdcat',
            'slug' => 'sneaky-resource',
        ])->assertStatus(403);
        $this->assertDatabaseMissing('elibrary_resources', ['slug' => 'sneaky-resource']);

        $this->adminSession($editor)->post(route('admin.blogs.store'), [
            'title' => 'Sneaky Blog',
            'category' => 'MDCAT Preparation',
            'slug' => 'sneaky-blog',
        ])->assertStatus(403);
        $this->assertDatabaseMissing('blogs', ['slug' => 'sneaky-blog']);

        // Editing an existing owned record still works through the combined route.
        $course = $this->makeCourse('existing-course', $editor->id);
        $this->adminSession($editor)->post(route('admin.courses.store'), [
            'title' => 'Updated Existing Course',
            'category' => 'mdcat',
            'price' => 'Free',
            'duration' => '4 weeks',
            'slug' => 'existing-course',
        ])->assertRedirect(route('admin.courses'));
        $this->assertSame('Updated Existing Course', $course->fresh()->title);
    }
}
