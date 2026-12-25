<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseReview;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\RbacTestHelpers;
use Tests\TestCase;

class ReviewModerationTest extends TestCase
{
    use RefreshDatabase;
    use RbacTestHelpers;

    public function test_guest_reviews_stay_pending_and_do_not_change_rating_or_public_page(): void
    {
        $course = $this->makeCourse('review-guest-course', null, [
            'rating' => '4.5',
            'rating_count' => '10',
        ]);

        $this->post(route('courses.review.store', $course->slug), [
            'name' => 'Guest Reviewer',
            'email' => 'guest.reviewer@example.com',
            'rating' => 1,
            'comment' => 'Pending guest review text must not auto publish.',
        ])->assertRedirect(route('course-details', $course->slug) . '#reviews')
            ->assertSessionHas('review_success');

        $review = CourseReview::firstOrFail();
        $this->assertSame('pending', $review->status);
        $this->assertNull($review->user_id);
        $this->assertSame('Guest Reviewer', $review->name);

        $course->refresh();
        $this->assertSame('4.5', $course->rating);
        $this->assertSame('10', $course->rating_count);

        $this->get(route('course-details', $course->slug))
            ->assertOk()
            ->assertDontSee('Pending guest review text must not auto publish.');

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'review.submitted',
            'target_id' => $review->id,
        ]);
        $audit = \App\Models\AuditLog::where('action', 'review.submitted')->firstOrFail();
        $this->assertSame('pending', $audit->after['status'] ?? null);
        $this->assertNull($audit->after['user_id'] ?? null);
    }

    public function test_authenticated_student_review_is_approved_and_recalculates_rating(): void
    {
        $course = $this->makeCourse('review-student-course', null, [
            'rating' => '4.9',
            'rating_count' => '1k',
        ]);
        $student = User::factory()->create([
            'name' => 'Verified Student',
            'email' => 'verified.reviewer@example.com',
            'role' => 'student',
            'is_active' => true,
        ]);

        $this->actingAs($student)->postJson(route('courses.review.store', $course->slug), [
            'rating' => 5,
            'comment' => 'Excellent anatomy lectures.',
        ])->assertOk()->assertJson(['success' => true]);

        $review = CourseReview::firstOrFail();
        $this->assertSame('approved', $review->status);
        $this->assertSame($student->id, (int) $review->user_id);
        $this->assertSame('Verified Student', $review->name);
        $this->assertSame('verified.reviewer@example.com', $review->email);

        $course->refresh();
        $this->assertSame('5', $course->rating);
        $this->assertSame('1', $course->rating_count);
    }

    public function test_admin_moderation_and_deletion_are_audited_and_sync_course_rating(): void
    {
        $admin = $this->makeSuperAdmin(['email' => 'review-admin@example.com']);
        $course = $this->makeCourse('review-admin-course', $admin->id, [
            'rating' => '5',
            'rating_count' => '1',
        ]);
        $student = User::factory()->create(['role' => 'student', 'is_active' => true, 'name' => 'Rater']);

        $approved = CourseReview::create([
            'course_id' => $course->id,
            'user_id' => $student->id,
            'name' => 'Rater',
            'email' => $student->email,
            'rating' => 5,
            'comment' => 'Already approved review.',
            'status' => 'approved',
        ]);
        $pending = CourseReview::create([
            'course_id' => $course->id,
            'name' => 'Pending Person',
            'email' => 'pending.person@example.com',
            'rating' => 3,
            'comment' => 'Waiting for moderation.',
            'status' => 'pending',
        ]);

        $this->adminSession($admin)
            ->post(route('admin.reviews.toggle', $pending))
            ->assertRedirect();

        $this->assertSame('approved', $pending->fresh()->status);
        $course->refresh();
        $this->assertSame('4', $course->rating);
        $this->assertSame('2', $course->rating_count);
        $this->assertDatabaseHas('audit_logs', ['action' => 'review.status_changed', 'target_id' => $pending->id]);

        $this->adminSession($admin)
            ->post(route('admin.reviews.toggle', $pending))
            ->assertRedirect();

        $this->assertSame('rejected', $pending->fresh()->status);
        $this->assertSame('5', $course->fresh()->rating);
        $this->assertSame('1', $course->fresh()->rating_count);

        $this->adminSession($admin)
            ->delete(route('admin.reviews.delete', $approved))
            ->assertRedirect();

        $this->assertNull($approved->fresh());
        $course->refresh();
        $this->assertSame('5.0', $course->rating);
        $this->assertSame('0', $course->rating_count);
        $this->assertDatabaseHas('audit_logs', ['action' => 'review.deleted']);

        $this->makeCustomRole('review_viewer', ['courses.view']);
        $viewer = $this->makeStaff('review_viewer', ['email' => 'review-viewer@example.com']);
        $this->adminSession($viewer)
            ->postJson(route('admin.reviews.toggle', $pending))
            ->assertForbidden();
    }
}
