<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RbacTestHelpers;
use Tests\TestCase;

class AdminPasswordAuthTest extends TestCase
{
    use RefreshDatabase;
    use RbacTestHelpers;

    public function test_super_admin_admin_and_staff_can_log_in_with_email_and_password_without_2fa(): void
    {
        $superAdmin = $this->makeSuperAdmin([
            'email' => 'super.pw@example.com',
            'password' => Hash::make('SuperPass!123'),
        ]);

        $admin = $this->makeStaff('admin', [
            'email' => 'admin.pw@example.com',
            'password' => Hash::make('AdminPass!123'),
        ]);

        $staff = $this->makeStaff('staff', [
            'email' => 'staff.pw@example.com',
            'password' => Hash::make('StaffPass!123'),
        ]);

        foreach ([
            [$superAdmin, 'SuperPass!123'],
            [$admin, 'AdminPass!123'],
            [$staff, 'StaffPass!123'],
        ] as [$user, $password]) {
            $oldSessionId = session()->getId();

            $response = $this->post(route('admin.login.submit'), [
                'email' => $user->email,
                'password' => $password,
            ]);

            $response->assertRedirect(route('admin.dashboard'));
            $this->assertNotSame($oldSessionId, session()->getId());
            $this->assertSame($user->email, session('admin_user.email'));
            $this->assertArrayNotHasKey('two_factor_verified', session('admin_user'));
            $this->assertArrayNotHasKey('two_factor_enrolled', session('admin_user'));
            $this->assertFalse(session()->has('admin_2fa_pending'));
            $this->assertFalse(session()->has('admin_2fa_verified'));

            $this->get(route('admin.dashboard'))
                ->assertOk()
                ->assertDontSee('Security &amp; 2FA', false);

            $this->post(route('admin.logout'))
                ->assertRedirect(route('admin.login'));
            $this->assertFalse(session()->has('admin_user'));
        }
    }

    public function test_incorrect_password_and_inactive_or_deleted_accounts_are_rejected(): void
    {
        $admin = $this->makeSuperAdmin([
            'email' => 'reject.admin@example.com',
            'password' => Hash::make('RightPass!123'),
        ]);

        $this->post(route('admin.login.submit'), [
            'email' => $admin->email,
            'password' => 'WrongPass!123',
        ])->assertRedirect();

        $this->assertFalse(session()->has('admin_user'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.login_failed']);

        $inactive = $this->makeStaff('staff', [
            'email' => 'inactive.staff@example.com',
            'password' => Hash::make('StaffPass!123'),
            'is_active' => false,
        ]);

        $this->post(route('admin.login.submit'), [
            'email' => $inactive->email,
            'password' => 'StaffPass!123',
        ])->assertRedirect();
        $this->assertFalse(session()->has('admin_user'));

        $deleted = $this->makeStaff('staff', [
            'email' => 'deleted.staff@example.com',
            'password' => Hash::make('StaffPass!123'),
            'deleted_at' => now(),
        ]);

        $this->post(route('admin.login.submit'), [
            'email' => $deleted->email,
            'password' => 'StaffPass!123',
        ])->assertRedirect();
        $this->assertFalse(session()->has('admin_user'));
    }

    public function test_admin_login_is_rate_limited(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->post(route('admin.login.submit'), [
                'email' => 'throttle.test@example.com',
                'password' => 'wrong',
            ])->assertRedirect();
        }

        $this->post(route('admin.login.submit'), [
            'email' => 'throttle.test@example.com',
            'password' => 'wrong',
        ])->assertStatus(429);
    }

    public function test_rbac_permissions_and_obsolete_2fa_routes_are_removed(): void
    {
        $staff = $this->makeStaff('staff', [
            'email' => 'rbac.staff@example.com',
            'password' => Hash::make('StaffPass!123'),
            'permissions' => ['courses.view'],
            'permission_denies' => ['courses.create'],
            'data_scope' => 'own',
        ]);

        $this->post(route('admin.login.submit'), [
            'email' => $staff->email,
            'password' => 'StaffPass!123',
        ])->assertRedirect(route('admin.dashboard'));

        $this->get('/admin/courses')->assertOk();
        $this->getJson('/admin/courses/create')->assertForbidden();

        foreach ([
            '/admin/two-factor/challenge',
            '/admin/two-factor/setup',
            '/admin/account/security',
        ] as $removedPath) {
            $this->get($removedPath)->assertNotFound();
        }

        $this->assertFalse(Schema::hasTable('admin_two_factor_credentials'));
        $this->assertSame(0, AuditLog::where('action', 'like', 'admin.2fa.%')->count());
    }
}
