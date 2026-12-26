<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\ElibraryResource;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\RbacTestHelpers;
use Tests\TestCase;

class LearningContentAccessTest extends TestCase
{
    use RefreshDatabase;
    use RbacTestHelpers;

    protected function makeStudent(string $email, array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'email' => $email,
            'role' => 'student',
            'is_active' => true,
        ], $attributes));
    }

    protected function enroll(User $student, int $courseId, string $status = Enrollment::STATUS_ACTIVE): Enrollment
    {
        return Enrollment::create([
            'user_id' => $student->id,
            'course_id' => $courseId,
            'status' => $status,
            'source' => 'manual',
            'enrolled_at' => now(),
        ]);
    }

    public function test_private_library_resource_requires_authorization_and_serves_only_through_controller(): void
    {
        Storage::fake('learning');
        Storage::disk('learning')->put('elibrary/study-guide.pdf', '%PDF-1.4 private notes');

        $admin = $this->makeSuperAdmin(['email' => 'library-admin@example.com']);
        $course = $this->makeCourse('library-access-course', $admin->id);
        $resource = $this->makeResource('study-guide', $admin->id, [
            'title' => 'Study Guide',
            'file_name' => 'Study Guide.pdf',
            'file_path' => 'learning:elibrary/study-guide.pdf',
        ]);

        $this->assertArrayNotHasKey('file_path', $resource->toFrontendArray());
        $this->assertFileExists(public_path('uploads/elibrary/.htaccess'));
        $this->assertFileExists(public_path('uploads/courses/handouts/.htaccess'));

        $this->get(route('e-library.download', $resource->slug))
            ->assertRedirect(route('login', ['redirect' => route('e-library.download', $resource->slug)]));

        $expiredStudent = $this->makeStudent('expired-library@example.com');
        $this->enroll($expiredStudent, $course->id, Enrollment::STATUS_REVOKED);
        $this->actingAs($expiredStudent)
            ->get(route('e-library.download', $resource->slug))
            ->assertForbidden();

        $activeStudent = $this->makeStudent('active-library@example.com', ['name' => 'Active Student']);
        $this->enroll($activeStudent, $course->id);
        $this->actingAs($activeStudent)
            ->get(route('e-library.download', $resource->slug))
            ->assertOk()
            ->assertDownload('Study Guide.pdf');
        $this->assertSame(1, (int) $resource->fresh()->downloads);

        $inactiveStudent = $this->makeStudent('inactive-library@example.com', ['is_active' => false]);
        $this->actingAs($inactiveStudent)
            ->getJson(route('e-library.download', $resource->slug))
            ->assertUnauthorized();

        $this->adminSession($admin)
            ->get(route('e-library.download', $resource->slug))
            ->assertOk();

        $this->makeCustomRole('own_library_only', ['library.view'], ['data_scope' => 'own']);
        $scopedStaff = $this->makeStaff('own_library_only', ['email' => 'scoped-library@example.com']);
        $this->adminSession($scopedStaff)
            ->get(route('e-library.download', $resource->slug))
            ->assertForbidden();
    }

    public function test_private_handout_upload_and_download_enforce_access_and_clean_filename(): void
    {
        Storage::fake('learning');
        $admin = $this->makeSuperAdmin(['email' => 'handout-admin@example.com']);
        $course = $this->makeCourse('handout-course', $admin->id);
        $this->makeCustomRole('limited_handout_staff', ['students.view']);
        $limited = $this->makeStaff('limited_handout_staff', ['email' => 'limited-handout@example.com']);

        $upload = $this->adminSession($limited)->post(route('admin.courses.uploadResource'), [
            'resource' => UploadedFile::fake()->create('chapter one.pdf', 16, 'application/pdf'),
        ]);
        $this->assertRedirectedToDashboardWithError($upload);

        $upload = $this->adminSession($admin)->post(route('admin.courses.uploadResource'), [
            'resource' => UploadedFile::fake()->create('chapter one.pdf', 16, 'application/pdf'),
            'course_id' => $course->id,
        ]);
        $upload->assertOk()->assertJson(['success' => true]);

        $filename = $upload->json('file');
        $this->assertStringStartsWith('chapter-one-', $filename);
        $this->assertStringEndsWith('.pdf', $filename);
        Storage::disk('learning')->assertExists('handouts/' . $filename);
        $this->assertDatabaseHas('audit_logs', ['action' => 'course.handout_uploaded']);

        $this->flushSession();
        auth()->logout();

        $this->get(route('course.handout', ['file' => $filename]))
            ->assertRedirect(route('login', ['redirect' => route('course.handout', ['file' => $filename])]));

        $revoked = $this->makeStudent('revoked-handout@example.com');
        $this->enroll($revoked, $course->id, Enrollment::STATUS_REVOKED);
        $this->flushSession();
        auth()->logout();
        $this->actingAs($revoked)
            ->get(route('course.handout', ['file' => $filename]))
            ->assertForbidden();

        $student = $this->makeStudent('active-handout@example.com');
        $this->enroll($student, $course->id);
        $this->flushSession();
        auth()->logout();
        $this->actingAs($student)
            ->get(route('course.handout', ['file' => $filename]))
            ->assertOk()
            ->assertDownload($filename);

        $this->get('/course-handouts/..%2Fsecret.pdf')->assertNotFound();
        $this->get(route('course.handout', ['file' => 'malware.exe']))->assertNotFound();
        $this->flushSession();
        auth()->logout();
        $this->adminSession($limited)
            ->get(route('course.handout', ['file' => $filename]))
            ->assertForbidden();
        $this->flushSession();
        auth()->logout();
        $this->adminSession($admin)
            ->get(route('course.handout', ['file' => $filename]))
            ->assertOk();
    }

    public function test_handout_access_is_scoped_to_owning_course_and_unmapped_files_fail_closed(): void
    {
        Storage::fake('learning');
        $admin = $this->makeSuperAdmin(['email' => 'b1-admin@example.com']);
        $courseA = $this->makeCourse('b1-course-a', $admin->id);
        $courseB = $this->makeCourse('b1-course-b', $admin->id);

        Storage::disk('learning')->put('handouts/course-a-notes.pdf', '%PDF-1.4 course A');
        Storage::disk('learning')->put('handouts/course-b-notes.pdf', '%PDF-1.4 course B');
        Storage::disk('learning')->put('handouts/unmapped-notes.pdf', '%PDF-1.4 unmapped');

        // Upload on a new course without course association stays unmapped (fail closed).
        $upload = $this->adminSession($admin)->post(route('admin.courses.uploadResource'), [
            'resource' => UploadedFile::fake()->create('orphan notes.pdf', 8, 'application/pdf'),
        ]);
        $upload->assertOk()->assertJson(['success' => true]);
        $orphanFile = $upload->json('file');
        $this->assertDatabaseMissing('course_handouts', ['file_name' => $orphanFile]);

        $this->flushSession();
        auth()->logout();

        $studentA = $this->makeStudent('b1-student-a@example.com');
        $this->enroll($studentA, $courseA->id);
        $studentB = $this->makeStudent('b1-student-b@example.com');
        $this->enroll($studentB, $courseB->id);
        $neverEnrolled = $this->makeStudent('b1-never@example.com');

        // Admin assigns ownership via the admin workflow.
        $this->adminSession($admin)
            ->post(route('admin.handouts.assign'), [
                'file_name' => 'course-a-notes.pdf',
                'course_id' => $courseA->id,
            ])
            ->assertSessionHas('success');
        $this->assertDatabaseHas('course_handouts', [
            'course_id' => $courseA->id,
            'file_name' => 'course-a-notes.pdf',
        ]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'course.handout_mapped']);

        $this->flushSession();
        auth()->logout();
        $this->adminSession($admin)
            ->post(route('admin.handouts.assign'), [
                'file_name' => 'course-b-notes.pdf',
                'course_id' => $courseB->id,
            ])
            ->assertSessionHas('success');

        // Admin cannot assign a missing or invalid file.
        $this->adminSession($admin)
            ->post(route('admin.handouts.assign'), [
                'file_name' => 'missing.pdf',
                'course_id' => $courseA->id,
            ])
            ->assertSessionHas('error');
        $this->adminSession($admin)
            ->post(route('admin.handouts.assign'), [
                'file_name' => '../secret.pdf',
                'course_id' => $courseA->id,
            ])
            ->assertSessionHas('error');

        // Own-course access succeeds for each student.
        $this->flushSession();
        auth()->logout();
        $this->actingAs($studentA)
            ->get(route('course.handout', ['file' => 'course-a-notes.pdf']))
            ->assertOk()
            ->assertDownload('course-a-notes.pdf');
        $this->flushSession();
        auth()->logout();
        $this->actingAs($studentB)
            ->get(route('course.handout', ['file' => 'course-b-notes.pdf']))
            ->assertOk()
            ->assertDownload('course-b-notes.pdf');

        // Cross-course access is denied.
        $this->flushSession();
        auth()->logout();
        $this->actingAs($studentA)
            ->get(route('course.handout', ['file' => 'course-b-notes.pdf']))
            ->assertForbidden();

        // Never-enrolled student is denied even for a mapped handout.
        $this->flushSession();
        auth()->logout();
        $this->actingAs($neverEnrolled)
            ->get(route('course.handout', ['file' => 'course-a-notes.pdf']))
            ->assertForbidden();

        // Expired and revoked enrollments are denied.
        $expiredStudent = $this->makeStudent('b1-expired@example.com');
        Enrollment::create([
            'user_id' => $expiredStudent->id,
            'course_id' => $courseA->id,
            'status' => Enrollment::STATUS_ACTIVE,
            'source' => 'manual',
            'enrolled_at' => now()->subMonth(),
            'expires_at' => now()->subDay(),
        ]);
        $this->flushSession();
        auth()->logout();
        $this->actingAs($expiredStudent)
            ->get(route('course.handout', ['file' => 'course-a-notes.pdf']))
            ->assertForbidden();

        $revokedStudent = $this->makeStudent('b1-revoked@example.com');
        $this->enroll($revokedStudent, $courseA->id, Enrollment::STATUS_REVOKED);
        $this->flushSession();
        auth()->logout();
        $this->actingAs($revokedStudent)
            ->get(route('course.handout', ['file' => 'course-a-notes.pdf']))
            ->assertForbidden();

        // Guest is redirected to login for a mapped handout.
        $this->flushSession();
        auth()->logout();
        $this->get(route('course.handout', ['file' => 'course-a-notes.pdf']))
            ->assertRedirect(route('login', ['redirect' => route('course.handout', ['file' => 'course-a-notes.pdf'])]));

        // Unmapped files fail closed for students, guests and admins alike.
        $this->flushSession();
        auth()->logout();
        $this->actingAs($studentA)
            ->get(route('course.handout', ['file' => 'unmapped-notes.pdf']))
            ->assertNotFound();
        $this->flushSession();
        auth()->logout();
        $this->get(route('course.handout', ['file' => 'unmapped-notes.pdf']))
            ->assertNotFound();
        $this->flushSession();
        auth()->logout();
        $this->adminSession($admin)
            ->get(route('course.handout', ['file' => 'unmapped-notes.pdf']))
            ->assertNotFound();

        // Scoped staff who does not own the course is denied both download and mapping.
        $this->makeCustomRole('own_course_staff', ['courses.view', 'courses.edit'], ['data_scope' => 'own']);
        $scopedStaff = $this->makeStaff('own_course_staff', ['email' => 'b1-scoped@example.com']);
        $this->flushSession();
        auth()->logout();
        $this->adminSession($scopedStaff)
            ->get(route('course.handout', ['file' => 'course-a-notes.pdf']))
            ->assertForbidden();
        $this->flushSession();
        auth()->logout();
        $this->adminSession($scopedStaff)
            ->post(route('admin.handouts.assign'), [
                'file_name' => 'unmapped-notes.pdf',
                'course_id' => $courseA->id,
            ])
            ->assertForbidden();

        // Handouts admin index renders for authorized staff.
        $this->flushSession();
        auth()->logout();
        $this->adminSession($admin)
            ->get(route('admin.handouts'))
            ->assertOk()
            ->assertSee('Course Handouts');

        // Unassigning removes only the mapping and preserves the stored file.
        $mapping = \App\Models\CourseHandout::where('file_name', 'course-a-notes.pdf')->firstOrFail();
        $this->adminSession($admin)
            ->delete(route('admin.handouts.destroy', $mapping))
            ->assertSessionHas('success');
        Storage::disk('learning')->assertExists('handouts/course-a-notes.pdf');
        $this->flushSession();
        auth()->logout();
        $this->actingAs($studentA)
            ->get(route('course.handout', ['file' => 'course-a-notes.pdf']))
            ->assertNotFound();
    }

    public function test_saving_course_curriculum_maps_referenced_handouts_to_that_course(): void
    {
        Storage::fake('learning');
        Storage::disk('learning')->put('handouts/chapter-guide.pdf', '%PDF-1.4 guide');
        $admin = $this->makeSuperAdmin(['email' => 'b1-sync-admin@example.com']);

        $curriculum = [[
            'title' => 'Module 1',
            'chapters' => [[
                'title' => 'Chapter 1',
                'topics' => [[
                    'name' => 'Topic 1',
                    'type' => 'lecture',
                    'resources' => [[
                        'name' => 'Chapter Guide',
                        'url' => route('course.handout', ['file' => 'chapter-guide.pdf']),
                        'type' => 'pdf',
                    ]],
                ]],
            ]],
        ]];

        $this->adminSession($admin)
            ->post(route('admin.courses.store'), [
                'title' => 'Synced Course',
                'category' => 'mdcat',
                'price' => 'Free',
                'duration' => '1 week',
                'curriculum_json' => json_encode($curriculum),
            ])
            ->assertRedirect(route('admin.courses'));

        $course = \App\Models\Course::where('slug', 'synced-course')->firstOrFail();
        $this->assertDatabaseHas('course_handouts', [
            'course_id' => $course->id,
            'file_name' => 'chapter-guide.pdf',
            'disk' => 'learning',
            'uploaded_by' => $admin->id,
        ]);
    }

    public function test_private_resource_replacement_and_deletion_cleanup_files_and_audit(): void
    {
        Storage::fake('learning');
        $admin = $this->makeSuperAdmin(['email' => 'resource-cleanup-admin@example.com']);

        $store = fn (string $title) => $this->adminSession($admin)->post(route('admin.elibrary.store'), [
            'title' => $title,
            'slug' => 'cleanup-guide',
            'category' => 'mdcat',
            'file' => UploadedFile::fake()->create($title . '.pdf', 12, 'application/pdf'),
        ]);

        $store('Cleanup Guide One')->assertRedirect(route('admin.elibrary'))->assertSessionHas('success');

        $resource = ElibraryResource::where('slug', 'cleanup-guide')->firstOrFail();
        $firstPath = str_replace('learning:', '', (string) $resource->file_path);
        $this->assertStringStartsWith('elibrary/cleanup-guide-', $firstPath);
        Storage::disk('learning')->assertExists($firstPath);

        $store('Cleanup Guide Two')->assertRedirect(route('admin.elibrary'))->assertSessionHas('success');

        $resource->refresh();
        $secondPath = str_replace('learning:', '', (string) $resource->file_path);
        $this->assertNotSame($firstPath, $secondPath);
        Storage::disk('learning')->assertMissing($firstPath);
        Storage::disk('learning')->assertExists($secondPath);
        $this->assertSame(1, ElibraryResource::where('slug', 'cleanup-guide')->count());

        $this->assertSame(1, AuditLog::where('action', 'library_resource.created')->count());
        $this->assertSame(1, AuditLog::where('action', 'library_resource.updated')->count());

        $this->adminSession($admin)
            ->delete(route('admin.elibrary.delete', 'cleanup-guide'))
            ->assertRedirect(route('admin.elibrary'));

        $this->assertNull(ElibraryResource::where('slug', 'cleanup-guide')->first());
        Storage::disk('learning')->assertMissing($secondPath);
        $this->assertDatabaseHas('audit_logs', ['action' => 'library_resource.deleted']);
    }
}
