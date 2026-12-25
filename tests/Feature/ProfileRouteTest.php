<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\RbacTestHelpers;
use Tests\TestCase;

class ProfileRouteTest extends TestCase
{
    use RefreshDatabase;
    use RbacTestHelpers;

    protected function makeStudent(string $email): User
    {
        return User::factory()->create([
            'name' => 'Profile Student',
            'email' => $email,
            'role' => 'student',
            'is_active' => true,
            'email_verified_at' => now(),
            'password' => 'StudentPass123!',
        ]);
    }

    public function test_guests_follow_the_normal_login_redirect_and_never_see_the_legacy_profile(): void
    {
        $this->get(route('profile'))->assertRedirect(route('login'));
        $this->post(route('profile'))->assertRedirect(route('login'));
        $this->assertStringNotContainsString('Ahmed Khan', (string) $this->get(route('profile'))->getContent());
        $this->assertGuest();
    }

    public function test_authenticated_student_is_redirected_to_the_real_settings_page(): void
    {
        $student = $this->makeStudent('profile-student@example.com');

        $this->actingAs($student)
            ->get(route('profile'))
            ->assertRedirect(route('student.settings'));

        $this->actingAs($student)
            ->followingRedirects()
            ->get(route('profile'))
            ->assertOk()
            ->assertSee($student->name)
            ->assertSee($student->email)
            ->assertDontSee('Ahmed Khan');
    }

    public function test_authenticated_admin_and_super_admin_are_redirected_to_admin_dashboard(): void
    {
        $admin = $this->makeStaff('admin', ['email' => 'profile-admin@example.com']);
        $superAdmin = $this->makeSuperAdmin(['email' => 'profile-super-admin@example.com']);

        $this->actingAs($admin)
            ->get(route('profile'))
            ->assertRedirect(route('admin.dashboard'));

        $this->actingAs($superAdmin)
            ->get(route('profile'))
            ->assertRedirect(route('admin.dashboard'));
    }

    public function test_admin_studio_session_is_redirected_safely_to_admin_dashboard(): void
    {
        $admin = $this->makeStaff('admin', ['email' => 'profile-admin-session@example.com']);

        $this->adminSession($admin)
            ->get(route('profile'))
            ->assertRedirect(route('admin.dashboard'));
    }
}
