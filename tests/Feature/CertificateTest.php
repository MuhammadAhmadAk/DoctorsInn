<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Certificate;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\LectureProgress;
use App\Models\LectureVideo;
use App\Models\User;
use App\Services\CertificateService;
use App\Services\StudentAccountDeletionService;
use App\Services\StudentMetricsService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RbacTestHelpers;
use Tests\TestCase;

class CertificateTest extends TestCase
{
    use RefreshDatabase;
    use RbacTestHelpers;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function makeStudent(string $email, array $overrides = []): User
    {
        return User::factory()->create(array_merge([
            'name' => 'Ayesha Khan',
            'email' => $email,
            'phone' => '03001234567',
            'target_exam' => 'mdcat',
            'role' => 'student',
            'is_active' => true,
            'email_verified_at' => now(),
            'password' => 'StudentPass123!',
        ], $overrides));
    }

    protected function enroll(User $student, Course $course, array $overrides = []): Enrollment
    {
        $enrollment = Enrollment::create(array_merge([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'status' => Enrollment::STATUS_ACTIVE,
            'source' => 'manual',
            'enrolled_at' => now(),
        ], $overrides));

        Cache::forget('lecture-access:' . $student->id . ':' . $course->id);

        return $enrollment;
    }

    protected function readyLecture(Course $course, User $creator, array $overrides = []): LectureVideo
    {
        return $this->makeLecture($course->id, $creator->id, array_merge([
            'status' => 'ready',
            'progress' => 100,
            'original_path' => 'originals/cert-' . uniqid() . '.mp4',
            'processed_at' => now(),
        ], $overrides));
    }

    protected function completeLecture(User $student, LectureVideo $lecture, array $overrides = []): LectureProgress
    {
        return LectureProgress::create(array_merge([
            'user_id' => $student->id,
            'lecture_video_id' => $lecture->id,
            'course_id' => $lecture->course_id,
            'position_seconds' => 300,
            'duration_seconds' => 300,
            'percent' => 100,
            'completed' => true,
            'completed_at' => now(),
            'last_watched_at' => now(),
        ], $overrides));
    }

    protected function courseWithLectures(User $admin, string $slug, string $title, int $count = 2): array
    {
        $course = $this->makeCourse($slug, $admin->id, ['title' => $title]);
        $lectures = [];
        for ($i = 1; $i <= $count; $i++) {
            $lectures[] = $this->readyLecture($course, $admin, ['title' => $title . ' Lecture ' . $i]);
        }

        return [$course, $lectures];
    }

    public function test_eligible_student_can_claim_certificate_once_with_unique_reference_and_snapshot(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $admin = $this->makeSuperAdmin(['email' => 'cert-admin@example.com']);
        $student = $this->makeStudent('cert-student@example.com', ['name' => 'Ayesha Khan']);
        [$course, $lectures] = $this->courseWithLectures($admin, 'cert-biology', 'MDCAT Biology', 2);
        $this->enroll($student, $course);
        $this->completeLecture($student, $lectures[0]);
        $this->completeLecture($student, $lectures[1]);

        $service = app(CertificateService::class);
        $eligibility = $service->eligibility($student, $course);
        $this->assertTrue($eligibility['eligible']);
        $this->assertSame('eligible', $eligibility['reason']);
        $this->assertSame(2, $eligibility['total']);
        $this->assertSame(2, $eligibility['completed']);
        $this->assertSame(100, $eligibility['percent']);

        $this->actingAs($student)
            ->get(route('student.courses'))
            ->assertOk()
            ->assertSee('Claim Completion Certificate');

        $response = $this->actingAs($student)->post(route('student.certificates.issue', $course));
        $certificate = Certificate::first();
        $this->assertNotNull($certificate);
        $response->assertRedirect(route('student.certificates.show', $certificate));
        $response->assertSessionHas('success');

        $this->assertSame($student->id, (int) $certificate->user_id);
        $this->assertSame($course->id, (int) $certificate->course_id);
        $this->assertMatchesRegularExpression('/^DI-CERT-20261225-[A-Z0-9]{10}$/', $certificate->certificate_number);
        $this->assertSame('Ayesha Khan', $certificate->student_name);
        $this->assertSame('MDCAT Biology', $certificate->course_title);
        $this->assertSame(Certificate::STATUS_VALID, $certificate->status);
        $this->assertSame(2, $certificate->lectures_total);
        $this->assertSame(2, $certificate->lectures_completed);
        $this->assertNotNull($certificate->completed_at);
        $this->assertNotNull($certificate->issued_at);

        $again = $this->actingAs($student)->post(route('student.certificates.issue', $course));
        $again->assertRedirect(route('student.certificates.show', $certificate));
        $this->assertSame(1, Certificate::count());
        $this->assertSame($certificate->certificate_number, Certificate::first()->certificate_number);

        $this->actingAs($student)
            ->get(route('student.courses'))
            ->assertOk()
            ->assertSee('View Certificate');

        // A second student/course pair receives a distinct reference.
        $other = $this->makeStudent('other-cert-student@example.com', ['name' => 'Bilal Ahmed']);
        [$otherCourse, $otherLectures] = $this->courseWithLectures($admin, 'cert-chemistry', 'MDCAT Chemistry', 1);
        $this->enroll($other, $otherCourse);
        $this->completeLecture($other, $otherLectures[0]);
        $second = $service->issue($other, $otherCourse);
        $this->assertNotSame($certificate->certificate_number, $second->certificate_number);
    }

    public function test_incomplete_or_manipulated_claims_are_rejected_server_side(): void
    {
        $admin = $this->makeSuperAdmin(['email' => 'reject-admin@example.com']);
        $student = $this->makeStudent('reject-student@example.com');
        [$course, $lectures] = $this->courseWithLectures($admin, 'cert-incomplete', 'Incomplete Course', 2);
        $this->enroll($student, $course);
        $this->completeLecture($student, $lectures[0]);

        $service = app(CertificateService::class);
        $eligibility = $service->eligibility($student, $course);
        $this->assertFalse($eligibility['eligible']);
        $this->assertSame('incomplete', $eligibility['reason']);
        $this->assertSame(1, $eligibility['completed']);
        $this->assertSame(2, $eligibility['total']);

        $response = $this->actingAs($student)->post(route('student.certificates.issue', $course));
        $response->assertRedirect(route('student.courses'));
        $response->assertSessionHas('warning');
        $this->assertSame(0, Certificate::count());

        // A course the student is not enrolled in cannot be claimed by POSTing its id.
        [$foreignCourse] = $this->courseWithLectures($admin, 'cert-foreign', 'Foreign Course', 1);
        $this->actingAs($student)->post(route('student.certificates.issue', $foreignCourse))
            ->assertRedirect(route('student.courses'))
            ->assertSessionHas('warning');
        $this->assertSame(0, Certificate::count());

        // A course with zero lectures is not automatically eligible.
        $emptyCourse = $this->makeCourse('cert-empty', $admin->id, ['title' => 'Empty Course']);
        $this->enroll($student, $emptyCourse);
        $this->assertSame('no_lectures', $service->eligibility($student, $emptyCourse)['reason']);
        $this->actingAs($student)->post(route('student.certificates.issue', $emptyCourse))
            ->assertRedirect(route('student.courses'));
        $this->assertSame(0, Certificate::count());

        // Inactive or expired enrollment is rejected even when progress is complete.
        $student2 = $this->makeStudent('expired-student@example.com');
        [$expiredCourse, $expiredLectures] = $this->courseWithLectures($admin, 'cert-expired', 'Expired Course', 1);
        $enrollment = $this->enroll($student2, $expiredCourse, [
            'expires_at' => now()->subDay(),
        ]);
        $this->completeLecture($student2, $expiredLectures[0]);
        $this->assertFalse($enrollment->isActive());
        $this->assertSame('enrollment_inactive', $service->eligibility($student2, $expiredCourse)['reason']);
        $this->actingAs($student2)->post(route('student.certificates.issue', $expiredCourse))
            ->assertRedirect(route('student.courses'))
            ->assertSessionHas('warning');
        $this->assertSame(0, Certificate::count());

        // Inactive accounts are not eligible and the service refuses issuance.
        $student3 = $this->makeStudent('inactive-cert@example.com', ['is_active' => false]);
        [$thirdCourse, $thirdLectures] = $this->courseWithLectures($admin, 'cert-inactive', 'Inactive Account Course', 1);
        $this->enroll($student3, $thirdCourse);
        $this->completeLecture($student3, $thirdLectures[0]);
        $this->assertSame('account_inactive', $service->eligibility($student3, $thirdCourse)['reason']);
        try {
            $service->issue($student3, $thirdCourse);
            $this->fail('Inactive accounts must not receive certificates.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('not active', $e->getMessage());
        }
        $this->assertSame(0, Certificate::count());
    }

    public function test_certificate_view_and_download_are_owner_only_and_revoked_downloads_are_blocked(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $admin = $this->makeSuperAdmin(['email' => 'owner-admin@example.com']);
        $owner = $this->makeStudent('owner-student@example.com', ['name' => 'Owner Student']);
        $other = $this->makeStudent('other-student@example.com');
        [$course, $lectures] = $this->courseWithLectures($admin, 'cert-owner', 'Owner Course', 1);
        $this->enroll($owner, $course);
        $this->completeLecture($owner, $lectures[0]);
        $certificate = app(CertificateService::class)->issue($owner, $course);

        $this->get(route('student.certificates.show', $certificate))->assertRedirect(route('login'));
        $this->get(route('student.certificates.download', $certificate))->assertRedirect(route('login'));

        $this->actingAs($other)->get(route('student.certificates.show', $certificate))->assertNotFound();
        $this->actingAs($other)->get(route('student.certificates.download', $certificate))->assertNotFound();

        $show = $this->actingAs($owner)->get(route('student.certificates.show', $certificate));
        $show->assertOk();
        $show->assertSee('Owner Student');
        $show->assertSee('Owner Course');
        $show->assertSee($certificate->certificate_number);
        $show->assertSee(route('certificates.verify', ['reference' => $certificate->certificate_number]));
        $this->assertStringContainsString('no-store', (string) $show->headers->get('Cache-Control'));

        $download = $this->actingAs($owner)->get(route('student.certificates.download', $certificate));
        $download->assertOk();
        $this->assertSame('text/html; charset=UTF-8', $download->headers->get('Content-Type'));
        $disposition = (string) $download->headers->get('Content-Disposition');
        $this->assertStringContainsString('attachment', $disposition);
        $this->assertStringContainsString($certificate->certificate_number, $disposition);
        $this->assertStringContainsString('Owner Student', $download->getContent());
        $this->assertStringContainsString('noindex, nofollow', $download->getContent());

        app(CertificateService::class)->revoke($certificate, $admin, 'Issued in error');

        $this->actingAs($owner)->get(route('student.certificates.download', $certificate))->assertForbidden();
        $this->actingAs($owner)->get(route('student.certificates.show', $certificate))
            ->assertOk()
            ->assertSee('Certificate Revoked')
            ->assertSee('Issued in error');
        $this->actingAs($owner)->get(route('student.certificates.index'))
            ->assertOk()
            ->assertSee('Revoked');
    }

    public function test_public_verification_finds_valid_and_revoked_records_with_noindex(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $admin = $this->makeSuperAdmin(['email' => 'verify-admin@example.com']);
        $student = $this->makeStudent('verify-student@example.com', ['name' => 'Sara Ali']);
        [$course, $lectures] = $this->courseWithLectures($admin, 'cert-verify', 'Verification Course', 1);
        $this->enroll($student, $course);
        $this->completeLecture($student, $lectures[0]);
        $service = app(CertificateService::class);
        $certificate = $service->issue($student, $course);

        $valid = $this->get(route('certificates.verify', ['reference' => strtolower($certificate->certificate_number)]));
        $valid->assertOk();
        $valid->assertSee('Valid Certificate');
        $valid->assertSee('Sara Ali');
        $valid->assertSee('Verification Course');
        $valid->assertSee($certificate->certificate_number);
        $this->assertSame('noindex, nofollow', $valid->headers->get('X-Robots-Tag'));

        $form = $this->get(route('certificates.verify'));
        $form->assertOk();
        $form->assertSee('Certificate Verification');
        $this->assertStringContainsString('noindex', (string) $form->headers->get('X-Robots-Tag'));

        $unknown = $this->get(route('certificates.verify', ['reference' => 'DI-CERT-00000000-NOPE000000']));
        $unknown->assertOk();
        $unknown->assertSee('No certificate record was found');

        $service->revoke($certificate, $admin, 'Administrative review');
        $revoked = $this->get(route('certificates.verify', ['reference' => $certificate->certificate_number]));
        $revoked->assertOk();
        $revoked->assertSee('Revoked');
        $revoked->assertDontSee('Valid Certificate');
        $revoked->assertSee('Administrative review');
    }

    public function test_admin_can_list_revoke_and_restore_certificates_with_audit_and_preserved_snapshot(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $admin = $this->makeSuperAdmin(['email' => 'manage-admin@example.com']);
        $student = $this->makeStudent('manage-student@example.com', ['name' => 'Hassan Raza']);
        [$course, $lectures] = $this->courseWithLectures($admin, 'cert-manage', 'Management Course', 1);
        $this->enroll($student, $course);
        $this->completeLecture($student, $lectures[0]);
        $service = app(CertificateService::class);
        $certificate = $service->issue($student, $course);
        $originalNumber = $certificate->certificate_number;

        $index = $this->adminSession($admin)->get(route('admin.certificates'));
        $index->assertOk();
        $index->assertSee($originalNumber);
        $index->assertSee('Hassan Raza');

        $this->adminSession($admin)
            ->from(route('admin.certificates'))
            ->post(route('admin.certificates.revoke', $certificate), ['reason' => 'Issued in error'])
            ->assertRedirect(route('admin.certificates'))
            ->assertSessionHas('success');

        $revoked = $certificate->fresh();
        $this->assertSame(Certificate::STATUS_REVOKED, $revoked->status);
        $this->assertNotNull($revoked->revoked_at);
        $this->assertSame('Issued in error', $revoked->revoked_reason);
        $this->assertSame($admin->id, (int) $revoked->revoked_by);
        $this->assertSame($originalNumber, $revoked->certificate_number);
        $this->assertSame('Hassan Raza', $revoked->student_name);
        $this->assertSame('Management Course', $revoked->course_title);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'certificate.revoked',
            'target_type' => 'Certificate',
            'target_id' => $certificate->id,
            'actor_admin_id' => $admin->id,
        ]);
        $revokeLog = AuditLog::where('action', 'certificate.revoked')->first();
        $this->assertSame(Certificate::STATUS_VALID, $revokeLog->before['status']);
        $this->assertSame(Certificate::STATUS_REVOKED, $revokeLog->after['status']);

        // A revoked certificate cannot be claimed again by the student.
        $this->actingAs($student)->post(route('student.certificates.issue', $course))
            ->assertRedirect(route('student.courses'))
            ->assertSessionHas('warning');
        $this->assertSame(1, Certificate::count());
        $this->assertSame(Certificate::STATUS_REVOKED, $certificate->fresh()->status);
        $this->assertSame($originalNumber, $certificate->fresh()->certificate_number);

        $revokedFilter = $this->adminSession($admin)->get(route('admin.certificates', ['status' => 'revoked']));
        $revokedFilter->assertOk()->assertSee($originalNumber);
        $validFilter = $this->adminSession($admin)->get(route('admin.certificates', ['status' => 'valid']));
        $validFilter->assertOk()->assertDontSee($originalNumber);

        $this->adminSession($admin)
            ->from(route('admin.certificates'))
            ->post(route('admin.certificates.restore', $certificate))
            ->assertRedirect(route('admin.certificates'))
            ->assertSessionHas('success');

        $restored = $certificate->fresh();
        $this->assertSame(Certificate::STATUS_VALID, $restored->status);
        $this->assertNull($restored->revoked_at);
        $this->assertNull($restored->revoked_reason);
        $this->assertNull($restored->revoked_by);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'certificate.restored',
            'target_type' => 'Certificate',
            'target_id' => $certificate->id,
            'actor_admin_id' => $admin->id,
        ]);

        // Admin student detail surfaces the certificate and management action for authorised staff.
        $this->adminSession($admin)
            ->get(route('admin.students.show', $student))
            ->assertOk()
            ->assertSee($originalNumber)
            ->assertSee('Hassan Raza');
    }

    public function test_rbac_limits_certificate_visibility_and_management_to_permission_and_course_scope(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $this->makeCustomRole('own_cert_manager', [
            'courses.view', 'courses.edit', 'students.view',
        ], ['data_scope' => 'own']);
        $owner = $this->makeStaff('own_cert_manager', ['email' => 'cert-owner@example.com']);
        $other = $this->makeStaff('own_cert_manager', ['email' => 'cert-other@example.com']);

        $ownCourse = $this->makeCourse('cert-own-course', $owner->id, ['title' => 'Own Certificate Course']);
        $otherCourse = $this->makeCourse('cert-other-course', $other->id, ['title' => 'Other Certificate Course']);

        $studentA = $this->makeStudent('scope-a@example.com');
        $studentB = $this->makeStudent('scope-b@example.com');

        foreach ([[$ownCourse, $studentA, $owner], [$otherCourse, $studentB, $other]] as [$course, $student, $creator]) {
            $lecture = $this->readyLecture($course, $creator);
            $this->enroll($student, $course);
            $this->completeLecture($student, $lecture);
        }
        // The own-scope manager can open this student because they are also enrolled in an owned course.
        $this->enroll($studentB, $ownCourse);

        $service = app(CertificateService::class);
        $ownCertificate = $service->issue($studentA, $ownCourse);
        $otherCertificate = $service->issue($studentB, $otherCourse);

        $index = $this->adminSession($owner)->get(route('admin.certificates'));
        $index->assertOk();
        $index->assertSee($ownCertificate->certificate_number);
        $index->assertDontSee($otherCertificate->certificate_number);

        $this->adminSession($owner)
            ->from(route('admin.certificates'))
            ->post(route('admin.certificates.revoke', $otherCertificate), ['reason' => 'Unauthorized'])
            ->assertForbidden();
        $this->assertSame(Certificate::STATUS_VALID, $otherCertificate->fresh()->status);

        $this->adminSession($owner)
            ->from(route('admin.certificates'))
            ->post(route('admin.certificates.revoke', $ownCertificate), ['reason' => 'Scope test'])
            ->assertRedirect(route('admin.certificates'))
            ->assertSessionHas('success');
        $this->assertSame(Certificate::STATUS_REVOKED, $ownCertificate->fresh()->status);
        $this->assertSame($owner->id, (int) $ownCertificate->fresh()->revoked_by);

        // Student detail only marks own-course certificates as manageable.
        $detail = $this->adminSession($owner)->get(route('admin.students.show', $studentB));
        $detail->assertOk();
        $detail->assertSee($otherCertificate->certificate_number);
        $detail->assertDontSee(route('admin.certificates.revoke', $otherCertificate));
        $this->assertStringContainsString('Read only', $detail->getContent());

        // A view-only role can browse the list but cannot revoke or restore.
        $this->makeCustomRole('cert_viewer', ['courses.view']);
        $viewer = $this->makeStaff('cert_viewer', ['email' => 'cert-viewer@example.com']);
        $this->adminSession($viewer)->get(route('admin.certificates'))->assertOk();
        $this->adminSession($viewer)
            ->postJson(route('admin.certificates.revoke', $otherCertificate))
            ->assertForbidden();
        $this->adminSession($viewer)
            ->postJson(route('admin.certificates.restore', $ownCertificate))
            ->assertForbidden();
        $this->assertSame(Certificate::STATUS_VALID, $otherCertificate->fresh()->status);

        // Non-staff authenticated users cannot reach admin certificate endpoints.
        $this->flushSession();
        $this->actingAs($studentA)->get(route('admin.certificates'))->assertRedirect(route('admin.login'));
    }

    public function test_valid_certificates_survive_enrollment_expiry_or_revocation_as_historical_records(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $admin = $this->makeSuperAdmin(['email' => 'history-admin@example.com']);
        $student = $this->makeStudent('history-student@example.com', ['name' => 'Historical Student']);
        [$course, $lectures] = $this->courseWithLectures($admin, 'cert-history', 'Historical Course', 1);
        $enrollment = $this->enroll($student, $course);
        $this->completeLecture($student, $lectures[0]);
        $service = app(CertificateService::class);
        $certificate = $service->issue($student, $course);

        $enrollment->update(['expires_at' => now()->subDay()]);
        Cache::flush();

        $eligibility = $service->eligibility($student->fresh(), $course);
        $this->assertTrue($eligibility['eligible']);
        $this->assertSame('already_issued', $eligibility['reason']);
        $this->assertSame($certificate->id, $eligibility['certificate']->id);

        $this->actingAs($student)->get(route('student.certificates.show', $certificate))
            ->assertOk()
            ->assertSee($certificate->certificate_number);
        $this->actingAs($student)->get(route('student.certificates.download', $certificate))->assertOk();
        $this->actingAs($student)->get(route('student.courses'))
            ->assertOk()
            ->assertSee('View Certificate');

        $enrollment->update(['status' => Enrollment::STATUS_REVOKED, 'expires_at' => null]);
        $this->assertSame(Certificate::STATUS_VALID, $certificate->fresh()->status);
        $this->actingAs($student)->get(route('student.certificates.show', $certificate))->assertOk();
        $this->assertSame($certificate->certificate_number, $certificate->fresh()->certificate_number);
    }

    public function test_account_deletion_revokes_and_anonymizes_issued_certificates_without_restore(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $admin = $this->makeSuperAdmin(['email' => 'deleted-cert-admin@example.com']);
        $student = $this->makeStudent('deleted-cert-student@example.com', ['name' => 'Nadia Iqbal']);
        [$course, $lectures] = $this->courseWithLectures($admin, 'cert-deleted', 'Deleted Account Course', 1);
        $this->enroll($student, $course);
        $this->completeLecture($student, $lectures[0]);
        $service = app(CertificateService::class);
        $certificate = $service->issue($student, $course);
        $number = $certificate->certificate_number;

        $result = app(StudentAccountDeletionService::class)->delete($student->fresh());
        $this->assertSame(1, (int) $result['certificates_revoked']);

        $fresh = $certificate->fresh();
        $this->assertSame(Certificate::STATUS_REVOKED, $fresh->status);
        $this->assertNotNull($fresh->revoked_at);
        $this->assertSame(Certificate::REASON_ACCOUNT_DELETED, $fresh->revoked_reason);
        $this->assertNull($fresh->revoked_by);
        $this->assertSame('Deleted Student', $fresh->student_name);
        $this->assertSame($number, $fresh->certificate_number);
        $this->assertSame('Deleted Account Course', $fresh->course_title);

        $verify = $this->get(route('certificates.verify', ['reference' => $number]));
        $verify->assertOk();
        $verify->assertSee('Revoked');
        $verify->assertSee('Deleted Student');
        $verify->assertDontSee('Nadia Iqbal');

        try {
            $service->restore($fresh, $admin);
            $this->fail('Certificates revoked due to account deletion must not be restored.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('cannot be restored', $e->getMessage());
        }

        $this->adminSession($admin)
            ->from(route('admin.certificates'))
            ->post(route('admin.certificates.restore', $certificate))
            ->assertRedirect(route('admin.certificates'))
            ->assertSessionHas('error');
        $this->assertSame(Certificate::STATUS_REVOKED, $certificate->fresh()->status);

        $adminPage = $this->adminSession($admin)->get(route('admin.certificates'));
        $adminPage->assertOk();
        $adminPage->assertSee($number);
        $adminPage->assertSee('Account deleted');
        $adminPage->assertDontSee(route('admin.certificates.restore', $certificate));
    }

    public function test_certificate_progress_counts_only_ready_lectures_across_eligibility_portal_and_metrics(): void
    {
        Carbon::setTestNow('2026-12-21 11:30:00');
        $admin = $this->makeSuperAdmin(['email' => 'ready-only-admin@example.com']);
        $student = $this->makeStudent('ready-only-student@example.com');
        $course = $this->makeCourse('cert-ready-only', $admin->id, ['title' => 'Ready Only Course']);
        $readyOne = $this->readyLecture($course, $admin, ['title' => 'Ready One']);
        $readyTwo = $this->readyLecture($course, $admin, ['title' => 'Ready Two']);

        $nonReady = [];
        foreach (['queued', 'processing', 'failed', 'draft'] as $status) {
            $nonReady[] = $this->makeLecture($course->id, $admin->id, [
                'title' => ucfirst($status) . ' Lecture',
                'status' => $status,
            ]);
        }

        $this->enroll($student, $course);
        $this->completeLecture($student, $readyOne, [
            'completed_at' => Carbon::parse('2026-12-20 09:00:00'),
        ]);
        $this->completeLecture($student, $readyTwo, [
            'completed_at' => Carbon::parse('2026-12-21 11:30:00'),
        ]);
        // Stale progress on a non-ready lecture must not inflate progress or completion time.
        $this->completeLecture($student, $nonReady[0], [
            'completed_at' => Carbon::parse('2026-12-24 12:00:00'),
        ]);

        $service = app(CertificateService::class);
        $progress = $service->progressForCourse($student->id, $course->id);
        $this->assertSame(2, $progress['total']);
        $this->assertSame(2, $progress['completed']);
        $this->assertSame(100, $progress['percent']);
        $this->assertSame('2026-12-21 11:30:00', $progress['completed_at']?->format('Y-m-d H:i:s'));

        $eligibility = $service->eligibility($student, $course);
        $this->assertTrue($eligibility['eligible']);
        $this->assertSame('eligible', $eligibility['reason']);
        $this->assertSame(2, $eligibility['total']);
        $this->assertSame(2, $eligibility['completed']);
        $this->assertSame('2026-12-21 11:30:00', $eligibility['completed_at']?->format('Y-m-d H:i:s'));

        $metrics = app(StudentMetricsService::class)->stats($student->id);
        $this->assertSame(2, $metrics['total_lectures']);
        $this->assertSame(2, $metrics['completed_lectures']);
        $this->assertSame(100, $metrics['syllabus_completed']);

        $this->actingAs($student)
            ->get(route('student.courses'))
            ->assertOk()
            ->assertSee('100% Completed')
            ->assertSee('2/2 Lessons')
            ->assertSee('Claim Completion Certificate');
    }

    public function test_zero_ready_lectures_is_no_lectures_and_cannot_issue(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $admin = $this->makeSuperAdmin(['email' => 'zero-ready-admin@example.com']);
        $student = $this->makeStudent('zero-ready-student@example.com');
        $course = $this->makeCourse('cert-zero-ready', $admin->id, ['title' => 'Zero Ready Course']);
        $queued = $this->makeLecture($course->id, $admin->id, ['status' => 'queued']);
        $this->makeLecture($course->id, $admin->id, ['status' => 'processing']);
        $this->makeLecture($course->id, $admin->id, ['status' => 'failed']);
        $this->makeLecture($course->id, $admin->id, ['status' => 'draft']);
        $this->enroll($student, $course);
        $this->completeLecture($student, $queued);

        $service = app(CertificateService::class);
        $progress = $service->progressForCourse($student->id, $course->id);
        $this->assertSame(0, $progress['total']);
        $this->assertSame(0, $progress['completed']);
        $this->assertSame(0, $progress['percent']);
        $this->assertNull($progress['completed_at']);

        $eligibility = $service->eligibility($student, $course);
        $this->assertFalse($eligibility['eligible']);
        $this->assertSame('no_lectures', $eligibility['reason']);
        $this->assertNull($eligibility['completed_at']);

        try {
            $service->issue($student, $course);
            $this->fail('A course with zero ready lectures must not issue a certificate.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('no lectures', $e->getMessage());
        }
        $this->assertSame(0, Certificate::count());
    }

    public function test_incomplete_ready_lecture_blocks_eligibility_even_when_non_ready_lectures_exist(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $admin = $this->makeSuperAdmin(['email' => 'incomplete-ready-admin@example.com']);
        $student = $this->makeStudent('incomplete-ready-student@example.com');
        $course = $this->makeCourse('cert-incomplete-ready', $admin->id, ['title' => 'Incomplete Ready Course']);
        $readyOne = $this->readyLecture($course, $admin);
        $this->readyLecture($course, $admin);
        $failed = $this->makeLecture($course->id, $admin->id, ['status' => 'failed']);
        $this->enroll($student, $course);
        $this->completeLecture($student, $readyOne);
        $this->completeLecture($student, $failed);

        $service = app(CertificateService::class);
        $progress = $service->progressForCourse($student->id, $course->id);
        $this->assertSame(2, $progress['total']);
        $this->assertSame(1, $progress['completed']);
        $this->assertSame(50, $progress['percent']);
        $this->assertNull($progress['completed_at']);

        $eligibility = $service->eligibility($student, $course);
        $this->assertFalse($eligibility['eligible']);
        $this->assertSame('incomplete', $eligibility['reason']);
        $this->assertSame(2, $eligibility['total']);
        $this->assertSame(1, $eligibility['completed']);
        $this->assertNull($eligibility['completed_at']);

        try {
            $service->issue($student, $course);
            $this->fail('An incomplete ready lecture must block certificate issuance.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Complete all lectures', $e->getMessage());
        }
        $this->assertSame(0, Certificate::count());
    }

    public function test_existing_90_percent_and_two_second_completion_rules_still_drive_certificate_timestamp(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $admin = $this->makeSuperAdmin(['email' => 'threshold-admin@example.com']);
        $student = $this->makeStudent('threshold-student@example.com');
        $course = $this->makeCourse('cert-threshold', $admin->id, ['title' => 'Threshold Course']);
        $longLecture = $this->readyLecture($course, $admin, ['duration_seconds' => 100]);
        $shortLecture = $this->readyLecture($course, $admin, ['duration_seconds' => 10]);
        $this->enroll($student, $course);

        $this->actingAs($student)->postJson(route('student.lectures.progress', $longLecture), [
            'position' => 89,
            'duration' => 100,
        ])->assertOk()->assertJson([
            'saved' => true,
            'completed' => false,
            'percent' => 89,
        ]);

        Carbon::setTestNow('2026-12-25 10:05:00');
        $this->actingAs($student)->postJson(route('student.lectures.progress', $longLecture), [
            'position' => 90,
            'duration' => 100,
        ])->assertOk()->assertJson([
            'saved' => true,
            'completed' => true,
            'percent' => 90,
        ]);

        Carbon::setTestNow('2026-12-25 10:10:00');
        $this->actingAs($student)->postJson(route('student.lectures.progress', $shortLecture), [
            'position' => 7,
            'duration' => 10,
        ])->assertOk()->assertJson([
            'saved' => true,
            'completed' => false,
            'percent' => 70,
        ]);

        Carbon::setTestNow('2026-12-25 10:11:00');
        $this->actingAs($student)->postJson(route('student.lectures.progress', $shortLecture), [
            'position' => 8,
            'duration' => 10,
        ])->assertOk()->assertJson([
            'saved' => true,
            'completed' => true,
            'percent' => 90,
        ]);

        $service = app(CertificateService::class);
        $eligibility = $service->eligibility($student->fresh(), $course);
        $this->assertTrue($eligibility['eligible']);
        $this->assertSame('2026-12-25 10:11:00', $eligibility['completed_at']?->format('Y-m-d H:i:s'));

        Carbon::setTestNow('2026-12-25 10:15:00');
        $certificate = $service->issue($student->fresh(), $course);
        $this->assertSame('2026-12-25 10:11:00', $certificate->completed_at?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-25 10:15:00', $certificate->issued_at?->format('Y-m-d H:i:s'));
        $this->assertNotSame(
            $certificate->completed_at?->format('Y-m-d H:i:s'),
            $certificate->issued_at?->format('Y-m-d H:i:s')
        );
    }

    public function test_certificate_completion_timestamp_is_normalized_to_application_timezone(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $admin = $this->makeSuperAdmin(['email' => 'timezone-admin@example.com']);
        $student = $this->makeStudent('timezone-student@example.com');
        [$course, $lectures] = $this->courseWithLectures($admin, 'cert-timezone', 'Timezone Course', 2);
        $this->enroll($student, $course);

        $first = $this->completeLecture($student, $lectures[0]);
        $second = $this->completeLecture($student, $lectures[1]);
        DB::table('lecture_progress')->where('id', $first->id)->update([
            'completed_at' => '2026-12-21 16:30:00+05:00',
        ]);
        DB::table('lecture_progress')->where('id', $second->id)->update([
            'completed_at' => '2026-12-21 07:00:00-05:00',
        ]);

        $service = app(CertificateService::class);
        $progress = $service->progressForCourse($student->id, $course->id);
        $this->assertInstanceOf(Carbon::class, $progress['completed_at']);
        $this->assertSame(config('app.timezone'), $progress['completed_at']->timezoneName);
        $this->assertTrue($progress['completed_at']->equalTo(Carbon::parse('2026-12-21 12:00:00', 'UTC')));

        $certificate = $service->issue($student->fresh(), $course);
        $this->assertInstanceOf(Carbon::class, $certificate->completed_at);
        $this->assertSame(config('app.timezone'), $certificate->completed_at->timezoneName);
        $this->assertTrue($certificate->completed_at->equalTo(Carbon::parse('2026-12-21 12:00:00', 'UTC')));
    }

    public function test_missing_or_invalid_historical_completion_timestamps_do_not_invent_issue_time(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $admin = $this->makeSuperAdmin(['email' => 'missing-time-admin@example.com']);
        $service = app(CertificateService::class);

        $missingStudent = $this->makeStudent('missing-time-student@example.com');
        $missingCourse = $this->makeCourse('cert-missing-time', $admin->id, ['title' => 'Missing Time Course']);
        $missingLecture = $this->readyLecture($missingCourse, $admin);
        $this->enroll($missingStudent, $missingCourse);
        $this->completeLecture($missingStudent, $missingLecture, ['completed_at' => null]);

        $missingProgress = $service->progressForCourse($missingStudent->id, $missingCourse->id);
        $this->assertSame(1, $missingProgress['total']);
        $this->assertSame(1, $missingProgress['completed']);
        $this->assertNull($missingProgress['completed_at']);

        $missingEligibility = $service->eligibility($missingStudent, $missingCourse);
        $this->assertTrue($missingEligibility['eligible']);
        $this->assertArrayHasKey('completed_at', $missingEligibility);
        $this->assertNull($missingEligibility['completed_at']);

        $missingCertificate = $service->issue($missingStudent->fresh(), $missingCourse);
        $this->assertNull($missingCertificate->completed_at);
        $this->assertSame('2026-12-25 10:00:00', $missingCertificate->issued_at?->format('Y-m-d H:i:s'));
        $this->assertSame(1, Certificate::count());

        $invalidStudent = $this->makeStudent('invalid-time-student@example.com');
        $invalidCourse = $this->makeCourse('cert-invalid-time', $admin->id, ['title' => 'Invalid Time Course']);
        $invalidLecture = $this->readyLecture($invalidCourse, $admin);
        $this->enroll($invalidStudent, $invalidCourse);
        $invalidProgress = $this->completeLecture($invalidStudent, $invalidLecture);
        DB::table('lecture_progress')->where('id', $invalidProgress->id)->update([
            'completed_at' => 'not-a-valid-timestamp',
        ]);

        $invalidResult = $service->progressForCourse($invalidStudent->id, $invalidCourse->id);
        $this->assertSame(1, $invalidResult['total']);
        $this->assertSame(1, $invalidResult['completed']);
        $this->assertNull($invalidResult['completed_at']);

        $invalidEligibility = $service->eligibility($invalidStudent, $invalidCourse);
        $this->assertTrue($invalidEligibility['eligible']);
        $this->assertNull($invalidEligibility['completed_at']);

        $invalidCertificate = $service->issue($invalidStudent->fresh(), $invalidCourse);
        $this->assertNull($invalidCertificate->completed_at);
        $this->assertSame('2026-12-25 10:00:00', $invalidCertificate->issued_at?->format('Y-m-d H:i:s'));
        $this->assertSame(2, Certificate::count());
    }

    public function test_repeated_issuance_preserves_original_completion_timestamp_and_snapshot(): void
    {
        Carbon::setTestNow('2026-12-20 08:00:00');
        $admin = $this->makeSuperAdmin(['email' => 'repeat-admin@example.com']);
        $student = $this->makeStudent('repeat-student@example.com', ['name' => 'Original Student']);
        $course = $this->makeCourse('cert-repeat', $admin->id, ['title' => 'Original Course Title']);
        $lecture = $this->readyLecture($course, $admin);
        $this->enroll($student, $course);
        $this->completeLecture($student, $lecture);

        Carbon::setTestNow('2026-12-25 10:00:00');
        $service = app(CertificateService::class);
        $certificate = $service->issue($student, $course);
        $number = $certificate->certificate_number;

        Carbon::setTestNow('2026-12-26 12:00:00');
        $student->forceFill(['name' => 'Renamed Student'])->save();
        $course->forceFill(['title' => 'Renamed Course Title'])->save();
        $newLecture = $this->readyLecture($course, $admin, ['title' => 'Late Lecture']);
        $this->completeLecture($student, $newLecture, [
            'completed_at' => Carbon::parse('2026-12-26 11:00:00'),
        ]);

        Carbon::setTestNow('2026-12-27 09:00:00');
        $again = $service->issue($student->fresh(), $course->fresh());

        $this->assertSame(1, Certificate::count());
        $this->assertSame($certificate->id, $again->id);
        $this->assertSame($number, $again->certificate_number);
        $this->assertSame('Original Student', $again->student_name);
        $this->assertSame('Original Course Title', $again->course_title);
        $this->assertSame('2026-12-20 08:00:00', $again->completed_at?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-25 10:00:00', $again->issued_at?->format('Y-m-d H:i:s'));
        $this->assertSame(1, $again->lectures_total);
        $this->assertSame(1, $again->lectures_completed);
    }
}
