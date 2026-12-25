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
