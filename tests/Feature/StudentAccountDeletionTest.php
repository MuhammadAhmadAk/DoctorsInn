<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureStudentAccountActive;
use App\Mail\PaymentConfirmationMail;
use App\Models\Commission;
use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\Course;
use App\Models\CourseReview;
use App\Models\Enrollment;
use App\Models\LectureProgress;
use App\Models\LectureVideo;
use App\Models\Notification;
use App\Models\Order;
use App\Models\SalesAgent;
use App\Models\SalesPayout;
use App\Models\TestAttempt;
use App\Models\User;
use App\Services\CommissionService;
use App\Services\CouponService;
use App\Services\LectureStreamService;
use App\Services\PaymentConfirmationMailer;
use App\Services\PaymentService;
use App\Services\StudentAccountDeletionService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Socialite\Facades\Socialite;
use Mockery;
use Tests\Concerns\RbacTestHelpers;
use Tests\TestCase;

class StudentAccountDeletionTest extends TestCase
{
    use RefreshDatabase;
    use RbacTestHelpers;

    protected const PASSWORD = 'StudentPass123!';

    /** @var array<int, string> */
    protected array $tempFiles = [];

    /** @var array<int, string> */
    protected array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }

        foreach (array_reverse($this->tempDirs) as $dir) {
            if (is_dir($dir)) {
                @rmdir($dir);
            }
        }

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
            'google_id' => 'google-' . Str::lower(Str::random(8)),
            'avatar' => 'student/img/icons/avatar.png',
            'email_verified_at' => now(),
            'password' => Hash::make(self::PASSWORD),
        ], $overrides));
    }

    protected function makeTempPublicFile(string $relative): string
    {
        $path = public_path($relative);
        $dir = dirname($path);

        if (! is_dir($dir)) {
            File::ensureDirectoryExists($dir);
            $this->tempDirs[] = $dir;
        }

        file_put_contents($path, 'temporary-test-file');
        $this->tempFiles[] = $path;

        return $path;
    }

    protected function makeOrder(User $student, Course $course, array $overrides = []): Order
    {
        $amount = array_key_exists('amount', $overrides) ? (int) $overrides['amount'] : 800000;
        $discount = array_key_exists('discount_amount', $overrides) ? (int) $overrides['discount_amount'] : 200000;

        return Order::create(array_merge([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'reference' => 'ORD-' . strtoupper(Str::random(10)),
            'amount' => $amount,
            'original_amount' => $amount + $discount,
            'discount_amount' => $discount,
            'currency' => 'PKR',
            'status' => Order::STATUS_PENDING,
            'gateway' => 'safepay',
            'gateway_tracker' => 'trk_' . Str::lower(Str::random(10)),
            'payer_name' => $student->name,
            'payer_email' => $student->email,
            'payer_phone' => $student->phone,
        ], $overrides));
    }

    protected function makeAgentAndCoupon(string $code = 'DEL20'): array
    {
        $agentUser = $this->makeStaff('sales_agent', [
            'name' => 'Agent One',
            'email' => 'agent-' . strtolower($code) . '@example.com',
            'phone' => '03009998888',
            'password' => Hash::make('AgentPass123!'),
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

    protected function deleteAs(User $student, array $payload = [])
    {
        return $this->actingAs($student)->delete(route('student.account.destroy'), array_merge([
            'password' => self::PASSWORD,
            'confirm_deletion' => '1',
        ], $payload));
    }

    protected function mockGoogleUser(string $id, string $email, string $name): void
    {
        $googleUser = Mockery::mock();
        $googleUser->shouldReceive('getId')->andReturn($id);
        $googleUser->shouldReceive('getEmail')->andReturn($email);
        $googleUser->shouldReceive('getName')->andReturn($name);
        $googleUser->shouldReceive('getAvatar')->andReturn(null);

        $driver = Mockery::mock();
        $driver->shouldReceive('user')->andReturn($googleUser);

        Socialite::shouldReceive('driver')->with('google')->andReturn($driver);
    }

    public function test_settings_links_to_deletion_confirmation_and_delete_is_not_a_get_route(): void
    {
        $student = $this->makeStudent('settings-link@example.com');
        $course = $this->makeCourse('settings-delete-course');

        Enrollment::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'status' => Enrollment::STATUS_ACTIVE,
            'source' => 'manual',
            'enrolled_at' => now(),
        ]);

        $this->actingAs($student)
            ->get(route('student.settings'))
            ->assertOk()
            ->assertSee('Danger Zone')
            ->assertSee('Review Account Deletion')
            ->assertSee(route('student.account.confirm'));

        $confirmRoute = app('router')->getRoutes()->getByName('student.account.confirm');
        $this->assertSame(['GET', 'HEAD'], $confirmRoute->methods());
        $this->assertContains('auth', $confirmRoute->gatherMiddleware());

        $destroyRoute = app('router')->getRoutes()->getByName('student.account.destroy');
        $this->assertSame(['DELETE'], $destroyRoute->methods());
        $middleware = $destroyRoute->gatherMiddleware();
        $this->assertContains('web', $middleware);
        $this->assertContains('auth', $middleware);
        $this->assertContains('student.active', $middleware);

        $this->actingAs($student)
            ->get(route('student.account.confirm'))
            ->assertOk()
            ->assertSee('Delete Student Account')
            ->assertSee('What happens when you delete your account')
            ->assertSee('Retained for financial and sales records')
            ->assertSee('All active course access is revoked immediately')
            ->assertSee('Delete My Student Account')
            ->assertSee('name="_token"', false)
            ->assertSee('name="_method" value="DELETE"', false);

        $this->actingAs($student)->get('/student/account')->assertStatus(405);
    }

    public function test_guest_and_non_student_accounts_cannot_access_deletion_flows(): void
    {
        $student = $this->makeStudent('guest-delete@example.com');
        $admin = $this->makeSuperAdmin(['email' => 'admin-delete@example.com']);

        $this->get(route('student.account.confirm'))->assertRedirect(route('login'));
        $this->delete(route('student.account.destroy'), [
            'password' => self::PASSWORD,
            'confirm_deletion' => '1',
        ])->assertRedirect(route('login'));

        $this->assertNull($student->fresh()->deleted_at);
        $this->assertTrue($student->fresh()->is_active);

        $this->actingAs($admin)->get(route('student.account.confirm'))->assertForbidden();
        $this->actingAs($admin)->delete(route('student.account.destroy'), [
            'password' => 'whatever',
            'confirm_deletion' => '1',
        ])->assertForbidden();

        $admin->refresh();
        $this->assertNull($admin->deleted_at);
        $this->assertTrue($admin->is_active);
        $this->assertSame('super_admin', $admin->role);
    }

    public function test_deletion_requires_current_password_and_explicit_confirmation(): void
    {
        $student = $this->makeStudent('validation-delete@example.com');
        $course = $this->makeCourse('validation-delete-course');
        $enrollment = Enrollment::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'status' => Enrollment::STATUS_ACTIVE,
            'source' => 'manual',
            'enrolled_at' => now(),
        ]);

        $this->from(route('student.account.confirm'))
            ->actingAs($student)
            ->delete(route('student.account.destroy'), [
                'password' => 'WrongPassword123!',
                'confirm_deletion' => '1',
            ])
            ->assertRedirect(route('student.account.confirm'))
            ->assertSessionHasErrors('password');

        $this->assertNull($student->fresh()->deleted_at);
        $this->assertSame(Enrollment::STATUS_ACTIVE, $enrollment->fresh()->status);

        $this->from(route('student.account.confirm'))
            ->actingAs($student)
            ->delete(route('student.account.destroy'), [
                'password' => self::PASSWORD,
            ])
            ->assertRedirect(route('student.account.confirm'))
            ->assertSessionHasErrors('confirm_deletion');

        $this->from(route('student.account.confirm'))
            ->actingAs($student)
            ->delete(route('student.account.destroy'), [
                'confirm_deletion' => '1',
            ])
            ->assertRedirect(route('student.account.confirm'))
            ->assertSessionHasErrors('password');

        $this->assertNotNull($student->fresh());
        $this->assertNull($student->fresh()->deleted_at);
        $this->assertSame(Enrollment::STATUS_ACTIVE, $enrollment->fresh()->status);
        $this->assertAuthenticatedAs($student);
    }

    public function test_successful_deletion_anonymizes_profile_invalidates_session_and_removes_learning_data(): void
    {
        $oldEmail = 'delete-success@example.com';
        $student = $this->makeStudent($oldEmail, [
            'name' => 'Ayesha Khan',
            'phone' => '03001112233',
            'target_exam' => 'nums',
            'google_id' => 'google-delete-success',
            'permissions' => ['students.view'],
            'permission_denies' => ['courses.edit'],
            'data_scope' => 'own',
            'last_login_at' => now()->subHour(),
        ]);

        $avatarRelative = 'uploads/avatars/student-delete-' . Str::lower(Str::random(10)) . '.png';
        $avatarPath = $this->makeTempPublicFile($avatarRelative);
        $student->forceFill(['avatar' => $avatarRelative])->save();

        $admin = $this->makeSuperAdmin(['email' => 'admin-success@example.com']);
        $course = $this->makeCourse('delete-success-course', $admin->id, [
            'title' => 'Deletion Success Course',
            'price' => 'Rs. 10,000',
        ]);
        $otherCourse = $this->makeCourse('delete-success-revoked', $admin->id);
        $expiredCourse = $this->makeCourse('delete-success-expired', $admin->id);

        $activeEnrollment = Enrollment::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'status' => Enrollment::STATUS_ACTIVE,
            'source' => 'safepay',
            'enrolled_at' => now()->subDays(5),
        ]);
        $revokedEnrollment = Enrollment::create([
            'user_id' => $student->id,
            'course_id' => $otherCourse->id,
            'status' => Enrollment::STATUS_REVOKED,
            'source' => 'manual',
            'enrolled_at' => now()->subDays(10),
        ]);
        $expiredActiveEnrollment = Enrollment::create([
            'user_id' => $student->id,
            'course_id' => $expiredCourse->id,
            'status' => Enrollment::STATUS_ACTIVE,
            'source' => 'manual',
            'enrolled_at' => now()->subDays(30),
            'expires_at' => now()->subDay(),
        ]);

        $lecture = $this->makeLecture($course->id, $admin->id, [
            'status' => 'ready',
            'original_path' => 'originals/deletion-test.mp4',
        ]);

        $attempt = TestAttempt::create([
            'user_id' => $student->id,
            'test_slug' => 'mdcat-demo',
            'test_title' => 'MDCAT Demo',
            'test_category_name' => 'MDCAT',
            'total_questions' => 10,
            'correct_count' => 8,
            'incorrect_count' => 1,
            'skipped_count' => 1,
            'score' => 8,
            'total_marks' => 10,
            'percentage' => 80,
            'passed' => true,
            'passing_percentage' => 50,
            'time_spent_seconds' => 600,
        ]);

        $progress = LectureProgress::create([
            'user_id' => $student->id,
            'lecture_video_id' => $lecture->id,
            'course_id' => $course->id,
            'position_seconds' => 120,
            'duration_seconds' => 600,
            'percent' => 20,
            'completed' => false,
            'last_watched_at' => now(),
        ]);

        $notification = Notification::create([
            'user_id' => $student->id,
            'type' => 'course',
            'title' => 'Course access activated',
            'message' => 'You are now enrolled.',
        ]);

        $review = CourseReview::create([
            'course_id' => $course->id,
            'user_id' => $student->id,
            'name' => 'Ayesha Khan',
            'email' => $oldEmail,
            'rating' => 5,
            'comment' => 'Excellent lectures and notes.',
            'status' => 'approved',
        ]);

        if (Schema::hasTable('password_reset_tokens')) {
            DB::table('password_reset_tokens')->insert([
                'email' => $oldEmail,
                'token' => Hash::make('123456'),
                'created_at' => now(),
            ]);
        }

        $cacheKey = 'lecture-access:' . $student->id . ':' . $course->id;
        Cache::put($cacheKey, true, now()->addMinutes(5));
        Cache::put('lecture-access:' . $student->id . ':0', true, now()->addMinutes(5));

        $adminSession = [
            'email' => $admin->email,
            'role_key' => $admin->role,
            'permissions' => [],
        ];

        $response = $this->actingAs($student)
            ->withSession(['admin_user' => $adminSession, 'user' => ['email' => $oldEmail]])
            ->delete(route('student.account.destroy'), [
                'password' => self::PASSWORD,
                'confirm_deletion' => '1',
            ]);

        $response->assertRedirect(route('home'))
            ->assertSessionHas('success');

        $this->assertGuest();
        $this->assertFalse(session()->has('user'));
        $this->assertSame($adminSession, session('admin_user'));
        $this->assertNull(Auth::user());

        $fresh = User::find($student->id);
        $this->assertNotNull($fresh);
        $this->assertSame('Deleted Student', $fresh->name);
        $this->assertNotSame($oldEmail, $fresh->email);
        $this->assertStringStartsWith('deleted+' . $student->id . '-', $fresh->email);
        $this->assertStringEndsWith('@deleted.invalid', $fresh->email);
        $this->assertNull($fresh->google_id);
        $this->assertNull($fresh->phone);
        $this->assertNull($fresh->target_exam);
        $this->assertNull($fresh->avatar);
        $this->assertNull($fresh->email_verified_at);
        $this->assertNull($fresh->permissions);
        $this->assertNull($fresh->permission_denies);
        $this->assertNull($fresh->data_scope);
        $this->assertNull($fresh->remember_token);
        $this->assertNull($fresh->last_login_at);
        $this->assertFalse($fresh->is_active);
        $this->assertNotNull($fresh->deleted_at);
        $this->assertTrue($fresh->isDeletedAccount());
        $this->assertFalse($fresh->isAccountActive());
        $this->assertFalse(Hash::check(self::PASSWORD, $fresh->password));
        $this->assertSame('student', $fresh->role);

        $this->assertFileDoesNotExist($avatarPath);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $oldEmail]);

        $this->assertSame(Enrollment::STATUS_REVOKED, $activeEnrollment->fresh()->status);
        $this->assertSame(Enrollment::STATUS_REVOKED, $expiredActiveEnrollment->fresh()->status);
        $this->assertSame(Enrollment::STATUS_REVOKED, $revokedEnrollment->fresh()->status);
        $this->assertFalse($fresh->hasAccessToCourse($course->id));
        $this->assertFalse($fresh->hasAccessToCourse($expiredCourse->id));

        $this->assertNull(TestAttempt::find($attempt->id));
        $this->assertNull(LectureProgress::find($progress->id));
        $this->assertNull(Notification::find($notification->id));

        $review->refresh();
        $this->assertSame($course->id, $review->course_id);
        $this->assertNull($review->user_id);
        $this->assertSame('Deleted Student', $review->name);
        $this->assertNull($review->email);
        $this->assertSame(5, $review->rating);
        $this->assertSame('Excellent lectures and notes.', $review->comment);
        $this->assertSame('approved', $review->status);

        $this->assertNotNull(Course::find($course->id));
        $this->assertNotNull(LectureVideo::find($lecture->id));
        $this->assertFalse(Cache::has($cacheKey));
        $this->assertFalse(Cache::has('lecture-access:' . $student->id . ':0'));

        $this->assertFalse(app(LectureStreamService::class)->canView($lecture, false, true, $fresh->id));

        // Old credentials can no longer sign in after deletion.
        $this->post(route('login.submit'), [
            'email' => $oldEmail,
            'password' => self::PASSWORD,
        ])->assertSessionHas('error');
        $this->assertGuest();
        $this->assertFalse(session()->has('user'));

        // Password reset against the tombstoned account is refused.
        if (Schema::hasTable('password_reset_tokens')) {
            DB::table('password_reset_tokens')->insert([
                'email' => $fresh->email,
                'token' => Hash::make('654321'),
                'created_at' => now(),
            ]);

            $this->withSession([
                'password_reset_email' => $fresh->email,
                'password_reset_verified' => true,
            ])->post(route('reset-password.submit'), [
                'password' => 'NewPassword123!',
                'password_confirmation' => 'NewPassword123!',
            ])->assertRedirect(route('forgot-password'))
                ->assertSessionHas('error');

            $this->assertDatabaseMissing('password_reset_tokens', ['email' => $fresh->email]);
            $this->assertFalse(Hash::check('NewPassword123!', $fresh->fresh()->password));
        }
    }

    public function test_inactive_student_stale_sessions_are_revoked_and_login_google_and_reset_are_denied(): void
    {
        $inactive = $this->makeStudent('inactive-session@example.com', [
            'is_active' => false,
            'google_id' => 'google-inactive-1',
        ]);

        $adminSession = [
            'email' => 'admin-preserved@example.com',
            'role_key' => 'super_admin',
            'permissions' => [],
        ];

        $this->actingAs($inactive)
            ->withSession([
                'admin_user' => $adminSession,
                'user' => ['email' => $inactive->email],
            ])
            ->get(route('student.dashboard'))
            ->assertRedirect(route('login'))
            ->assertSessionHas('error');

        $this->assertGuest();
        $this->assertFalse(session()->has('user'));
        $this->assertSame($adminSession, session('admin_user'));

        $this->actingAs($inactive)
            ->getJson(route('student.dashboard'))
            ->assertStatus(401)
            ->assertJson(['message' => 'Your student account is no longer active.']);

        $this->post(route('login.submit'), [
            'email' => $inactive->email,
            'password' => self::PASSWORD,
        ])->assertSessionHas('error', 'This student account is inactive or has been deleted and can no longer sign in.');
        $this->assertGuest();

        $this->mockGoogleUser('google-inactive-1', $inactive->email, 'Inactive Student');
        $this->get(route('auth.google.callback'))
            ->assertRedirect(route('login'))
            ->assertSessionHas('error');
        $this->assertGuest();
        $this->assertSame('google-inactive-1', $inactive->fresh()->google_id);
        $this->assertNull($inactive->fresh()->deleted_at);

        $this->post(route('forgot-password.submit'), ['email' => $inactive->email])
            ->assertRedirect(route('verify-code'))
            ->assertSessionHas('success')
            ->assertSessionMissing('dev_code');
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $inactive->email]);
    }

    public function test_paid_order_coupon_agent_commission_and_payout_history_are_preserved(): void
    {
        $admin = $this->makeSuperAdmin(['email' => 'finance-admin@example.com']);
        $student = $this->makeStudent('financial-history@example.com', [
            'name' => 'Ayesha Khan',
            'phone' => '03005556666',
        ]);
        $other = $this->makeStudent('other-student@example.com', [
            'name' => 'Bilal Ahmed',
            'phone' => '03007778888',
        ]);

        [$agent, $coupon] = $this->makeAgentAndCoupon('DEL20');

        $paidCourse = $this->makeCourse('paid-course-history', $admin->id, [
            'title' => 'Paid History Course',
            'price' => 'Rs. 10,000',
        ]);
        $pendingCourse = $this->makeCourse('pending-course-history', $admin->id, [
            'title' => 'Pending History Course',
            'price' => 'Rs. 6,000',
        ]);
        $otherCourse = $this->makeCourse('other-student-course', $admin->id, [
            'title' => 'Other Student Course',
            'price' => 'Rs. 5,000',
        ]);

        $paidAt = now()->subDays(2)->startOfSecond();
        $paidOrder = $this->makeOrder($student, $paidCourse, [
            'reference' => 'ORD-PAID-KEEP01',
            'amount' => 800000,
            'original_amount' => 1000000,
            'discount_amount' => 200000,
            'coupon_id' => $coupon->id,
            'coupon_code' => $coupon->code,
            'sales_agent_id' => $agent->id,
            'status' => Order::STATUS_PAID,
            'gateway_state' => 'TRACKER_ENDED',
            'gateway_tracker' => 'trk_paid_keep_01',
            'payer_name' => 'Ayesha Khan',
            'payer_email' => 'financial-history@example.com',
            'payer_phone' => '03005556666',
            'paid_at' => $paidAt,
        ]);

        $redeemedUsage = CouponUsage::create([
            'coupon_id' => $coupon->id,
            'order_id' => $paidOrder->id,
            'user_id' => $student->id,
            'sales_agent_id' => $agent->id,
            'status' => CouponUsage::STATUS_REDEEMED,
            'original_amount' => 1000000,
            'discount_amount' => 200000,
            'final_amount' => 800000,
            'redeemed_at' => $paidAt,
        ]);

        $commission = app(CommissionService::class)->createForPaidOrder($paidOrder);
        $this->assertNotNull($commission);
        $commission = app(CommissionService::class)->approve($commission, $admin);
        $payout = app(CommissionService::class)->recordPayout(
            $agent,
            [$commission->id],
            '2026-12-25',
            'bank_transfer',
            'BANK-TEST-0001',
            'December settlement',
            $admin
        );
        $commission->refresh();

        $paidEnrollment = Enrollment::create([
            'user_id' => $student->id,
            'course_id' => $paidCourse->id,
            'status' => Enrollment::STATUS_ACTIVE,
            'source' => 'safepay',
            'order_id' => $paidOrder->id,
            'enrolled_at' => $paidAt,
        ]);

        $pendingOrder = $this->makeOrder($student, $pendingCourse, [
            'reference' => 'ORD-PENDING-CANCEL',
            'amount' => 600000,
            'original_amount' => 600000,
            'discount_amount' => 0,
            'status' => Order::STATUS_PENDING,
            'gateway_tracker' => 'trk_pending_cancel_01',
        ]);
        $reservedUsage = CouponUsage::create([
            'coupon_id' => $coupon->id,
            'order_id' => $pendingOrder->id,
            'user_id' => $student->id,
            'sales_agent_id' => $agent->id,
            'status' => CouponUsage::STATUS_RESERVED,
            'original_amount' => 600000,
            'discount_amount' => 0,
            'final_amount' => 600000,
        ]);

        $otherOrder = $this->makeOrder($other, $otherCourse, [
            'reference' => 'ORD-OTHER-KEEP01',
            'amount' => 500000,
            'original_amount' => 500000,
            'discount_amount' => 0,
            'status' => Order::STATUS_PAID,
            'paid_at' => now()->subDay(),
        ]);
        $otherEnrollment = Enrollment::create([
            'user_id' => $other->id,
            'course_id' => $otherCourse->id,
            'status' => Enrollment::STATUS_ACTIVE,
            'source' => 'safepay',
            'order_id' => $otherOrder->id,
            'enrolled_at' => now()->subDay(),
        ]);

        $paidAtString = $paidOrder->paid_at->toDateTimeString();
        $redeemedAtString = $redeemedUsage->redeemed_at->toDateTimeString();
        $paidAtCommission = $commission->paid_at->toDateTimeString();
        $payoutDateString = $payout->payout_date->toDateString();

        $this->deleteAs($student)->assertRedirect(route('home'));

        $paidOrder->refresh();
        $this->assertSame($student->id, $paidOrder->user_id);
        $this->assertSame($paidCourse->id, $paidOrder->course_id);
        $this->assertSame('ORD-PAID-KEEP01', $paidOrder->reference);
        $this->assertSame(800000, $paidOrder->amount);
        $this->assertSame(1000000, $paidOrder->original_amount);
        $this->assertSame(200000, $paidOrder->discount_amount);
        $this->assertSame($coupon->id, $paidOrder->coupon_id);
        $this->assertSame('DEL20', $paidOrder->coupon_code);
        $this->assertSame($agent->id, $paidOrder->sales_agent_id);
        $this->assertSame(Order::STATUS_PAID, $paidOrder->status);
        $this->assertSame('safepay', $paidOrder->gateway);
        $this->assertSame('trk_paid_keep_01', $paidOrder->gateway_tracker);
        $this->assertSame('TRACKER_ENDED', $paidOrder->gateway_state);
        $this->assertSame('Ayesha Khan', $paidOrder->payer_name);
        $this->assertSame('financial-history@example.com', $paidOrder->payer_email);
        $this->assertSame('03005556666', $paidOrder->payer_phone);
        $this->assertSame($paidAtString, $paidOrder->paid_at->toDateTimeString());

        $redeemedUsage->refresh();
        $this->assertSame($coupon->id, $redeemedUsage->coupon_id);
        $this->assertSame($paidOrder->id, $redeemedUsage->order_id);
        $this->assertSame($student->id, $redeemedUsage->user_id);
        $this->assertSame($agent->id, $redeemedUsage->sales_agent_id);
        $this->assertSame(CouponUsage::STATUS_REDEEMED, $redeemedUsage->status);
        $this->assertSame(1000000, $redeemedUsage->original_amount);
        $this->assertSame(200000, $redeemedUsage->discount_amount);
        $this->assertSame(800000, $redeemedUsage->final_amount);
        $this->assertSame($redeemedAtString, $redeemedUsage->redeemed_at->toDateTimeString());

        $commission->refresh();
        $this->assertSame($agent->id, $commission->sales_agent_id);
        $this->assertSame($coupon->id, $commission->coupon_id);
        $this->assertSame($paidOrder->id, $commission->order_id);
        $this->assertSame($student->id, $commission->user_id);
        $this->assertSame('trk_paid_keep_01', $commission->payment_reference);
        $this->assertSame(800000, $commission->basis_amount);
        $this->assertSame(80000, $commission->commission_amount);
        $this->assertSame(Commission::STATUS_PAID, $commission->status);
        $this->assertSame($payout->id, $commission->payout_id);
        $this->assertSame($paidAtCommission, $commission->paid_at->toDateTimeString());

        $payout->refresh();
        $this->assertSame($agent->id, $payout->sales_agent_id);
        $this->assertSame(80000, $payout->amount);
        $this->assertSame('bank_transfer', $payout->method);
        $this->assertSame('BANK-TEST-0001', $payout->transaction_reference);
        $this->assertSame($payoutDateString, $payout->payout_date->toDateString());
        $this->assertSame($admin->id, $payout->recorded_by);
        $this->assertSame('December settlement', $payout->notes);

        $this->assertNotNull($agent->fresh());
        $this->assertNotNull($agent->fresh()->user);
        $this->assertTrue($agent->fresh()->isOperational());
        $this->assertNotNull($coupon->fresh());
        $this->assertSame('DEL20', $coupon->fresh()->code);

        $this->assertSame(Enrollment::STATUS_REVOKED, $paidEnrollment->fresh()->status);

        $pendingOrder->refresh();
        $this->assertSame(Order::STATUS_CANCELLED, $pendingOrder->status);
        $this->assertSame(600000, $pendingOrder->amount);
        $reservedUsage->refresh();
        $this->assertSame(CouponUsage::STATUS_RELEASED, $reservedUsage->status);
        $this->assertNotNull($reservedUsage->released_at);
        $this->assertNull($reservedUsage->redeemed_at);

        $other->refresh();
        $this->assertSame('Bilal Ahmed', $other->name);
        $this->assertSame('other-student@example.com', $other->email);
        $this->assertTrue($other->is_active);
        $this->assertNull($other->deleted_at);
        $this->assertSame(Order::STATUS_PAID, $otherOrder->fresh()->status);
        $this->assertSame(Enrollment::STATUS_ACTIVE, $otherEnrollment->fresh()->status);
        $this->assertTrue($other->hasAccessToCourse($otherCourse->id));

        // Admin receipt access and historical financial visibility remain operational.
        $this->adminSession($admin)
            ->get(route('admin.enrollments.receipt', ['reference' => 'ORD-PAID-KEEP01']))
            ->assertOk()
            ->assertSee('ORD-PAID-KEEP01')
            ->assertSee('Paid History Course')
            ->assertSee('Rs 8,000.00');
    }

    public function test_deleted_account_cannot_start_checkout_and_late_or_repeated_callbacks_do_not_enroll_or_email(): void
    {
        Mail::fake();

        $admin = $this->makeSuperAdmin(['email' => 'callback-admin@example.com']);
        $student = $this->makeStudent('callback-delete@example.com');
        [$agent, $coupon] = $this->makeAgentAndCoupon('CB20');
        $course = $this->makeCourse('callback-course', $admin->id, [
            'title' => 'Callback Course',
            'price' => 'Rs. 10,000',
        ]);
        $secondCourse = $this->makeCourse('late-callback-course', $admin->id, [
            'title' => 'Late Callback Course',
            'price' => 'Rs. 6,000',
        ]);

        $paidOrder = $this->makeOrder($student, $course, [
            'reference' => 'ORD-CB-PAID01',
            'amount' => 800000,
            'original_amount' => 1000000,
            'discount_amount' => 200000,
            'coupon_id' => $coupon->id,
            'coupon_code' => $coupon->code,
            'sales_agent_id' => $agent->id,
            'gateway_tracker' => 'trk_cb_paid_01',
        ]);
        app(CouponService::class)->reserve($coupon, $paidOrder, $student, [
            'original_paisa' => 1000000,
            'discount_paisa' => 200000,
            'final_paisa' => 800000,
        ]);

        $tracker = ['state' => 'TRACKER_ENDED', 'amount' => 800000, 'currency' => 'PKR'];
        $payments = app(PaymentService::class);
        $this->assertTrue($payments->applyTracker($paidOrder, $tracker));
        $this->assertSame(Order::STATUS_PAID, $paidOrder->fresh()->status);
        $this->assertSame(1, Enrollment::where('user_id', $student->id)->where('status', Enrollment::STATUS_ACTIVE)->count());
        $this->assertSame(1, Commission::where('order_id', $paidOrder->id)->count());
        Mail::assertSent(PaymentConfirmationMail::class, 1);

        $latePendingOrder = $this->makeOrder($student, $secondCourse, [
            'reference' => 'ORD-CB-LATE01',
            'amount' => 600000,
            'original_amount' => 600000,
            'discount_amount' => 0,
            'coupon_id' => $coupon->id,
            'coupon_code' => $coupon->code,
            'sales_agent_id' => $agent->id,
            'gateway_tracker' => 'trk_cb_late_01',
        ]);
        app(CouponService::class)->reserve($coupon, $latePendingOrder, $student, [
            'original_paisa' => 600000,
            'discount_paisa' => 0,
            'final_paisa' => 600000,
        ]);

        $this->deleteAs($student)->assertRedirect(route('home'));

        $deletedUser = User::find($student->id);
        $this->assertTrue($deletedUser->isDeletedAccount());
        $this->assertSame(Order::STATUS_CANCELLED, $latePendingOrder->fresh()->status);
        $this->assertSame(CouponUsage::STATUS_RELEASED, $latePendingOrder->fresh()->couponUsage->status);

        // Repeating the paid callback must not recreate access or resend receipts.
        $this->assertTrue($payments->applyTracker($paidOrder->fresh(), $tracker));
        $this->assertSame(Order::STATUS_PAID, $paidOrder->fresh()->status);
        $this->assertSame(1, Enrollment::where('user_id', $student->id)->count());
        $this->assertSame(Enrollment::STATUS_REVOKED, Enrollment::where('user_id', $student->id)->first()->status);
        $this->assertSame(1, Commission::where('order_id', $paidOrder->id)->count());
        Mail::assertSent(PaymentConfirmationMail::class, 1);

        // A late successful Safepay callback for the cancelled order records the
        // payment and commission, but never enrolls or emails a deleted account.
        $secondTracker = ['state' => 'TRACKER_ENDED', 'amount' => 600000, 'currency' => 'PKR'];
        $this->assertTrue($payments->applyTracker($latePendingOrder->fresh(), $secondTracker));
        $lateOrder = $latePendingOrder->fresh();
        $this->assertSame(Order::STATUS_PAID, $lateOrder->status);
        $this->assertFalse(Enrollment::where('user_id', $student->id)->where('course_id', $secondCourse->id)->exists());
        $this->assertSame(1, Commission::where('order_id', $lateOrder->id)->count());
        $this->assertSame(60000, Commission::where('order_id', $lateOrder->id)->first()->commission_amount);
        $mailState = $lateOrder->meta[PaymentConfirmationMailer::META_KEY] ?? [];
        $this->assertSame('skipped', $mailState['status'] ?? null);
        $this->assertSame('Student account deleted', $mailState['reason'] ?? null);
        Mail::assertSent(PaymentConfirmationMail::class, 1);
        $this->assertTrue(User::find($student->id)->isDeletedAccount());

        // Deleted accounts are blocked before any order or Safepay session is created.
        $orderCount = Order::count();
        try {
            $payments->startCheckout($deletedUser, $course, [
                'name' => 'Deleted Student',
                'email' => 'deleted@example.com',
                'phone' => '03000000000',
            ]);
            $this->fail('Deleted account checkout should be rejected.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('no longer active', collect($e->errors())->flatten()->first());
        }
        $this->assertSame($orderCount, Order::count());
    }

    public function test_deleted_student_cannot_use_signed_lecture_or_progress_endpoints(): void
    {
        $admin = $this->makeSuperAdmin(['email' => 'lecture-admin@example.com']);
        $student = $this->makeStudent('lecture-delete@example.com');
        $course = $this->makeCourse('lecture-delete-course', $admin->id, [
            'title' => 'Lecture Access Course',
        ]);
        $lecture = $this->makeLecture($course->id, $admin->id, [
            'status' => 'ready',
            'original_path' => 'originals/not-needed.mp4',
        ]);

        Enrollment::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'status' => Enrollment::STATUS_ACTIVE,
            'source' => 'manual',
            'enrolled_at' => now(),
        ]);

        Cache::put('lecture-access:' . $student->id . ':' . $course->id, true, now()->addMinutes(5));

        $this->deleteAs($student)->assertRedirect(route('home'));
        $deleted = User::find($student->id);

        $signedSource = URL::temporarySignedRoute('lectures.original', now()->addMinutes(10), [
            'video' => $lecture->id,
        ]);

        $this->actingAs($deleted)->get($signedSource)->assertForbidden();

        $this->actingAs($deleted)
            ->getJson(route('student.dashboard'))
            ->assertStatus(401);

        $this->actingAs($deleted)
            ->postJson(route('student.lectures.url', $lecture))
            ->assertStatus(401);

        $this->withoutMiddleware(EnsureStudentAccountActive::class)
            ->actingAs($deleted)
            ->postJson(route('student.lectures.progress', $lecture), [
                'position' => 30,
                'duration' => 300,
            ])
            ->assertForbidden()
            ->assertJson(['saved' => false]);

        $this->assertFalse(Cache::has('lecture-access:' . $student->id . ':' . $course->id));
        $this->assertFalse(app(LectureStreamService::class)->canView($lecture, false, true, $student->id));
        $this->assertSame(0, LectureProgress::where('user_id', $student->id)->count());
    }

    public function test_avatar_cleanup_only_removes_dedicated_local_files_and_handles_unsafe_or_missing_paths(): void
    {
        $service = app(StudentAccountDeletionService::class);
        $sharedPath = public_path('student/img/icons/avatar.png');
        $sharedExisted = is_file($sharedPath);
        $sharedMtime = $sharedExisted ? filemtime($sharedPath) : null;

        $sentinelName = 'sentinel-' . Str::lower(Str::random(10)) . '.txt';
        $sentinelPath = $this->makeTempPublicFile('uploads/' . $sentinelName);

        $cases = [
            'missing' => 'uploads/avatars/missing-' . Str::lower(Str::random(10)) . '.png',
            'shared' => 'student/img/icons/avatar.png',
            'external' => 'https://example.com/avatar.jpg',
            'data-url' => 'data:image/png;base64,AAAA',
            'traversal' => 'uploads/avatars/../' . $sentinelName,
        ];

        $index = 0;
        foreach ($cases as $label => $avatar) {
            $student = $this->makeStudent('cleanup-' . $label . '@example.com', [
                'name' => 'Cleanup ' . $label,
                'avatar' => $avatar,
            ]);

            $result = $service->delete($student);

            $this->assertFalse($result['avatar_file_deleted'], 'Unexpected avatar deletion for case: ' . $label);
            $fresh = User::find($student->id);
            $this->assertNotNull($fresh, 'Account should still close for case: ' . $label);
            $this->assertTrue($fresh->isDeletedAccount());
            $this->assertNull($fresh->avatar);
            $index++;
        }

        $this->assertFileExists($sentinelPath);
        if ($sharedExisted) {
            $this->assertFileExists($sharedPath);
            $this->assertSame($sharedMtime, filemtime($sharedPath));
        }
        $this->assertGreaterThanOrEqual(5, $index);
    }

    public function test_avatar_cleanup_failure_does_not_roll_back_account_closure_or_financial_records(): void
    {
        $student = $this->makeStudent('cleanup-failure@example.com', [
            'avatar' => 'uploads/avatars/failure-' . Str::lower(Str::random(8)) . '.png',
        ]);
        $course = $this->makeCourse('cleanup-failure-course', null, [
            'title' => 'Cleanup Failure Course',
            'price' => 'Rs. 5,000',
        ]);
        $paidOrder = $this->makeOrder($student, $course, [
            'reference' => 'ORD-CLEANUP-FAIL',
            'amount' => 500000,
            'original_amount' => 500000,
            'discount_amount' => 0,
            'status' => Order::STATUS_PAID,
            'paid_at' => now(),
        ]);

        $failingService = new class(app(PaymentService::class)) extends StudentAccountDeletionService {
            protected function deleteAvatarFile(int $userId, ?string $avatar): bool
            {
                return false;
            }
        };
        $this->app->instance(StudentAccountDeletionService::class, $failingService);

        $this->deleteAs($student)->assertRedirect(route('home'));

        $fresh = User::find($student->id);
        $this->assertNotNull($fresh);
        $this->assertTrue($fresh->isDeletedAccount());
        $this->assertFalse($fresh->is_active);
        $this->assertSame(Order::STATUS_PAID, $paidOrder->fresh()->status);
        $this->assertSame(500000, $paidOrder->fresh()->amount);
        $this->assertSame($student->id, $paidOrder->fresh()->user_id);
    }

    public function test_deleting_one_student_is_isolated_from_another_students_records(): void
    {
        $admin = $this->makeSuperAdmin(['email' => 'isolation-admin@example.com']);
        $studentA = $this->makeStudent('isolation-a@example.com', ['name' => 'Student A']);
        $studentB = $this->makeStudent('isolation-b@example.com', ['name' => 'Student B']);

        $course = $this->makeCourse('isolation-course', $admin->id, ['title' => 'Shared Course']);
        $lecture = $this->makeLecture($course->id, $admin->id, ['status' => 'ready']);

        $enrollmentA = Enrollment::create([
            'user_id' => $studentA->id,
            'course_id' => $course->id,
            'status' => Enrollment::STATUS_ACTIVE,
            'source' => 'manual',
            'enrolled_at' => now(),
        ]);
        $enrollmentB = Enrollment::create([
            'user_id' => $studentB->id,
            'course_id' => $course->id,
            'status' => Enrollment::STATUS_ACTIVE,
            'source' => 'manual',
            'enrolled_at' => now(),
        ]);

        $attemptA = TestAttempt::create([
            'user_id' => $studentA->id,
            'test_slug' => 'shared-test',
            'test_title' => 'Shared Test',
            'test_category_name' => 'MDCAT',
        ]);
        $attemptB = TestAttempt::create([
            'user_id' => $studentB->id,
            'test_slug' => 'shared-test',
            'test_title' => 'Shared Test',
            'test_category_name' => 'MDCAT',
        ]);

        $progressA = LectureProgress::create([
            'user_id' => $studentA->id,
            'lecture_video_id' => $lecture->id,
            'course_id' => $course->id,
            'percent' => 10,
        ]);
        $progressB = LectureProgress::create([
            'user_id' => $studentB->id,
            'lecture_video_id' => $lecture->id,
            'course_id' => $course->id,
            'percent' => 75,
            'completed' => true,
        ]);

        $notificationA = Notification::create([
            'user_id' => $studentA->id,
            'type' => 'course',
            'title' => 'A only',
            'message' => 'A only',
        ]);
        $notificationB = Notification::create([
            'user_id' => $studentB->id,
            'type' => 'course',
            'title' => 'B only',
            'message' => 'B only',
        ]);

        $reviewA = CourseReview::create([
            'course_id' => $course->id,
            'user_id' => $studentA->id,
            'name' => 'Student A',
            'email' => 'isolation-a@example.com',
            'rating' => 4,
            'comment' => 'Review A',
            'status' => 'approved',
        ]);
        $reviewB = CourseReview::create([
            'course_id' => $course->id,
            'user_id' => $studentB->id,
            'name' => 'Student B',
            'email' => 'isolation-b@example.com',
            'rating' => 5,
            'comment' => 'Review B',
            'status' => 'approved',
        ]);

        $this->deleteAs($studentA)->assertRedirect(route('home'));

        $freshB = $studentB->fresh();
        $this->assertSame('Student B', $freshB->name);
        $this->assertSame('isolation-b@example.com', $freshB->email);
        $this->assertTrue($freshB->is_active);
        $this->assertNull($freshB->deleted_at);
        $this->assertTrue($freshB->isAccountActive());
        $this->assertSame(Enrollment::STATUS_ACTIVE, $enrollmentB->fresh()->status);
        $this->assertSame(Enrollment::STATUS_REVOKED, $enrollmentA->fresh()->status);
        $this->assertNotNull(TestAttempt::find($attemptB->id));
        $this->assertNull(TestAttempt::find($attemptA->id));
        $this->assertNotNull(LectureProgress::find($progressB->id));
        $this->assertNull(LectureProgress::find($progressA->id));
        $this->assertNotNull(Notification::find($notificationB->id));
        $this->assertNull(Notification::find($notificationA->id));

        $reviewA->refresh();
        $reviewB->refresh();
        $this->assertNull($reviewA->user_id);
        $this->assertSame('Deleted Student', $reviewA->name);
        $this->assertSame($studentB->id, $reviewB->user_id);
        $this->assertSame('Student B', $reviewB->name);
        $this->assertSame('isolation-b@example.com', $reviewB->email);
        $this->assertSame('Review B', $reviewB->comment);

        $this->assertNotNull(Course::find($course->id));
        $this->assertNotNull(LectureVideo::find($lecture->id));
        $this->assertTrue($freshB->hasAccessToCourse($course->id));
        $this->actingAs($freshB)->get(route('student.dashboard'))->assertOk();
    }

    public function test_deletion_service_refuses_non_students_and_already_deleted_accounts(): void
    {
        $service = app(StudentAccountDeletionService::class);
        $admin = $this->makeSuperAdmin(['email' => 'guard-admin@example.com']);
        $student = $this->makeStudent('guard-student@example.com');

        try {
            $service->delete($admin);
            $this->fail('Non-student account deletion should be refused.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Only student accounts', $e->getMessage());
        }
        $this->assertNull($admin->fresh()->deleted_at);

        $service->delete($student);
        $this->assertTrue($student->fresh()->isDeletedAccount());

        try {
            $service->delete($student->fresh());
            $this->fail('Already deleted account deletion should be refused.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('already been deleted', $e->getMessage());
        }
    }
}
