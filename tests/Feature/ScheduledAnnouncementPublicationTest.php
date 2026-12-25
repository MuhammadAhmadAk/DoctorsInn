<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\AnnouncementRead;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\RbacTestHelpers;
use Tests\TestCase;

class ScheduledAnnouncementPublicationTest extends TestCase
{
    use RefreshDatabase;
    use RbacTestHelpers;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function makeStudent(string $email = 'scheduled-student@example.com', array $attributes = []): User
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
            'enrolled_at' => now()->subDay(),
        ], $attributes));
    }

    protected function makeAnnouncement(array $attributes = []): Announcement
    {
        return Announcement::create(array_merge([
            'title' => 'Scheduled announcement ' . uniqid(),
            'content' => 'Announcement body content.',
            'audience_type' => Announcement::AUDIENCE_ALL,
            'course_id' => null,
            'status' => Announcement::STATUS_SCHEDULED,
            'published_at' => now(),
            'expires_at' => null,
        ], $attributes));
    }

    public function test_due_scheduled_announcement_publishes_at_boundary_and_becomes_visible_while_future_stays_hidden(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $student = $this->makeStudent('scheduled-visible@example.com');

        $due = $this->makeAnnouncement([
            'title' => 'Due scheduled notice',
            'content' => 'Sensitive announcement body that should not be copied into audit logs.',
            'published_at' => Carbon::parse('2026-12-25 10:30:00'),
        ]);
        $future = $this->makeAnnouncement([
            'title' => 'Future scheduled notice',
            'published_at' => Carbon::parse('2026-12-25 11:00:00'),
        ]);

        $this->artisan('announcements:publish-due')
            ->expectsOutput('0 scheduled announcement(s) published (0 eligible record(s) scanned).')
            ->assertSuccessful();

        $this->assertSame(Announcement::STATUS_SCHEDULED, $due->fresh()->status);
        $this->assertSame(Announcement::STATUS_SCHEDULED, $future->fresh()->status);
        $this->assertSame(0, AuditLog::where('action', 'announcement.auto_published')->count());

        $this->actingAs($student)
            ->get(route('student.announcements'))
            ->assertOk()
            ->assertDontSee('Due scheduled notice')
            ->assertDontSee('Future scheduled notice');

        $this->actingAs($student)
            ->get(route('student.announcements.show', $due))
            ->assertNotFound();

        Carbon::setTestNow('2026-12-25 10:29:59');
        $this->artisan('announcements:publish-due')
            ->expectsOutput('0 scheduled announcement(s) published (0 eligible record(s) scanned).')
            ->assertSuccessful();

        $this->assertSame(Announcement::STATUS_SCHEDULED, $due->fresh()->status);

        Carbon::setTestNow('2026-12-25 10:30:00');
        $this->artisan('announcements:publish-due')
            ->expectsOutput('1 scheduled announcement(s) published (1 eligible record(s) scanned).')
            ->assertSuccessful();

        $due->refresh();
        $this->assertSame(Announcement::STATUS_PUBLISHED, $due->status);
        $this->assertSame('2026-12-25 10:30:00', $due->published_at?->toDateTimeString());
        $this->assertSame(Announcement::STATUS_SCHEDULED, $future->fresh()->status);
        $this->assertSame('2026-12-25 11:00:00', $future->fresh()->published_at?->toDateTimeString());

        $this->actingAs($student)
            ->get(route('student.announcements'))
            ->assertOk()
            ->assertSee('Due scheduled notice')
            ->assertDontSee('Future scheduled notice');

        $this->actingAs($student)
            ->get(route('student.announcements.show', $due))
            ->assertOk()
            ->assertSee('Due scheduled notice');

        $logs = AuditLog::where('action', 'announcement.auto_published')->get();
        $this->assertCount(1, $logs);

        $log = $logs->first();
        $this->assertNull($log->actor_admin_id);
        $this->assertNull($log->actor_name);
        $this->assertNull($log->actor_email);
        $this->assertSame('Announcement', $log->target_type);
        $this->assertSame($due->id, $log->target_id);
        $this->assertSame(Announcement::STATUS_SCHEDULED, $log->before['status']);
        $this->assertSame(Announcement::STATUS_PUBLISHED, $log->after['status']);
        $this->assertSame('Due scheduled notice', $log->metadata['title']);
        $this->assertSame('system', $log->metadata['source']);
        $this->assertSame('scheduled_publication', $log->metadata['trigger']);
        $this->assertArrayNotHasKey('content', $log->metadata);
        $this->assertStringNotContainsString('Sensitive announcement body', json_encode($log->toArray()));
    }

    public function test_expired_scheduled_announcements_are_not_published_while_unexpired_due_rows_publish(): void
    {
        Carbon::setTestNow('2026-12-25 12:00:00');

        $expired = $this->makeAnnouncement([
            'title' => 'Expired scheduled notice',
            'published_at' => Carbon::parse('2026-12-25 11:00:00'),
            'expires_at' => Carbon::parse('2026-12-25 11:30:00'),
        ]);
        $expiringAtCutoff = $this->makeAnnouncement([
            'title' => 'Scheduled notice expiring at cutoff',
            'published_at' => Carbon::parse('2026-12-25 11:00:00'),
            'expires_at' => Carbon::parse('2026-12-25 12:00:00'),
        ]);
        $live = $this->makeAnnouncement([
            'title' => 'Unexpired scheduled notice',
            'published_at' => Carbon::parse('2026-12-25 11:00:00'),
            'expires_at' => Carbon::parse('2026-12-25 12:00:01'),
        ]);

        $this->artisan('announcements:publish-due')
            ->expectsOutput('1 scheduled announcement(s) published (1 eligible record(s) scanned).')
            ->assertSuccessful();

        $this->assertSame(Announcement::STATUS_SCHEDULED, $expired->fresh()->status);
        $this->assertSame(Announcement::STATUS_SCHEDULED, $expiringAtCutoff->fresh()->status);
        $this->assertSame(Announcement::STATUS_PUBLISHED, $live->fresh()->status);
        $this->assertSame('2026-12-25 12:00:01', $live->fresh()->expires_at?->toDateTimeString());

        $this->assertSame(1, AuditLog::where('action', 'announcement.auto_published')->count());
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'announcement.auto_published',
            'target_id' => $expired->id,
        ]);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'announcement.auto_published',
            'target_id' => $expiringAtCutoff->id,
        ]);
    }

    public function test_archived_draft_already_published_deleted_and_missing_date_announcements_are_untouched(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');

        $archived = $this->makeAnnouncement([
            'title' => 'Archived due notice',
            'status' => Announcement::STATUS_ARCHIVED,
            'published_at' => now()->subHour(),
        ]);
        $draft = $this->makeAnnouncement([
            'title' => 'Draft due notice',
            'status' => Announcement::STATUS_DRAFT,
            'published_at' => now()->subHour(),
        ]);
        $alreadyPublished = $this->makeAnnouncement([
            'title' => 'Already published notice',
            'status' => Announcement::STATUS_PUBLISHED,
            'published_at' => now()->subHour(),
        ]);
        $missingDate = $this->makeAnnouncement([
            'title' => 'Scheduled without date',
            'published_at' => null,
        ]);
        $deleted = $this->makeAnnouncement([
            'title' => 'Deleted due notice',
            'published_at' => now()->subHour(),
        ]);
        $deletedId = $deleted->id;
        $deleted->delete();

        $archivedUpdatedAt = $archived->fresh()->updated_at?->toDateTimeString();
        $draftUpdatedAt = $draft->fresh()->updated_at?->toDateTimeString();
        $publishedUpdatedAt = $alreadyPublished->fresh()->updated_at?->toDateTimeString();
        $missingDateUpdatedAt = $missingDate->fresh()->updated_at?->toDateTimeString();

        $this->artisan('announcements:publish-due')
            ->expectsOutput('0 scheduled announcement(s) published (0 eligible record(s) scanned).')
            ->assertSuccessful();

        $this->assertSame(Announcement::STATUS_ARCHIVED, $archived->fresh()->status);
        $this->assertSame(Announcement::STATUS_DRAFT, $draft->fresh()->status);
        $this->assertSame(Announcement::STATUS_PUBLISHED, $alreadyPublished->fresh()->status);
        $this->assertSame(Announcement::STATUS_SCHEDULED, $missingDate->fresh()->status);
        $this->assertNull(Announcement::find($deletedId));

        $this->assertSame($archivedUpdatedAt, $archived->fresh()->updated_at?->toDateTimeString());
        $this->assertSame($draftUpdatedAt, $draft->fresh()->updated_at?->toDateTimeString());
        $this->assertSame($publishedUpdatedAt, $alreadyPublished->fresh()->updated_at?->toDateTimeString());
        $this->assertSame($missingDateUpdatedAt, $missingDate->fresh()->updated_at?->toDateTimeString());

        $this->assertSame(0, AuditLog::where('action', 'announcement.auto_published')->count());
    }

    public function test_dry_run_and_repeated_chunked_runs_do_not_duplicate_publication_or_audit_events(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');

        $first = $this->makeAnnouncement([
            'title' => 'First due notice',
            'published_at' => now()->subMinute(),
        ]);
        $second = $this->makeAnnouncement([
            'title' => 'Second due notice',
            'published_at' => now(),
        ]);

        $this->artisan('announcements:publish-due', ['--dry-run' => true])
            ->expectsOutput('2 scheduled announcement(s) would be published.')
            ->assertSuccessful();

        $this->assertSame(Announcement::STATUS_SCHEDULED, $first->fresh()->status);
        $this->assertSame(Announcement::STATUS_SCHEDULED, $second->fresh()->status);
        $this->assertSame(0, AuditLog::where('action', 'announcement.auto_published')->count());

        $this->artisan('announcements:publish-due', ['--chunk' => 1])
            ->expectsOutput('2 scheduled announcement(s) published (2 eligible record(s) scanned).')
            ->assertSuccessful();

        $first->refresh();
        $second->refresh();
        $this->assertSame(Announcement::STATUS_PUBLISHED, $first->status);
        $this->assertSame(Announcement::STATUS_PUBLISHED, $second->status);
        $this->assertSame(2, AuditLog::where('action', 'announcement.auto_published')->count());
        $this->assertEqualsCanonicalizing(
            [$first->id, $second->id],
            AuditLog::where('action', 'announcement.auto_published')->pluck('target_id')->all()
        );

        $firstUpdatedAt = $first->updated_at?->toDateTimeString();
        $secondUpdatedAt = $second->updated_at?->toDateTimeString();
        $firstPublishedAt = $first->published_at?->toDateTimeString();
        $secondPublishedAt = $second->published_at?->toDateTimeString();

        $this->artisan('announcements:publish-due', ['--chunk' => 1])
            ->expectsOutput('0 scheduled announcement(s) published (0 eligible record(s) scanned).')
            ->assertSuccessful();

        $this->assertSame(Announcement::STATUS_PUBLISHED, $first->fresh()->status);
        $this->assertSame(Announcement::STATUS_PUBLISHED, $second->fresh()->status);
        $this->assertSame(2, AuditLog::where('action', 'announcement.auto_published')->count());
        $this->assertSame($firstUpdatedAt, $first->fresh()->updated_at?->toDateTimeString());
        $this->assertSame($secondUpdatedAt, $second->fresh()->updated_at?->toDateTimeString());
        $this->assertSame($firstPublishedAt, $first->fresh()->published_at?->toDateTimeString());
        $this->assertSame($secondPublishedAt, $second->fresh()->published_at?->toDateTimeString());
    }

    public function test_auto_published_announcements_preserve_audience_and_read_tracking(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $student = $this->makeStudent('announcement-audience@example.com');
        $enrolledCourse = $this->makeCourse('announcement-enrolled-course', null, ['title' => 'Enrolled Course']);
        $otherCourse = $this->makeCourse('announcement-other-course', null, ['title' => 'Other Course']);
        $this->makeEnrollment($student, $enrolledCourse);

        $all = $this->makeAnnouncement([
            'title' => 'Due all-students notice',
            'published_at' => now()->subMinute(),
        ]);
        $enrolled = $this->makeAnnouncement([
            'title' => 'Due enrolled-course notice',
            'audience_type' => Announcement::AUDIENCE_COURSE,
            'course_id' => $enrolledCourse->id,
            'published_at' => now()->subMinute(),
        ]);
        $other = $this->makeAnnouncement([
            'title' => 'Due other-course notice',
            'audience_type' => Announcement::AUDIENCE_COURSE,
            'course_id' => $otherCourse->id,
            'published_at' => now()->subMinute(),
        ]);

        $this->artisan('announcements:publish-due')
            ->expectsOutput('3 scheduled announcement(s) published (3 eligible record(s) scanned).')
            ->assertSuccessful();

        $this->assertSame(Announcement::AUDIENCE_ALL, $all->fresh()->audience_type);
        $this->assertNull($all->fresh()->course_id);
        $this->assertSame(Announcement::AUDIENCE_COURSE, $enrolled->fresh()->audience_type);
        $this->assertSame($enrolledCourse->id, (int) $enrolled->fresh()->course_id);
        $this->assertSame(Announcement::AUDIENCE_COURSE, $other->fresh()->audience_type);
        $this->assertSame($otherCourse->id, (int) $other->fresh()->course_id);

        $this->actingAs($student)
            ->get(route('student.announcements'))
            ->assertOk()
            ->assertSee('Due all-students notice')
            ->assertSee('Due enrolled-course notice')
            ->assertDontSee('Due other-course notice')
            ->assertSee('2 unread');

        $this->actingAs($student)
            ->get(route('student.announcements.show', $other))
            ->assertNotFound();

        $this->actingAs($student)
            ->get(route('student.announcements.show', $enrolled))
            ->assertOk();
        $this->actingAs($student)
            ->get(route('student.announcements.show', $enrolled))
            ->assertOk();
        $this->assertSame(1, AnnouncementRead::where('announcement_id', $enrolled->id)
            ->where('user_id', $student->id)->count());

        $this->actingAs($student)
            ->get(route('student.announcements'))
            ->assertOk()
            ->assertSee('1 unread');

        $this->actingAs($student)
            ->get(route('student.announcements.show', $all))
            ->assertOk();
        $this->assertSame(1, AnnouncementRead::where('announcement_id', $all->id)
            ->where('user_id', $student->id)->count());
        $this->assertSame(2, AnnouncementRead::where('user_id', $student->id)->count());
    }

    public function test_manual_admin_publish_and_unpublish_behavior_remains_unchanged(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $admin = $this->makeSuperAdmin();

        $draft = $this->makeAnnouncement([
            'title' => 'Manual publish notice',
            'status' => Announcement::STATUS_DRAFT,
            'published_at' => null,
        ]);

        $this->adminSession($admin)
            ->post(route('admin.announcements.publish', $draft))
            ->assertRedirect()
            ->assertSessionHas('success');

        $draft->refresh();
        $this->assertSame(Announcement::STATUS_PUBLISHED, $draft->status);
        $this->assertSame('2026-12-25 10:00:00', $draft->published_at?->toDateTimeString());
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'announcement.published',
            'actor_admin_id' => $admin->id,
            'target_type' => 'Announcement',
            'target_id' => $draft->id,
        ]);

        $this->artisan('announcements:publish-due')
            ->expectsOutput('0 scheduled announcement(s) published (0 eligible record(s) scanned).')
            ->assertSuccessful();

        $this->assertSame(Announcement::STATUS_PUBLISHED, $draft->fresh()->status);
        $this->assertSame(0, AuditLog::where('action', 'announcement.auto_published')->count());

        $this->post(route('admin.announcements.unpublish', $draft))
            ->assertRedirect()
            ->assertSessionHas('success');

        $draft->refresh();
        $this->assertSame(Announcement::STATUS_DRAFT, $draft->status);
        $this->assertNull($draft->published_at);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'announcement.unpublished',
            'actor_admin_id' => $admin->id,
            'target_type' => 'Announcement',
            'target_id' => $draft->id,
        ]);
        $this->assertSame(0, AuditLog::where('action', 'announcement.auto_published')->count());
    }
}
