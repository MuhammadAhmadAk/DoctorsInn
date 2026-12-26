<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_sent_to_login_from_student_portal(): void
    {
        $location = $this->get('/student/dashboard')->assertRedirect()->headers->get('Location');

        $this->assertStringStartsWith(route('login'), $location);
    }

    public function test_guest_cannot_download_library_resource(): void
    {
        $this->get(route('e-library.download', 'any-book'))
            ->assertRedirect(route('login', ['redirect' => route('e-library.download', 'any-book')]));
    }

    public function test_guest_cannot_take_or_submit_tests(): void
    {
        $this->get(route('test.take', 'mdcat-1'))->assertRedirect();
        $this->assertStringContainsString('/login', $this->get(route('test.take', 'mdcat-1'))->headers->get('Location'));

        $this->post(route('test.submit', 'mdcat-1'))->assertRedirect();
    }

    public function test_student_without_enrollment_cannot_open_classroom(): void
    {
        $student = User::factory()->create(['role' => 'student']);
        $course = Course::create(['slug' => 'paid-course', 'title' => 'Paid Course', 'price' => 'Rs. 5,000', 'is_active' => true]);

        $response = $this->actingAs($student)->get(route('student.classroom', $course->slug));

        $this->assertNotEquals(200, $response->getStatusCode());
    }

    public function test_admin_panel_requires_staff_session(): void
    {
        $this->get('/admin/dashboard')->assertRedirect(route('admin.login'));
    }

    public function test_student_account_cannot_sign_into_admin_panel(): void
    {
        User::factory()->create([
            'email' => 'student@example.com',
            'role' => 'student',
            'password' => Hash::make('secret-pass'),
        ]);

        $this->post('/admin/login', ['email' => 'student@example.com', 'password' => 'secret-pass']);

        $this->assertFalse(session()->has('admin_user'));
    }

    public function test_admin_can_sign_in(): void
    {
        User::factory()->create([
            'email' => 'admin@example.com',
            'role' => 'admin',
            'password' => Hash::make('secret-pass'),
        ]);

        $this->post('/admin/login', ['email' => 'admin@example.com', 'password' => 'secret-pass'])
            ->assertRedirect(route('admin.dashboard'));

        $this->assertSame('admin', session('admin_user.role_key'));
    }

    public function test_admin_login_is_throttled(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->post('/admin/login', ['email' => 'nobody@example.com', 'password' => 'wrong']);
        }

        $this->post('/admin/login', ['email' => 'nobody@example.com', 'password' => 'wrong'])
            ->assertStatus(429);
    }

    public function test_admin_login_get_is_public_and_signed_in_staff_are_redirected(): void
    {
        $this->get(route('admin.login'))
            ->assertOk()
            ->assertSee('Admin Login');

        $adminRoute = app('router')->getRoutes()->getByName('admin.login');
        $this->assertContains('web', $adminRoute->gatherMiddleware());
        $this->assertNotContains('admin.auth', $adminRoute->gatherMiddleware());

        $staff = User::factory()->create(['role' => 'staff', 'is_active' => true]);

        $this->withSession(['admin_user' => ['email' => $staff->email, 'role_key' => 'staff']])
            ->get(route('admin.login'))
            ->assertRedirect(route('admin.dashboard'));
    }

    public function test_admin_login_submit_is_public_with_csrf_and_throttle_protection(): void
    {
        $route = app('router')->getRoutes()->getByName('admin.login.submit');
        $middleware = $route->gatherMiddleware();

        $this->assertContains('web', $middleware);
        $this->assertContains('throttle:5,1', $middleware);
        $this->assertNotContains('admin.auth', $middleware);
    }

    public function test_admin_logout_requires_post_and_an_authenticated_admin_session(): void
    {
        $this->get('/admin/logout')->assertStatus(405);

        $this->post('/admin/logout')->assertRedirect(route('admin.login'));
        $this->assertFalse(session()->has('admin_user'));

        $route = app('router')->getRoutes()->getByName('admin.logout');
        $middleware = $route->gatherMiddleware();
        $this->assertContains('web', $middleware);
        $this->assertContains('admin.auth', $middleware);
        $this->assertSame(['POST'], $route->methods());
    }

    public function test_admin_logout_clears_admin_session_without_ending_student_login(): void
    {
        $student = User::factory()->create([
            'email' => 'student.dual@example.com',
            'role' => 'student',
            'password' => Hash::make('student-pass'),
        ]);
        $staff = User::factory()->create([
            'email' => 'staff.dual@example.com',
            'role' => 'staff',
            'is_active' => true,
            'password' => Hash::make('staff-pass'),
        ]);

        $this->post('/login', ['email' => $student->email, 'password' => 'student-pass'])
            ->assertRedirect(route('home'));
        $this->assertTrue(session()->has('user'));

        $this->post('/admin/login', ['email' => $staff->email, 'password' => 'staff-pass'])
            ->assertRedirect(route('admin.dashboard'));
        $this->assertTrue(session()->has('admin_user'));

        $this->post(route('admin.logout'))
            ->assertRedirect(route('admin.login'));

        $this->assertFalse(session()->has('admin_user'));
        $this->assertSame($student->email, session('user.email'));
        $this->assertAuthenticatedAs($student);
        $this->get(route('student.dashboard'))->assertOk();
        $this->get(route('admin.dashboard'))->assertRedirect(route('admin.login'));
    }

    public function test_student_logout_requires_post_and_preserves_admin_session(): void
    {
        $this->get('/logout')->assertStatus(405);

        $student = User::factory()->create([
            'email' => 'student.postlogout@example.com',
            'role' => 'student',
            'password' => Hash::make('student-pass'),
        ]);
        $staff = User::factory()->create([
            'email' => 'staff.postlogout@example.com',
            'role' => 'staff',
            'is_active' => true,
            'password' => Hash::make('staff-pass'),
        ]);

        $this->post('/login', ['email' => $student->email, 'password' => 'student-pass'])
            ->assertRedirect(route('home'));
        $this->post('/admin/login', ['email' => $staff->email, 'password' => 'staff-pass'])
            ->assertRedirect(route('admin.dashboard'));

        $this->post(route('logout'))
            ->assertRedirect(route('home'));

        $this->assertFalse(session()->has('user'));
        $this->assertGuest();
        $this->assertSame($staff->email, session('admin_user.email'));
        $this->get(route('admin.dashboard'))->assertOk();
    }

    public function test_disabled_staff_session_is_revoked(): void
    {
        $staff = User::factory()->create(['role' => 'staff', 'is_active' => false]);

        $this->withSession(['admin_user' => ['email' => $staff->email, 'role_key' => 'staff', 'permissions' => ['students']]])
            ->get('/admin/students')
            ->assertRedirect(route('admin.login'));
    }
}
