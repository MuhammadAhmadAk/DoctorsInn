<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureStudentAccountActive;
use App\Mail\PaymentConfirmationMail;
use App\Models\Commission;
use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\Course;
use App\Models\ElibraryResource;
use App\Models\Enrollment;
use App\Models\LectureProgress;
use App\Models\LectureVideo;
use App\Models\MockTest;
use App\Models\Order;
use App\Models\SalesAgent;
use App\Models\TestAttempt;
use App\Models\User;
use App\Services\CouponService;
use App\Services\EnrollmentService;
use App\Services\LectureStreamService;
use App\Services\PaymentService;
use App\Services\SiteContentService;
use App\Services\StudentAccountDeletionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\Concerns\RbacTestHelpers;
use Tests\TestCase;

class EnrollmentExpiryTest extends TestCase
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
            'name' => 'Expiry Student',
            'email' => $email,
            'phone' => '03001234567',
            'role' => 'student',
            'is_active' => true,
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
        Cache::forget('lecture-access:' . $student->id . ':0');

        return $enrollment;
    }

    protected function makeOrder(User $student, Course $course, array $overrides = []): Order
    {
        $amount = (int) ($overrides['amount'] ?? $course->priceInPaisa());

        return Order::create(array_merge([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'reference' => 'ORD-EXP-' . strtoupper(Str::random(8)),
            'amount' => $amount,
            'original_amount' => $amount,
            'discount_amount' => 0,
            'currency' => 'PKR',
            'status' => Order::STATUS_PENDING,
            'gateway' => 'safepay',
            'gateway_tracker' => 'trk_' . Str::lower(Str::random(10)),
            'payer_name' => $student->name,
            'payer_email' => $student->email,
            'payer_phone' => $student->phone,
        ], $overrides));
    }

    protected function makeAgentAndCoupon(string $code = 'EXP20'): array
    {
        $agentUser = $this->makeStaff('sales_agent', [
            'name' => 'Expiry Agent',
            'email' => 'expiry-agent-' . strtolower($code) . '@example.com',
            'password' => 'AgentPass123!',
        ]);

        $agent = SalesAgent::create([
            'user_id' => $agentUser->id,
            'commission_rate' => 10,
            'is_active' => true,
        ]);

        $coupon = Coupon::create([
            'sales_agent_id' => $agent->id,
            'code' => $code,
            'discount_type' => Coupon::TYPE_PERCENTAGE,
            'value' => 20,
            'per_student_limit' => 5,
            'is_active' => true,
        ]);

        return [$agent, $coupon];
    }

    protected function flushContent(): void
    {
        SiteContentService::flushCache();
    }

    public function test_future_expiry_retains_course_access(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $admin = $this->makeSuperAdmin(['email' => 'future-admin@example.com']);
        $student = $this->makeStudent('future-expiry@example.com');
        $course = $this->makeCourse('future-access-course', $admin->id, [
            'title' => 'Future Access Course',
            'price' => 'Rs. 5,000',
        ]);
        $lecture = $this->makeLecture($course->id, $admin->id, [
            'status' => 'ready',
            'original_path' => 'originals/future-access.mp4',
        ]);
        $enrollment = $this->enroll($student, $course, [
            'expires_at' => now()->addDays(3),
        ]);
        $this->flushContent();

        $fresh = $student->fresh();
        $this->assertTrue($enrollment->fresh()->isActive());
        $this->assertFalse($enrollment->fresh()->isExpired());
        $this->assertSame('Active', $enrollment->fresh()->statusLabel());
        $this->assertTrue($fresh->hasAccessToCourse($course->id));
        $this->assertTrue($fresh->hasLearningAccess());
        $this->assertTrue(app(EnrollmentService::class)->userCanAccess($fresh, $course->id));
        $this->assertSame(1, Enrollment::query()->active()->whereKey($enrollment->id)->count());
        $this->assertSame(0, Enrollment::query()->expired()->whereKey($enrollment->id)->count());

        $this->actingAs($fresh)
            ->get(route('student.classroom', $course->slug))
            ->assertOk();

        $this->actingAs($fresh)
            ->get(route('student.courses'))
            ->assertOk()
            ->assertSee('Access valid until')
            ->assertSee('Enter Classroom')
            ->assertDontSee('Access Expired');

        $this->actingAs($fresh)
            ->postJson(route('student.lectures.url', $lecture))
            ->assertOk()
            ->assertJson(['ready' => true]);

        $this->actingAs($fresh)
            ->postJson(route('student.lectures.progress', $lecture), [
                'position' => 30,
                'duration' => 300,
            ])
            ->assertOk()
            ->assertJson(['saved' => true]);

        $this->assertSame(1, LectureProgress::where('user_id', $student->id)->count());
        $this->actingAs($fresh)->get(route('student.tests'))->assertOk();
        $this->actingAs($fresh)->get(route('student.elibrary'))->assertOk();
        $this->assertTrue($fresh->hasAccessToCourse($course->id));
    }

    public function test_expiry_reached_at_exact_timestamp_denies_access(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $admin = $this->makeSuperAdmin(['email' => 'exact-admin@example.com']);
        $student = $this->makeStudent('exact-expiry@example.com');
        $course = $this->makeCourse('exact-expiry-course', $admin->id, [
            'title' => 'Exact Expiry Course',
        ]);
        $lecture = $this->makeLecture($course->id, $admin->id, [
            'status' => 'ready',
            'original_path' => 'originals/exact-expiry.mp4',
        ]);
        $enrollment = $this->enroll($student, $course, [
            'expires_at' => now(),
        ]);

        $this->assertSame(Enrollment::STATUS_ACTIVE, $enrollment->fresh()->status);
        $this->assertFalse($enrollment->fresh()->isActive());
        $this->assertTrue($enrollment->fresh()->isExpired());
        $this->assertSame('Expired', $enrollment->fresh()->statusLabel());

        $fresh = $student->fresh();
        $this->assertFalse($fresh->hasAccessToCourse($course->id));
        $this->assertFalse($fresh->hasLearningAccess());
        $this->assertFalse(app(EnrollmentService::class)->userCanAccess($fresh, $course->id));
        $this->assertSame(0, Enrollment::query()->active()->whereKey($enrollment->id)->count());
        $this->assertSame(1, Enrollment::query()->expired()->whereKey($enrollment->id)->count());

        $this->actingAs($fresh)
            ->postJson(route('student.lectures.url', $lecture))
            ->assertForbidden();
    }

    public function test_past_expiry_denies_access_even_when_status_is_active(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $admin = $this->makeSuperAdmin(['email' => 'past-admin@example.com']);
        $student = $this->makeStudent('past-expiry@example.com');
        $course = $this->makeCourse('past-expiry-course', $admin->id, [
            'title' => 'Past Expiry Course',
        ]);
        $lecture = $this->makeLecture($course->id, $admin->id, [
            'status' => 'ready',
            'original_path' => 'originals/past-expiry.mp4',
        ]);
        $order = $this->makeOrder($student, $course, [
            'reference' => 'ORD-EXP-PAST01',
            'original_amount' => 500000,
            'amount' => 500000,
            'status' => Order::STATUS_PAID,
            'paid_at' => now()->subDays(10),
        ]);
        $enrollment = $this->enroll($student, $course, [
            'source' => 'safepay',
            'order_id' => $order->id,
            'enrolled_at' => now()->subDays(10),
            'expires_at' => now()->subMinute(),
        ]);
        $this->flushContent();

        $this->assertSame(Enrollment::STATUS_ACTIVE, $enrollment->fresh()->status);
        $this->assertFalse($enrollment->fresh()->isActive());
        $this->assertTrue($enrollment->fresh()->isExpired());
        $this->assertFalse($student->fresh()->hasAccessToCourse($course->id));
        $this->assertFalse($student->fresh()->hasLearningAccess());
        $this->assertFalse(app(EnrollmentService::class)->userCanAccess($student->fresh(), $course->id));
        $this->assertFalse(app(LectureStreamService::class)->canView($lecture, false, true, $student->id));

        $this->actingAs($student)
            ->get(route('student.classroom', $course->slug))
            ->assertRedirect(route('checkout', ['course' => $course->slug]))
            ->assertSessionHas('warning');

        $this->actingAs($student)
            ->get(route('student.courses'))
            ->assertOk()
            ->assertSee('Expired Courses')
            ->assertSee('Expired on')
            ->assertSee('Access Expired')
            ->assertDontSee('Enter Classroom');

        $this->actingAs($student)
            ->get(route('student.orders.show', ['reference' => $order->reference]))
            ->assertOk()
            ->assertSee('Expired on')
            ->assertSee('has expired')
            ->assertDontSee(route('student.classroom', $course->slug));

        $this->actingAs($student)
            ->postJson(route('student.lectures.url', $lecture))
            ->assertForbidden();
    }

    public function test_expire_command_transitions_only_eligible_active_enrollments(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $admin = $this->makeSuperAdmin(['email' => 'command-admin@example.com']);
        $student = $this->makeStudent('command-expiry@example.com');

        $pastCourse = $this->makeCourse('command-past', $admin->id);
        $boundaryCourse = $this->makeCourse('command-boundary', $admin->id);
        $futureCourse = $this->makeCourse('command-future', $admin->id);
        $nullCourse = $this->makeCourse('command-null', $admin->id);
        $revokedCourse = $this->makeCourse('command-revoked', $admin->id);
        $alreadyExpiredCourse = $this->makeCourse('command-already-expired', $admin->id);

        $past = $this->enroll($student, $pastCourse, ['expires_at' => now()->subMinute()]);
        $boundary = $this->enroll($student, $boundaryCourse, ['expires_at' => now()]);
        $future = $this->enroll($student, $futureCourse, ['expires_at' => now()->addMinute()]);
        $null = $this->enroll($student, $nullCourse, ['expires_at' => null]);
        $revoked = $this->enroll($student, $revokedCourse, [
            'status' => Enrollment::STATUS_REVOKED,
            'expires_at' => now()->subDay(),
        ]);
        $alreadyExpired = $this->enroll($student, $alreadyExpiredCourse, [
            'status' => Enrollment::STATUS_EXPIRED,
            'expires_at' => now()->subDay(),
        ]);

        Cache::put('lecture-access:' . $student->id . ':' . $pastCourse->id, ['allowed' => true, 'expires_at' => now()->addMinutes(5)->getTimestamp()], now()->addMinutes(5));
        Cache::put('lecture-access:' . $student->id . ':0', ['allowed' => true, 'expires_at' => null], now()->addMinutes(5));
        Cache::put('lecture-access:' . $student->id . ':' . $futureCourse->id, ['allowed' => true, 'expires_at' => now()->addMinute()->getTimestamp()], now()->addMinutes(5));

        $this->artisan('enrollments:expire', ['--chunk' => 1])
            ->expectsOutput('2 enrollment(s) marked expired (2 eligible record(s) scanned).')
            ->assertSuccessful();

        $this->assertSame(Enrollment::STATUS_EXPIRED, $past->fresh()->status);
        $this->assertSame(Enrollment::STATUS_EXPIRED, $boundary->fresh()->status);
        $this->assertSame(Enrollment::STATUS_ACTIVE, $future->fresh()->status);
        $this->assertSame(Enrollment::STATUS_ACTIVE, $null->fresh()->status);
        $this->assertSame(Enrollment::STATUS_REVOKED, $revoked->fresh()->status);
        $this->assertSame(Enrollment::STATUS_EXPIRED, $alreadyExpired->fresh()->status);

        $this->assertFalse(Cache::has('lecture-access:' . $student->id . ':' . $pastCourse->id));
        $this->assertFalse(Cache::has('lecture-access:' . $student->id . ':0'));
        $this->assertTrue(Cache::has('lecture-access:' . $student->id . ':' . $futureCourse->id));

        $this->assertSame(1, Enrollment::query()->active()->where('course_id', $futureCourse->id)->count());
        $this->assertSame(1, Enrollment::query()->active()->where('course_id', $nullCourse->id)->count());
        $this->assertSame(0, Enrollment::query()->active()->where('course_id', $pastCourse->id)->count());
        $this->assertSame(0, Enrollment::query()->expired()->where('course_id', $revokedCourse->id)->count());
        $this->assertSame(1, Enrollment::query()->expired()->where('course_id', $pastCourse->id)->count());
    }

    public function test_expire_command_is_idempotent_on_repeated_runs(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $admin = $this->makeSuperAdmin(['email' => 'idempotent-admin@example.com']);
        $student = $this->makeStudent('idempotent-expiry@example.com');
        $pastCourse = $this->makeCourse('idempotent-past', $admin->id);
        $futureCourse = $this->makeCourse('idempotent-future', $admin->id);
        $past = $this->enroll($student, $pastCourse, ['expires_at' => now()->subMinute()]);
        $future = $this->enroll($student, $futureCourse, ['expires_at' => now()->addDay()]);

        $this->artisan('enrollments:expire')
            ->expectsOutput('1 enrollment(s) marked expired (1 eligible record(s) scanned).')
            ->assertSuccessful();
        $updatedAt = $past->fresh()->updated_at?->toDateTimeString();

        $this->artisan('enrollments:expire')
            ->expectsOutput('0 enrollment(s) marked expired (0 eligible record(s) scanned).')
            ->assertSuccessful();

        $this->assertSame(Enrollment::STATUS_EXPIRED, $past->fresh()->status);
        $this->assertSame($updatedAt, $past->fresh()->updated_at?->toDateTimeString());
        $this->assertSame(Enrollment::STATUS_ACTIVE, $future->fresh()->status);
    }

    public function test_null_expiry_is_not_auto_expired_and_enroll_keeps_null_expiry(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $admin = $this->makeSuperAdmin(['email' => 'null-admin@example.com']);
        $student = $this->makeStudent('null-expiry@example.com');
        $course = $this->makeCourse('null-expiry-course', $admin->id);
        $otherCourse = $this->makeCourse('null-enroll-course', $admin->id);

        $null = $this->enroll($student, $course, ['expires_at' => null]);
        $manual = app(EnrollmentService::class)->enroll($student, $otherCourse, 'manual');

        $this->artisan('enrollments:expire')->assertSuccessful();

        $this->assertSame(Enrollment::STATUS_ACTIVE, $null->fresh()->status);
        $this->assertNull($null->fresh()->expires_at);
        $this->assertTrue($null->fresh()->isActive());
        $this->assertSame(Enrollment::STATUS_ACTIVE, $manual->fresh()->status);
        $this->assertNull($manual->fresh()->expires_at);
        $this->assertTrue($student->fresh()->hasAccessToCourse($course->id));
        $this->assertTrue($student->fresh()->hasAccessToCourse($otherCourse->id));
        $this->assertSame(0, Enrollment::query()->expired()->count());
    }

    public function test_revoked_enrollment_remains_revoked(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $admin = $this->makeSuperAdmin(['email' => 'revoked-admin@example.com']);
        $student = $this->makeStudent('revoked-expiry@example.com');
        $course = $this->makeCourse('revoked-expiry-course', $admin->id);
        $revoked = $this->enroll($student, $course, [
            'status' => Enrollment::STATUS_REVOKED,
            'expires_at' => now()->subDay(),
        ]);

        $this->artisan('enrollments:expire')
            ->expectsOutput('0 enrollment(s) marked expired (0 eligible record(s) scanned).')
            ->assertSuccessful();

        $this->assertSame(Enrollment::STATUS_REVOKED, $revoked->fresh()->status);
        $this->assertFalse($revoked->fresh()->isExpired());
        $this->assertSame('Revoked', $revoked->fresh()->statusLabel());
        $this->assertFalse($student->fresh()->hasAccessToCourse($course->id));
        $this->assertSame(0, Enrollment::query()->expired()->count());
    }

    public function test_deleted_and_inactive_students_remain_blocked(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $admin = $this->makeSuperAdmin(['email' => 'blocked-admin@example.com']);
        $course = $this->makeCourse('blocked-course', $admin->id);
        $lecture = $this->makeLecture($course->id, $admin->id, [
            'status' => 'ready',
            'original_path' => 'originals/blocked.mp4',
        ]);

        $inactive = $this->makeStudent('inactive-expiry@example.com', ['is_active' => false]);
        $inactiveEnrollment = $this->enroll($inactive, $course, ['expires_at' => now()->addDay()]);

        $this->assertFalse($inactive->fresh()->hasAccessToCourse($course->id));
        $this->assertFalse($inactive->fresh()->hasLearningAccess());
        $this->assertFalse(app(EnrollmentService::class)->userCanAccess($inactive->fresh(), $course->id));
        $this->assertFalse(app(LectureStreamService::class)->canView($lecture, false, true, $inactive->id));

        $this->actingAs($inactive)
            ->getJson(route('student.dashboard'))
            ->assertStatus(401);

        $signed = URL::temporarySignedRoute('lectures.original', now()->addMinutes(10), ['video' => $lecture->id]);
        $this->actingAs($inactive)->get($signed)->assertForbidden();

        $this->assertSame(Enrollment::STATUS_ACTIVE, $inactiveEnrollment->fresh()->status);
        $this->assertSame(0, LectureProgress::where('user_id', $inactive->id)->count());

        $deleted = $this->makeStudent('deleted-expiry@example.com');
        $deletedEnrollment = $this->enroll($deleted, $course, ['expires_at' => now()->addDay()]);
        app(StudentAccountDeletionService::class)->delete($deleted);

        $deletedFresh = User::find($deleted->id);
        $this->assertTrue($deletedFresh->isDeletedAccount());
        $this->assertFalse($deletedFresh->hasAccessToCourse($course->id));
        $this->assertFalse($deletedFresh->hasLearningAccess());
        $this->assertFalse(app(EnrollmentService::class)->userCanAccess($deletedFresh, $course->id));
        $this->assertFalse(app(LectureStreamService::class)->canView($lecture, false, true, $deletedFresh->id));
        $this->assertSame(Enrollment::STATUS_REVOKED, $deletedEnrollment->fresh()->status);

        $this->actingAs($deletedFresh)
            ->getJson(route('student.dashboard'))
            ->assertStatus(401);

        $this->actingAs($deletedFresh)->get($signed)->assertForbidden();

        $this->withoutMiddleware(EnsureStudentAccountActive::class)
            ->actingAs($inactive)
            ->postJson(route('student.lectures.progress', $lecture), [
                'position' => 10,
                'duration' => 120,
            ])
            ->assertForbidden()
            ->assertJson(['saved' => false]);

        $this->withoutMiddleware(EnsureStudentAccountActive::class)
            ->actingAs($deletedFresh)
            ->postJson(route('student.lectures.progress', $lecture), [
                'position' => 20,
                'duration' => 120,
            ])
            ->assertForbidden()
            ->assertJson(['saved' => false]);

        $this->assertSame(0, LectureProgress::where('user_id', $inactive->id)->count());
        $this->assertSame(0, LectureProgress::where('user_id', $deleted->id)->count());
    }

    public function test_signed_lecture_urls_and_cached_access_cannot_bypass_expiry(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $admin = $this->makeSuperAdmin(['email' => 'signed-admin@example.com']);
        $student = $this->makeStudent('signed-expiry@example.com');
        $course = $this->makeCourse('signed-expiry-course', $admin->id);
        $lecture = $this->makeLecture($course->id, $admin->id, [
            'status' => 'ready',
            'original_path' => 'originals/signed-expiry.mp4',
        ]);
        $enrollment = $this->enroll($student, $course, [
            'expires_at' => now()->addMinutes(5),
        ]);
        $cacheKey = 'lecture-access:' . $student->id . ':' . $course->id;

        $initial = $this->actingAs($student)
            ->postJson(route('student.lectures.url', $lecture))
            ->assertOk()
            ->assertJson(['ready' => true]);

        $playerUrl = $initial->json('url');
        $longLivedSigned = URL::temporarySignedRoute('lectures.original', now()->addHours(6), [
            'video' => $lecture->id,
        ]);
        $this->assertTrue(Cache::has($cacheKey));

        Carbon::setTestNow('2026-12-25 10:10:00');

        $this->assertSame(Enrollment::STATUS_ACTIVE, $enrollment->fresh()->status);
        $this->assertFalse($enrollment->fresh()->isActive());

        $this->actingAs($student)->get($longLivedSigned)->assertForbidden();
        $this->assertFalse(Cache::has($cacheKey));

        if (is_string($playerUrl) && $playerUrl !== '') {
            $this->actingAs($student)->get($playerUrl)->assertForbidden();
        }

        $this->actingAs($student)
            ->postJson(route('student.lectures.url', $lecture))
            ->assertForbidden();

        Cache::put($cacheKey, true, now()->addMinutes(30));
        $this->actingAs($student)->get($longLivedSigned)->assertForbidden();
        $this->assertFalse(Cache::has($cacheKey));

        Cache::put($cacheKey, [
            'allowed' => true,
            'expires_at' => now()->subMinute()->getTimestamp(),
        ], now()->addMinutes(30));
        $this->actingAs($student)
            ->postJson(route('student.lectures.url', $lecture))
            ->assertForbidden();
        $this->assertFalse(Cache::has($cacheKey));
    }

    public function test_progress_and_mock_test_access_denied_after_expiry(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $admin = $this->makeSuperAdmin(['email' => 'learning-admin@example.com']);
        $student = $this->makeStudent('learning-expiry@example.com');
        $course = $this->makeCourse('learning-expiry-course', $admin->id);
        $lecture = $this->makeLecture($course->id, $admin->id, [
            'status' => 'ready',
            'original_path' => 'originals/learning-expiry.mp4',
        ]);
        $mockTest = $this->makeMockTest('expiry-mock-test', $admin->id, [
            'title' => 'Expiry Mock Test',
        ]);
        $resource = $this->makeResource('expiry-library-resource', $admin->id, [
            'title' => 'Expiry Library Resource',
        ]);
        $this->enroll($student, $course, ['expires_at' => now()->subMinute()]);
        $this->flushContent();

        $this->actingAs($student)
            ->postJson(route('student.lectures.progress', $lecture), [
                'position' => 40,
                'duration' => 400,
            ])
            ->assertForbidden()
            ->assertJson(['saved' => false]);
        $this->assertSame(0, LectureProgress::where('user_id', $student->id)->count());

        $this->actingAs($student)->get(route('test.take', $mockTest->slug))->assertForbidden();
        $this->actingAs($student)
            ->post(route('test.submit', $mockTest->slug), ['answers' => []])
            ->assertForbidden();
        $this->assertSame(0, TestAttempt::where('user_id', $student->id)->count());

        $this->actingAs($student)->get(route('e-library.download', $resource->slug))->assertForbidden();

        $this->actingAs($student)
            ->get(route('student.tests'))
            ->assertRedirect(route('student.courses'))
            ->assertSessionHas('warning');

        $this->actingAs($student)
            ->get(route('student.elibrary'))
            ->assertRedirect(route('student.courses'))
            ->assertSessionHas('warning');
    }

    public function test_expiry_is_isolated_to_the_expired_student(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $admin = $this->makeSuperAdmin(['email' => 'isolation-expiry-admin@example.com']);
        $expiredStudent = $this->makeStudent('isolation-expired@example.com');
        $activeStudent = $this->makeStudent('isolation-active@example.com');
        $course = $this->makeCourse('isolation-expiry-course', $admin->id);
        $lecture = $this->makeLecture($course->id, $admin->id, [
            'status' => 'ready',
            'original_path' => 'originals/isolation-expiry.mp4',
        ]);
        $expiredEnrollment = $this->enroll($expiredStudent, $course, [
            'expires_at' => now()->subMinute(),
        ]);
        $activeEnrollment = $this->enroll($activeStudent, $course, [
            'expires_at' => now()->addDay(),
        ]);
        $otherProgress = LectureProgress::create([
            'user_id' => $activeStudent->id,
            'lecture_video_id' => $lecture->id,
            'course_id' => $course->id,
            'position_seconds' => 60,
            'duration_seconds' => 300,
            'percent' => 20,
            'completed' => false,
        ]);

        $this->artisan('enrollments:expire')->assertSuccessful();

        $this->assertSame(Enrollment::STATUS_EXPIRED, $expiredEnrollment->fresh()->status);
        $this->assertSame(Enrollment::STATUS_ACTIVE, $activeEnrollment->fresh()->status);
        $this->assertFalse($expiredStudent->fresh()->hasAccessToCourse($course->id));
        $this->assertTrue($activeStudent->fresh()->hasAccessToCourse($course->id));

        $this->actingAs($expiredStudent)
            ->postJson(route('student.lectures.url', $lecture))
            ->assertForbidden();

        $this->actingAs($expiredStudent)
            ->postJson(route('student.lectures.progress', $lecture), [
                'position' => 10,
                'duration' => 100,
            ])
            ->assertForbidden();

        $this->actingAs($activeStudent)
            ->postJson(route('student.lectures.url', $lecture))
            ->assertOk()
            ->assertJson(['ready' => true]);

        $this->actingAs($activeStudent)
            ->postJson(route('student.lectures.progress', $lecture), [
                'position' => 120,
                'duration' => 300,
            ])
            ->assertOk()
            ->assertJson(['saved' => true]);

        $this->assertSame(1, LectureProgress::where('user_id', $activeStudent->id)->count());
        $this->assertSame(120, (int) $otherProgress->fresh()->position_seconds);
        $this->assertSame(0, LectureProgress::where('user_id', $expiredStudent->id)->count());
    }

    public function test_verified_payment_and_expiry_preserve_orders_coupons_and_commissions(): void
    {
        Mail::fake();
        Carbon::setTestNow('2026-12-25 10:00:00');
        $admin = $this->makeSuperAdmin(['email' => 'payment-expiry-admin@example.com']);
        $student = $this->makeStudent('payment-expiry@example.com', [
            'name' => 'Payment Expiry Student',
        ]);
        [$agent, $coupon] = $this->makeAgentAndCoupon('EXP20');
        $course = $this->makeCourse('payment-expiry-course', $admin->id, [
            'title' => 'Payment Expiry Course',
            'price' => 'Rs. 5,000',
        ]);
        $order = $this->makeOrder($student, $course, [
            'reference' => 'ORD-EXP-PAY01',
            'amount' => 400000,
            'original_amount' => 500000,
            'discount_amount' => 100000,
            'coupon_id' => $coupon->id,
            'coupon_code' => $coupon->code,
            'sales_agent_id' => $agent->id,
            'gateway_tracker' => 'trk_exp_pay_01',
        ]);
        app(CouponService::class)->reserve($coupon, $order, $student, [
            'original_paisa' => 500000,
            'discount_paisa' => 100000,
            'final_paisa' => 400000,
        ]);

        $tracker = ['state' => 'TRACKER_ENDED', 'amount' => 400000, 'currency' => 'PKR'];
        $payments = app(PaymentService::class);
        $this->assertTrue($payments->applyTracker($order, $tracker));

        $order->refresh();
        $paidAt = $order->paid_at?->toDateTimeString();
        $enrollment = Enrollment::where('user_id', $student->id)->firstOrFail();
        $couponUsage = CouponUsage::where('order_id', $order->id)->firstOrFail();
        $commission = Commission::where('order_id', $order->id)->firstOrFail();

        $this->assertSame(Order::STATUS_PAID, $order->status);
        $this->assertNotNull($order->paid_at);
        $this->assertSame(Enrollment::STATUS_ACTIVE, $enrollment->status);
        $this->assertSame('safepay', $enrollment->source);
        $this->assertSame($order->id, $enrollment->order_id);
        $this->assertNull($enrollment->expires_at);
        $this->assertSame(CouponUsage::STATUS_REDEEMED, $couponUsage->status);
        $this->assertSame(Commission::STATUS_PENDING, $commission->status);
        $this->assertSame(40000, $commission->commission_amount);

        $this->assertTrue($payments->applyTracker($order->fresh(), $tracker));

        $this->assertSame(1, Enrollment::where('user_id', $student->id)->where('course_id', $course->id)->count());
        $this->assertSame(1, Commission::where('order_id', $order->id)->count());
        $this->assertSame(CouponUsage::STATUS_REDEEMED, $couponUsage->fresh()->status);
        $this->assertSame($paidAt, $order->fresh()->paid_at?->toDateTimeString());
        Mail::assertSent(PaymentConfirmationMail::class, 1);

        $enrollment->update(['expires_at' => now()->subMinute()]);
        $this->artisan('enrollments:expire')->assertSuccessful();
        $this->assertSame(Enrollment::STATUS_EXPIRED, $enrollment->fresh()->status);

        $this->assertTrue($payments->applyTracker($order->fresh(), $tracker));
        $this->assertSame(Enrollment::STATUS_EXPIRED, $enrollment->fresh()->status);
        $this->assertSame(1, Enrollment::where('user_id', $student->id)->where('course_id', $course->id)->count());
        $this->assertSame(Order::STATUS_PAID, $order->fresh()->status);
        $this->assertSame(400000, $order->fresh()->amount);
        $this->assertSame(500000, $order->fresh()->original_amount);
        $this->assertSame(100000, $order->fresh()->discount_amount);
        $this->assertSame('EXP20', $order->fresh()->coupon_code);
        $this->assertSame($agent->id, $order->fresh()->sales_agent_id);
        $this->assertSame($paidAt, $order->fresh()->paid_at?->toDateTimeString());
        $this->assertSame(CouponUsage::STATUS_REDEEMED, $couponUsage->fresh()->status);
        $this->assertSame(Commission::STATUS_PENDING, $commission->fresh()->status);
        $this->assertSame(40000, $commission->fresh()->commission_amount);
        $this->assertSame(1, Commission::where('order_id', $order->id)->count());

        $this->adminSession($admin)
            ->get(route('admin.enrollments.receipt', ['reference' => $order->reference]))
            ->assertOk()
            ->assertSee('ORD-EXP-PAY01')
            ->assertSee('Payment Expiry Course')
            ->assertSee('Rs 4,000.00');
    }

    public function test_account_deletion_and_expiry_do_not_overwrite_each_other(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $admin = $this->makeSuperAdmin(['email' => 'delete-expiry-admin@example.com']);

        $student = $this->makeStudent('delete-expiry-order1@example.com');
        $futureCourse = $this->makeCourse('delete-expiry-future', $admin->id);
        $pastCourse = $this->makeCourse('delete-expiry-past', $admin->id);
        $alreadyExpiredCourse = $this->makeCourse('delete-expiry-already', $admin->id);
        $future = $this->enroll($student, $futureCourse, ['expires_at' => now()->addDay()]);
        $past = $this->enroll($student, $pastCourse, ['expires_at' => now()->subMinute()]);
        $alreadyExpired = $this->enroll($student, $alreadyExpiredCourse, [
            'status' => Enrollment::STATUS_EXPIRED,
            'expires_at' => now()->subDay(),
        ]);

        $this->artisan('enrollments:expire')->assertSuccessful();
        $this->assertSame(Enrollment::STATUS_ACTIVE, $future->fresh()->status);
        $this->assertSame(Enrollment::STATUS_EXPIRED, $past->fresh()->status);

        app(StudentAccountDeletionService::class)->delete($student->fresh());
        $deleted = User::find($student->id);
        $this->assertTrue($deleted->isDeletedAccount());
        $this->assertFalse($deleted->hasAccessToCourse($futureCourse->id));
        $this->assertFalse($deleted->hasLearningAccess());
        $this->assertSame(Enrollment::STATUS_REVOKED, $future->fresh()->status);
        $this->assertSame(Enrollment::STATUS_EXPIRED, $past->fresh()->status);
        $this->assertSame(Enrollment::STATUS_EXPIRED, $alreadyExpired->fresh()->status);

        $this->artisan('enrollments:expire')
            ->expectsOutput('0 enrollment(s) marked expired (0 eligible record(s) scanned).')
            ->assertSuccessful();
        $this->assertSame(Enrollment::STATUS_REVOKED, $future->fresh()->status);
        $this->assertSame(Enrollment::STATUS_EXPIRED, $past->fresh()->status);
        $this->assertSame(Enrollment::STATUS_EXPIRED, $alreadyExpired->fresh()->status);

        $lateStudent = $this->makeStudent('delete-expiry-order2@example.com');
        $lateCourse = $this->makeCourse('delete-expiry-late', $admin->id);
        $lateEnrollment = $this->enroll($lateStudent, $lateCourse, [
            'expires_at' => now()->subMinute(),
        ]);

        app(StudentAccountDeletionService::class)->delete($lateStudent->fresh());
        $this->assertSame(Enrollment::STATUS_REVOKED, $lateEnrollment->fresh()->status);

        $this->artisan('enrollments:expire')
            ->expectsOutput('0 enrollment(s) marked expired (0 eligible record(s) scanned).')
            ->assertSuccessful();
        $this->assertSame(Enrollment::STATUS_REVOKED, $lateEnrollment->fresh()->status);
        $this->assertSame(Enrollment::STATUS_EXPIRED, $past->fresh()->status);
    }

    public function test_admin_expired_filters_counts_and_actions_respect_rbac_and_own_scope(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $this->makeCustomRole('own_enrollment_manager', [
            'courses.view',
            'enrollments.view',
            'enrollments.revoke',
            'enrollments.restore',
        ], ['data_scope' => 'own']);

        $owner = $this->makeStaff('own_enrollment_manager', ['email' => 'own-enrollment@example.com']);
        $other = $this->makeStaff('own_enrollment_manager', ['email' => 'other-enrollment@example.com']);
        $student = $this->makeStudent('scope-student@example.com');

        $ownActiveCourse = $this->makeCourse('scope-own-active', $owner->id, ['title' => 'Own Active Course']);
        $ownExpiredCourse = $this->makeCourse('scope-own-expired', $owner->id, ['title' => 'Own Expired Course']);
        $ownStaleCourse = $this->makeCourse('scope-own-stale', $owner->id, ['title' => 'Own Stale Course']);
        $ownRevokedCourse = $this->makeCourse('scope-own-revoked', $owner->id, ['title' => 'Own Revoked Course']);
        $otherActiveCourse = $this->makeCourse('scope-other-active', $other->id, ['title' => 'Other Active Course']);
        $otherExpiredCourse = $this->makeCourse('scope-other-expired', $other->id, ['title' => 'Other Expired Course']);
        $legacyExpiredCourse = $this->makeCourse('scope-legacy-expired', null, ['title' => 'Legacy Expired Course']);

        $ownActive = $this->enroll($student, $ownActiveCourse, ['expires_at' => now()->addDay()]);
        $ownExpired = $this->enroll($student, $ownExpiredCourse, [
            'status' => Enrollment::STATUS_EXPIRED,
            'expires_at' => now()->subDay(),
        ]);
        $ownStale = $this->enroll($student, $ownStaleCourse, [
            'expires_at' => now()->subMinute(),
        ]);
        $ownRevoked = $this->enroll($student, $ownRevokedCourse, [
            'status' => Enrollment::STATUS_REVOKED,
            'expires_at' => null,
        ]);
        $otherActive = $this->enroll($student, $otherActiveCourse, ['expires_at' => now()->addDay()]);
        $otherExpired = $this->enroll($student, $otherExpiredCourse, [
            'status' => Enrollment::STATUS_EXPIRED,
            'expires_at' => now()->subDay(),
        ]);
        $legacyExpired = $this->enroll($student, $legacyExpiredCourse, [
            'status' => Enrollment::STATUS_EXPIRED,
            'expires_at' => now()->subDay(),
        ]);

        $this->adminSession($owner)
            ->get(route('admin.enrollments'))
            ->assertOk()
            ->assertViewHas('enrollments', fn ($enrollments) => $enrollments->total() === 4)
            ->assertViewHas('stats', function ($stats) {
                return $stats['active'] === 1
                    && $stats['expired'] === 2
                    && $stats['revoked'] === 1;
            })
            ->assertSee('Expired Enrollments')
            ->assertSee('Own Active Course')
            ->assertDontSee('Other Active Course')
            ->assertDontSee('Legacy Expired Course');

        $this->adminSession($owner)
            ->get(route('admin.enrollments', ['status' => 'expired']))
            ->assertOk()
            ->assertViewHas('status', 'expired')
            ->assertViewHas('enrollments', fn ($enrollments) => $enrollments->total() === 2)
            ->assertSee('Expired')
            ->assertDontSee('Other Active Course')
            ->assertDontSee('Legacy Expired Course');

        $this->adminSession($owner)
            ->get(route('admin.enrollments', ['status' => 'active']))
            ->assertOk()
            ->assertViewHas('enrollments', fn ($enrollments) => $enrollments->total() === 1);

        $this->adminSession($owner)
            ->post(route('admin.enrollments.revoke', $otherActive))
            ->assertForbidden();
        $this->assertSame(Enrollment::STATUS_ACTIVE, $otherActive->fresh()->status);

        $this->adminSession($owner)
            ->post(route('admin.enrollments.restore', $legacyExpired))
            ->assertForbidden();
        $this->assertSame(Enrollment::STATUS_EXPIRED, $legacyExpired->fresh()->status);

        $this->adminSession($owner)
            ->post(route('admin.enrollments.revoke', $ownExpired))
            ->assertRedirect()
            ->assertSessionHas('warning');
        $this->assertSame(Enrollment::STATUS_EXPIRED, $ownExpired->fresh()->status);

        $this->adminSession($owner)
            ->post(route('admin.enrollments.restore', $ownExpired))
            ->assertRedirect()
            ->assertSessionHas('success');
        $this->assertSame(Enrollment::STATUS_ACTIVE, $ownExpired->fresh()->status);
        $this->assertNull($ownExpired->fresh()->expires_at);

        $this->assertSame(Enrollment::STATUS_ACTIVE, $ownActive->fresh()->status);
        $this->assertSame(Enrollment::STATUS_REVOKED, $ownRevoked->fresh()->status);
        $this->assertSame(Enrollment::STATUS_ACTIVE, $otherActive->fresh()->status);
        $this->assertSame(Enrollment::STATUS_EXPIRED, $legacyExpired->fresh()->status);

        $super = $this->makeSuperAdmin(['email' => 'super-enrollment@example.com']);
        $this->adminSession($super)
            ->get(route('admin.enrollments'))
            ->assertOk()
            ->assertViewHas('enrollments', fn ($enrollments) => $enrollments->total() === 7)
            ->assertViewHas('stats', function ($stats) {
                return $stats['active'] === 3
                    && $stats['expired'] === 3
                    && $stats['revoked'] === 1;
            })
            ->assertSee('Own Active Course')
            ->assertSee('Other Active Course')
            ->assertSee('Legacy Expired Course');
    }
}
