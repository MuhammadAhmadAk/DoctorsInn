<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\AnnouncementRead;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\RbacTestHelpers;
use Tests\TestCase;

class AdminAnnouncementsTest extends TestCase
{
    use RefreshDatabase;
    use RbacTestHelpers;

    protected function makeStudent(string $email = 'student@example.com', array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'role' => 'student',
            'is_active' => true,
            'password' => bcrypt('password'),
        ], $attributes));
    }

    protected function makeEnrollment(User $student, Course $course, array $attributes = []): Enrollment
    {
        return Enrollment::create(array_merge([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'status' => Enrollment::STATUS_ACTIVE,
            'source' => 'manual',
            'enrolled_at' => now()->subDays(2),
        ], $attributes));
    }

    protected function makeAnnouncement(array $attributes = []): Announcement
    {
        return Announcement::create(array_merge([
            'title' => 'Announcement ' . uniqid(),
            'content' => 'Announcement body content.',
            'audience_type' => Announcement::AUDIENCE_ALL,
            'course_id' => null,
            'status' => Announcement::STATUS_PUBLISHED,
            'published_at' => now()->subMinute(),
            'expires_at' => null,
        ], $attributes));
    }

    public function test_admin_can_create_update_publish_unpublish_archive_and_delete_with_audit(): void
    {
        $admin = $this->makeSuperAdmin();

        $this->adminSession($admin)
            ->post(route('admin.announcements.store'), [
                'title' => 'Draft announcement',
                'content' => "First line\nSecond line",
                'audience_type' => Announcement::AUDIENCE_ALL,
                'status' => Announcement::STATUS_DRAFT,
            ])
            ->assertRedirect(route('admin.announcements'))
            ->assertSessionHas('success');

        $announcement = Announcement::where('title', 'Draft announcement')->firstOrFail();
        $this->assertSame(Announcement::STATUS_DRAFT, $announcement->status);
        $this->assertSame($admin->id, (int) $announcement->created_by);
        $this->assertSame($admin->id, (int) $announcement->updated_by);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'announcement.created',
            'actor_admin_id' => $admin->id,
            'target_type' => 'Announcement',
            'target_id' => $announcement->id,
        ]);

        $this->post(route('admin.announcements.update', $announcement), [
            'title' => 'Draft announcement updated',
            'content' => 'Updated body',
            'audience_type' => Announcement::AUDIENCE_ALL,
            'status' => Announcement::STATUS_DRAFT,
        ])->assertRedirect(route('admin.announcements'))->assertSessionHas('success');

        $announcement->refresh();
        $this->assertSame('Draft announcement updated', $announcement->title);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'announcement.updated',
            'target_type' => 'Announcement',
            'target_id' => $announcement->id,
        ]);

        $this->post(route('admin.announcements.publish', $announcement))
            ->assertRedirect()
            ->assertSessionHas('success');
        $announcement->refresh();
        $this->assertSame(Announcement::STATUS_PUBLISHED, $announcement->status);
        $this->assertNotNull($announcement->published_at);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'announcement.published',
            'target_type' => 'Announcement',
            'target_id' => $announcement->id,
        ]);

        $this->post(route('admin.announcements.unpublish', $announcement))
            ->assertRedirect()
            ->assertSessionHas('success');
        $announcement->refresh();
        $this->assertSame(Announcement::STATUS_DRAFT, $announcement->status);
        $this->assertNull($announcement->published_at);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'announcement.unpublished',
            'target_type' => 'Announcement',
            'target_id' => $announcement->id,
        ]);

        $this->post(route('admin.announcements.archive', $announcement))
            ->assertRedirect()
            ->assertSessionHas('success');
        $announcement->refresh();
        $this->assertSame(Announcement::STATUS_ARCHIVED, $announcement->status);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'announcement.archived',
            'target_type' => 'Announcement',
            'target_id' => $announcement->id,
        ]);

        $announcementId = $announcement->id;
        $this->delete(route('admin.announcements.delete', $announcement))
            ->assertRedirect(route('admin.announcements'))
            ->assertSessionHas('success');
        $this->assertDatabaseMissing('announcements', ['id' => $announcementId]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'announcement.deleted',
            'target_type' => 'Announcement',
            'target_id' => $announcementId,
        ]);
    }

    public function test_scheduled_and_course_specific_announcements_validate_and_store_correctly(): void
    {
        $admin = $this->makeSuperAdmin();
        $course = $this->makeCourse('mdcat-course');

        $this->adminSession($admin)
            ->post(route('admin.announcements.store'), [
                'title' => 'Future notice',
                'content' => 'Starts tomorrow',
                'audience_type' => Announcement::AUDIENCE_ALL,
                'status' => Announcement::STATUS_SCHEDULED,
                'published_at' => now()->addDay()->toDateTimeString(),
            ])
            ->assertRedirect(route('admin.announcements'));

        $scheduled = Announcement::where('title', 'Future notice')->firstOrFail();
        $this->assertSame(Announcement::STATUS_SCHEDULED, $scheduled->status);

        $this->post(route('admin.announcements.store'), [
            'title' => 'Course notice',
            'content' => 'Only for this course',
            'audience_type' => Announcement::AUDIENCE_COURSE,
            'course_id' => $course->id,
            'status' => Announcement::STATUS_DRAFT,
        ])->assertRedirect(route('admin.announcements'));

        $this->assertDatabaseHas('announcements', [
            'title' => 'Course notice',
            'audience_type' => Announcement::AUDIENCE_COURSE,
            'course_id' => $course->id,
        ]);

        $auditCountBefore = AuditLog::count();

        $this->post(route('admin.announcements.store'), [
            'title' => 'Bad schedule',
            'content' => 'Missing date',
            'audience_type' => Announcement::AUDIENCE_ALL,
            'status' => Announcement::STATUS_SCHEDULED,
        ])->assertSessionHasErrors('published_at');

        $this->post(route('admin.announcements.store'), [
            'title' => 'Bad audience',
            'content' => 'Missing course',
            'audience_type' => Announcement::AUDIENCE_COURSE,
            'status' => Announcement::STATUS_DRAFT,
        ])->assertSessionHasErrors('course_id');

        $this->post(route('admin.announcements.store'), [
            'title' => 'Expired schedule',
            'content' => 'Impossible dates',
            'audience_type' => Announcement::AUDIENCE_ALL,
            'status' => Announcement::STATUS_PUBLISHED,
            'published_at' => now()->subDays(2)->toDateTimeString(),
            'expires_at' => now()->subDay()->toDateTimeString(),
        ])->assertSessionHasErrors('expires_at');

        $this->assertSame($auditCountBefore, AuditLog::count());

        $expired = $this->makeAnnouncement([
            'title' => 'Past expiry draft',
            'status' => Announcement::STATUS_DRAFT,
            'published_at' => null,
            'expires_at' => now()->subDay(),
        ]);

        $this->post(route('admin.announcements.publish', $expired))
            ->assertSessionHas('error');
        $this->assertSame(Announcement::STATUS_DRAFT, $expired->fresh()->status);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'announcement.published',
            'target_id' => $expired->id,
        ]);
    }

    public function test_admin_list_supports_search_status_filtering_and_pagination(): void
    {
        $admin = $this->makeSuperAdmin();

        for ($i = 1; $i <= 16; $i++) {
            $this->makeAnnouncement([
                'title' => sprintf('Draft bulletin %02d', $i),
                'status' => Announcement::STATUS_DRAFT,
                'published_at' => null,
                'created_by' => $admin->id,
            ]);
        }
        $this->makeAnnouncement([
            'title' => 'Live important update',
            'status' => Announcement::STATUS_PUBLISHED,
            'published_at' => now()->subMinute(),
            'created_by' => $admin->id,
        ]);
        $this->makeAnnouncement([
            'title' => 'Archived old update',
            'status' => Announcement::STATUS_ARCHIVED,
            'created_by' => $admin->id,
        ]);

        $this->adminSession($admin)
            ->get(route('admin.announcements', ['status' => 'draft']))
            ->assertOk()
            ->assertViewHas('announcements', function ($paginator) {
                return $paginator->total() === 16 && $paginator->count() === 15;
            });

        $this->get(route('admin.announcements', ['status' => 'draft', 'page' => 2]))
            ->assertOk()
            ->assertViewHas('announcements', fn ($paginator) => $paginator->count() === 1);

        $this->get(route('admin.announcements', ['search' => 'important update']))
            ->assertOk()
            ->assertSee('Live important update')
            ->assertDontSee('Archived old update');

        $this->get(route('admin.announcements', ['status' => 'published']))
            ->assertOk()
            ->assertSee('Live important update')
            ->assertDontSee('Draft bulletin 01');

        $this->get(route('admin.announcements', ['status' => 'archived']))
            ->assertOk()
            ->assertSee('Archived old update')
            ->assertDontSee('Live important update');
    }

    public function test_students_only_see_live_announcements_for_all_or_actively_enrolled_courses(): void
    {
        $student = $this->makeStudent();
        $enrolledCourse = $this->makeCourse('enrolled-course', null, ['title' => 'Enrolled Course']);
        $otherCourse = $this->makeCourse('other-course', null, ['title' => 'Other Course']);
        $expiredCourse = $this->makeCourse('expired-course', null, ['title' => 'Expired Course']);
        $revokedCourse = $this->makeCourse('revoked-course', null, ['title' => 'Revoked Course']);

        $this->makeEnrollment($student, $enrolledCourse);
        $this->makeEnrollment($student, $expiredCourse, ['expires_at' => now()->subDay()]);
        $this->makeEnrollment($student, $revokedCourse, ['status' => Enrollment::STATUS_REVOKED]);

        $visibleAll = $this->makeAnnouncement(['title' => 'Visible to everyone']);
        $visibleCourse = $this->makeAnnouncement([
            'title' => 'Visible to enrolled course',
            'audience_type' => Announcement::AUDIENCE_COURSE,
            'course_id' => $enrolledCourse->id,
        ]);
        $draft = $this->makeAnnouncement(['title' => 'Hidden draft', 'status' => Announcement::STATUS_DRAFT, 'published_at' => null]);
        $scheduled = $this->makeAnnouncement(['title' => 'Hidden scheduled', 'status' => Announcement::STATUS_SCHEDULED, 'published_at' => now()->addDay()]);
        $future = $this->makeAnnouncement(['title' => 'Hidden future published', 'status' => Announcement::STATUS_PUBLISHED, 'published_at' => now()->addHour()]);
        $expired = $this->makeAnnouncement(['title' => 'Hidden expired', 'published_at' => now()->subDays(3), 'expires_at' => now()->subDay()]);
        $archived = $this->makeAnnouncement(['title' => 'Hidden archived', 'status' => Announcement::STATUS_ARCHIVED]);
        $otherCourseNotice = $this->makeAnnouncement([
            'title' => 'Hidden other course',
            'audience_type' => Announcement::AUDIENCE_COURSE,
            'course_id' => $otherCourse->id,
        ]);
        $expiredCourseNotice = $this->makeAnnouncement([
            'title' => 'Hidden expired enrollment course',
            'audience_type' => Announcement::AUDIENCE_COURSE,
            'course_id' => $expiredCourse->id,
        ]);
        $revokedCourseNotice = $this->makeAnnouncement([
            'title' => 'Hidden revoked enrollment course',
            'audience_type' => Announcement::AUDIENCE_COURSE,
            'course_id' => $revokedCourse->id,
        ]);

        $response = $this->actingAs($student)->get(route('student.announcements'));
        $response->assertOk()
            ->assertSee('Visible to everyone')
            ->assertSee('Visible to enrolled course')
            ->assertSee('2 unread')
            ->assertDontSee('Hidden draft')
            ->assertDontSee('Hidden scheduled')
            ->assertDontSee('Hidden future published')
            ->assertDontSee('Hidden expired')
            ->assertDontSee('Hidden archived')
            ->assertDontSee('Hidden other course')
            ->assertDontSee('Hidden expired enrollment course')
            ->assertDontSee('Hidden revoked enrollment course');

        foreach ([$draft, $scheduled, $future, $expired, $archived, $otherCourseNotice, $expiredCourseNotice, $revokedCourseNotice] as $hidden) {
            $this->actingAs($student)
                ->get(route('student.announcements.show', $hidden))
                ->assertNotFound();
        }

        $this->assertSame(0, AnnouncementRead::where('user_id', $student->id)->count());

        $this->actingAs($student)
            ->get(route('student.announcements.show', $visibleAll))
            ->assertOk()
            ->assertSee('Visible to everyone')
            ->assertSee('Announcement body content.');

        $this->assertDatabaseHas('announcement_reads', [
            'announcement_id' => $visibleAll->id,
            'user_id' => $student->id,
        ]);

        $this->actingAs($student)
            ->get(route('student.announcements.show', $visibleAll))
            ->assertOk();
        $this->assertSame(1, AnnouncementRead::where('announcement_id', $visibleAll->id)->where('user_id', $student->id)->count());

        $this->actingAs($student)
            ->get(route('student.announcements'))
            ->assertOk()
            ->assertSee('1 unread');
    }

    public function test_announcement_portal_access_is_blocked_for_inactive_deleted_and_non_student_accounts(): void
    {
        $inactive = $this->makeStudent('inactive@example.com', ['is_active' => false]);
        $deleted = $this->makeStudent('deleted@example.com', ['deleted_at' => now()]);
        $admin = $this->makeSuperAdmin();

        $this->actingAs($inactive)
            ->get(route('student.announcements'))
            ->assertRedirect(route('login'))
            ->assertSessionHas('error');

        $this->actingAs($deleted)
            ->get(route('student.announcements'))
            ->assertRedirect(route('login'))
            ->assertSessionHas('error');

        $this->actingAs($admin)
            ->get(route('student.announcements'))
            ->assertForbidden();

        auth()->logout();
        $this->get(route('student.announcements'))->assertRedirect(route('login'));
    }

    public function test_announcement_content_is_escaped_to_prevent_stored_xss(): void
    {
        $student = $this->makeStudent();
        $announcement = $this->makeAnnouncement([
            'title' => 'Safety <script>alert("title")</script>',
            'content' => "<img src=x onerror=alert('xss')>\n<script>alert('body')</script>",
        ]);

        $index = $this->actingAs($student)->get(route('student.announcements'));
        $index->assertOk();
        $index->assertDontSee('<script>alert("title")</script>', false);
        $index->assertDontSee("<img src=x onerror=alert('xss')>", false);

        $show = $this->actingAs($student)->get(route('student.announcements.show', $announcement));
        $show->assertOk();
        $show->assertSee('&lt;img src=x onerror=alert(&#039;xss&#039;)&gt;', false);
        $show->assertSee('&lt;script&gt;alert(&#039;body&#039;)&lt;/script&gt;', false);
        $show->assertDontSee("<img src=x onerror=alert('xss')>", false);
        $show->assertDontSee("<script>alert('body')</script>", false);
    }

    public function test_announcements_enforce_permissions_and_course_own_scope(): void
    {
        $this->makeCustomRole('announcement_viewer', ['announcements.view'], ['data_scope' => 'all']);
        $viewer = $this->makeStaff('announcement_viewer');
        $admin = $this->makeSuperAdmin();

        $this->adminSession($viewer)
            ->get(route('admin.announcements'))
            ->assertOk();

        $this->adminSession($viewer)
            ->get(route('admin.announcements.create'))
            ->assertRedirect(route('admin.dashboard'))
            ->assertSessionHas('error');

        $this->adminSession($viewer)
            ->post(route('admin.announcements.store'), [
                'title' => 'Should not save',
                'content' => 'No create permission',
                'audience_type' => Announcement::AUDIENCE_ALL,
                'status' => Announcement::STATUS_DRAFT,
            ])
            ->assertRedirect(route('admin.dashboard'))
            ->assertSessionHas('error');

        $this->assertDatabaseMissing('announcements', ['title' => 'Should not save']);

        $this->makeCustomRole('announcement_owner', ['announcements.*'], ['data_scope' => 'own']);
        $owner = $this->makeStaff('announcement_owner');

        $ownCourse = $this->makeCourse('owner-course', $owner->id);
        $otherCourse = $this->makeCourse('other-owner-course', $admin->id);

        $ownAnnouncement = $this->makeAnnouncement([
            'title' => 'Own announcement',
            'created_by' => $owner->id,
        ]);
        $otherAnnouncement = $this->makeAnnouncement([
            'title' => 'Other admin announcement',
            'created_by' => $admin->id,
        ]);

        $this->adminSession($owner)
            ->get(route('admin.announcements'))
            ->assertOk()
            ->assertSee('Own announcement')
            ->assertDontSee('Other admin announcement');

        $this->adminSession($owner)
            ->get(route('admin.announcements.edit', $otherAnnouncement))
            ->assertForbidden();

        $this->adminSession($owner)
            ->post(route('admin.announcements.update', $otherAnnouncement), [
                'title' => 'Hijacked',
                'content' => 'Not allowed',
                'audience_type' => Announcement::AUDIENCE_ALL,
                'status' => Announcement::STATUS_DRAFT,
            ])
            ->assertForbidden();

        $this->adminSession($owner)
            ->delete(route('admin.announcements.delete', $otherAnnouncement))
            ->assertForbidden();

        $this->assertDatabaseHas('announcements', ['id' => $otherAnnouncement->id, 'title' => 'Other admin announcement']);

        $this->adminSession($owner)
            ->post(route('admin.announcements.store'), [
                'title' => 'Foreign course announcement',
                'content' => 'Not allowed',
                'audience_type' => Announcement::AUDIENCE_COURSE,
                'course_id' => $otherCourse->id,
                'status' => Announcement::STATUS_DRAFT,
            ])
            ->assertForbidden();

        $this->adminSession($owner)
            ->post(route('admin.announcements.store'), [
                'title' => 'Allowed course announcement',
                'content' => 'Allowed in own course',
                'audience_type' => Announcement::AUDIENCE_COURSE,
                'course_id' => $ownCourse->id,
                'status' => Announcement::STATUS_DRAFT,
            ])
            ->assertRedirect(route('admin.announcements'));

        $created = Announcement::where('title', 'Allowed course announcement')->firstOrFail();
        $this->assertSame($owner->id, (int) $created->created_by);
        $this->assertSame($ownCourse->id, (int) $created->course_id);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'announcement.created',
            'actor_admin_id' => $owner->id,
            'target_id' => $created->id,
        ]);
    }
}
