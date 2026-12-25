<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Services\PermissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\RbacTestHelpers;
use Tests\TestCase;

class RbacSessionSecurityTest extends TestCase
{
    use RefreshDatabase;
    use RbacTestHelpers;

    public function test_permission_changes_apply_to_active_sessions_immediately(): void
    {
        $role = $this->makeCustomRole('active_editor', ['courses.view']);
        $staff = $this->makeStaff('active_editor');

        $this->adminSession($staff)->get(route('admin.courses'))->assertOk();

        // An individual deny on the live account revokes access without re-login.
        $staff->permission_denies = ['courses.view'];
        $staff->save();
        app(PermissionService::class)->flushCache();

        $this->adminSession($staff)->get(route('admin.courses'))
            ->assertRedirect(route('admin.dashboard'))
            ->assertSessionHas('error');
        $this->assertNotContains('courses.view', session('admin_user.permissions', []));

        // Granting a permission through the role takes effect on the next request.
        $staff->permission_denies = [];
        $staff->save();
        $staff->permissions = ['courses.view'];
        $staff->save();
        app(PermissionService::class)->flushCache();

        $this->adminSession($staff)->get(route('admin.courses'))->assertOk();

        $role->permissions = ['courses.view', 'blogs.view'];
        $role->save();
        app(PermissionService::class)->flushCache();

        $this->adminSession($staff)->get(route('admin.blogs'))->assertOk();
    }

    public function test_role_change_applies_to_active_session_immediately(): void
    {
        $this->makeCustomRole('role_a', ['students.view']);
        $this->makeCustomRole('role_b', ['blogs.view']);
        $staff = $this->makeStaff('role_a');

        $this->adminSession($staff)->get(route('admin.students'))->assertOk();
        $this->adminSession($staff)->get(route('admin.blogs'))->assertRedirect(route('admin.dashboard'));

        $staff->role = 'role_b';
        $staff->save();
        app(PermissionService::class)->flushCache();

        $this->adminSession($staff)->get(route('admin.blogs'))->assertOk();
        $this->adminSession($staff)->get(route('admin.students'))->assertRedirect(route('admin.dashboard'));
        $this->assertSame('role_b', session('admin_user.role_key'));
    }

    public function test_deactivated_or_deleted_accounts_lose_active_sessions(): void
    {
        $this->makeCustomRole('content_editor', ['blogs.view']);

        $deactivated = $this->makeStaff('content_editor');
        $this->adminSession($deactivated)->get(route('admin.blogs'))->assertOk();
        $deactivated->is_active = false;
        $deactivated->save();
        app(PermissionService::class)->flushCache();

        $this->adminSession($deactivated)->get(route('admin.blogs'))
            ->assertRedirect(route('admin.login'))
            ->assertSessionMissing('admin_user');

        $deleted = $this->makeStaff('content_editor');
        $this->adminSession($deleted)->get(route('admin.blogs'))->assertOk();
        $deleted->delete();
        app(PermissionService::class)->flushCache();

        $this->adminSession($deleted)->get(route('admin.blogs'))
            ->assertRedirect(route('admin.login'))
            ->assertSessionMissing('admin_user');
    }

    public function test_inactive_custom_role_revokes_sessions_and_blocks_login(): void
    {
        $role = $this->makeCustomRole('temp_role', ['courses.view']);
        $staff = $this->makeStaff('temp_role', ['password' => Hash::make('secret-pass')]);

        $this->adminSession($staff)->get(route('admin.courses'))->assertOk();

        $role->is_active = false;
        $role->save();
        app(PermissionService::class)->flushCache();

        $this->adminSession($staff)->get(route('admin.courses'))
            ->assertRedirect(route('admin.login'))
            ->assertSessionMissing('admin_user');

        $this->flushSession();
        $this->post(route('admin.login.submit'), [
            'email' => $staff->email,
            'password' => 'secret-pass',
        ])->assertSessionHas('error')->assertSessionMissing('admin_user');
    }

    public function test_invalid_session_email_redirects_to_login(): void
    {
        $response = $this->withSession([
            'admin_user' => ['email' => 'ghost@example.com', 'role_key' => 'admin'],
        ])->get(route('admin.dashboard'));

        $response->assertRedirect(route('admin.login'));
        $this->assertNull(session('admin_user'));
    }

    public function test_super_admin_cannot_self_demote_deactivate_or_delete(): void
    {
        $super = $this->makeSuperAdmin();

        $this->adminSession($super)->put(route('admin.staff.update', $super), [
            'name' => $super->name,
            'email' => $super->email,
            'role' => 'admin',
        ])->assertSessionHas('error');
        $this->assertSame('super_admin', $super->fresh()->role);

        $this->adminSession($super)->put(route('admin.staff.update', $super), [
            'name' => $super->name,
            'email' => $super->email,
            'role' => 'super_admin',
            'is_active' => 0,
        ])->assertSessionHas('error');
        $this->assertTrue((bool) $super->fresh()->is_active);

        $this->adminSession($super)->delete(route('admin.staff.destroy', $super))
            ->assertSessionHas('error');
        $this->assertNotNull($super->fresh());
    }

    public function test_last_active_administrator_is_protected_until_another_exists(): void
    {
        $super = $this->makeSuperAdmin();
        $admin = $this->makeStaff('admin');

        $this->adminSession($super)->put(route('admin.staff.update', $admin), [
            'name' => $admin->name,
            'email' => $admin->email,
            'role' => 'staff',
        ])->assertSessionHas('error');
        $this->assertSame('admin', $admin->fresh()->role);

        $this->adminSession($super)->delete(route('admin.staff.destroy', $admin))
            ->assertSessionHas('error');
        $this->assertNotNull($admin->fresh());

        $secondAdmin = $this->makeStaff('admin');

        $this->adminSession($super)->put(route('admin.staff.update', $admin), [
            'name' => $admin->name,
            'email' => $admin->email,
            'role' => 'staff',
        ])->assertSessionHas('success');
        $this->assertSame('staff', $admin->fresh()->role);
        $this->assertNotNull($secondAdmin->fresh());

        $this->adminSession($secondAdmin)->delete(route('admin.staff.destroy', $secondAdmin))
            ->assertSessionHas('error');
        $this->assertNotNull($secondAdmin->fresh());
    }

    public function test_non_super_admin_cannot_manage_super_admin_accounts(): void
    {
        $this->makeCustomRole('people_manager', [
            'staff.view', 'staff.create', 'staff.edit', 'staff.delete',
        ], ['data_scope' => 'all']);

        $actor = $this->makeStaff('people_manager');
        $super = $this->makeSuperAdmin();

        $this->adminSession($actor)->put(route('admin.staff.update', $super), [
            'name' => $super->name,
            'email' => $super->email,
            'role' => 'admin',
        ])->assertSessionHas('error');
        $this->assertSame('super_admin', $super->fresh()->role);

        $this->adminSession($actor)->delete(route('admin.staff.destroy', $super))
            ->assertSessionHas('error');
        $this->assertNotNull($super->fresh());

        $this->adminSession($actor)->post(route('admin.staff.store'), [
            'name' => 'New Super',
            'email' => 'new-super@example.com',
            'role' => 'super_admin',
            'password' => 'secret-pass',
        ])->assertSessionHas('error');
        $this->assertDatabaseMissing('users', ['email' => 'new-super@example.com']);
    }

    public function test_non_super_admin_cannot_escalate_privileges_or_data_scope(): void
    {
        $this->makeCustomRole('people_manager', [
            'staff.view', 'staff.create', 'staff.edit', 'staff.delete',
            'courses.view', 'roles.view', 'roles.create', 'roles.edit', 'roles.delete',
        ], ['data_scope' => 'own']);

        $actor = $this->makeStaff('people_manager');

        // Assigning a role with broader permissions is rejected.
        $this->adminSession($actor)->post(route('admin.staff.store'), [
            'name' => 'Escalated',
            'email' => 'escalated@example.com',
            'role' => 'admin',
            'password' => 'secret-pass',
        ])->assertSessionHas('error');
        $this->assertDatabaseMissing('users', ['email' => 'escalated@example.com']);

        // Granting a permission the actor does not hold is rejected.
        $target = $this->makeStaff('staff');
        $this->adminSession($actor)->put(route('admin.staff.update', $target), [
            'name' => $target->name,
            'email' => $target->email,
            'role' => 'staff',
            'overrides' => ['courses.view' => 'grant'],
        ])->assertSessionHas('error');
        $this->assertSame([], (array) $target->fresh()->permissions);

        // Granting a broader data scope than the actor's own scope is rejected.
        $custom = $this->makeCustomRole('limited_role', ['courses.view'], ['data_scope' => 'own']);
        $this->adminSession($actor)->put(route('admin.staff.update', $target), [
            'name' => $target->name,
            'email' => $target->email,
            'role' => 'limited_role',
            'data_scope' => 'all',
        ])->assertSessionHas('error');
        $this->assertSame('staff', $target->fresh()->role);

        // Role management cannot create, edit, or toggle roles beyond own access.
        $this->adminSession($actor)->post(route('admin.roles.store'), [
            'name' => 'Broad Role',
            'key' => 'broad_role',
            'permissions' => ['blogs.view', 'blogs.edit'],
        ])->assertSessionHas('error');
        $this->assertDatabaseMissing('roles', ['key' => 'broad_role']);

        $broad = $this->makeCustomRole('existing_broad', ['blogs.view', 'blogs.edit', 'tests.view']);
        $this->adminSession($actor)->put(route('admin.roles.update', $broad), [
            'name' => 'Existing Broad',
            'permissions' => ['blogs.view'],
        ])->assertSessionHas('error');
        $this->assertContains('tests.view', (array) $broad->fresh()->permissions);

        $broad->is_active = false;
        $broad->save();
        app(PermissionService::class)->flushCache();

        $this->adminSession($actor)->post(route('admin.roles.toggle', $broad))
            ->assertSessionHas('error');
        $this->assertFalse((bool) $broad->fresh()->is_active);

        // The actor cannot edit their own role, permissions, or data scope.
        $this->adminSession($actor)->put(route('admin.staff.update', $actor), [
            'name' => $actor->name,
            'email' => $actor->email,
            'role' => 'admin',
        ])->assertSessionHas('error');
        $this->assertSame('people_manager', $actor->fresh()->role);

        $this->adminSession($actor)->put(route('admin.staff.update', $actor), [
            'name' => $actor->name,
            'email' => $actor->email,
            'role' => 'people_manager',
            'overrides' => ['blogs.view' => 'grant'],
        ])->assertSessionHas('error');
        $this->assertSame([], (array) $actor->fresh()->permissions);

        $this->adminSession($actor)->put(route('admin.staff.update', $actor), [
            'name' => $actor->name,
            'email' => $actor->email,
            'role' => 'people_manager',
            'data_scope' => 'all',
        ])->assertSessionHas('error');
        $this->assertNull($actor->fresh()->data_scope);
    }

    public function test_ordinary_staff_cannot_access_staff_or_role_management_routes(): void
    {
        $staff = $this->makeStaff('staff');

        $this->adminSession($staff)->get(route('admin.staff'))
            ->assertRedirect(route('admin.dashboard'));
        $this->adminSession($staff)->post(route('admin.staff.store'), [
            'name' => 'Nope',
            'email' => 'nope@example.com',
            'role' => 'staff',
            'password' => 'secret-pass',
        ])->assertRedirect(route('admin.dashboard'));
        $this->assertDatabaseMissing('users', ['email' => 'nope@example.com']);

        $this->adminSession($staff)->get(route('admin.roles'))
            ->assertRedirect(route('admin.dashboard'));
        $this->adminSession($staff)->postJson(route('admin.roles.store'), [
            'name' => 'Nope Role',
        ])->assertStatus(403);
        $this->assertDatabaseMissing('roles', ['name' => 'Nope Role']);
    }

    public function test_active_staff_login_sets_session_and_last_activity(): void
    {
        $this->makeCustomRole('login_role', ['students.view']);
        $staff = $this->makeStaff('login_role', ['password' => Hash::make('secret-pass')]);

        $this->post(route('admin.login.submit'), [
            'email' => $staff->email,
            'password' => 'secret-pass',
        ])->assertRedirect(route('admin.dashboard'));

        $this->assertSame($staff->email, session('admin_user.email'));
        $this->assertSame('login_role', session('admin_user.role_key'));
        $this->assertContains('students.view', session('admin_user.permissions', []));
        $this->assertNotNull($staff->fresh()->last_login_at);

        $inactive = $this->makeStaff('login_role', [
            'is_active' => false,
            'password' => Hash::make('secret-pass'),
        ]);
        $this->flushSession();

        $this->post(route('admin.login.submit'), [
            'email' => $inactive->email,
            'password' => 'secret-pass',
        ])->assertSessionHas('error')->assertSessionMissing('admin_user');
    }

    public function test_data_scope_role_reassignment_and_override_reset_apply_to_existing_sessions(): void
    {
        $role = $this->makeCustomRole('scoped_editor', ['courses.view', 'blogs.view'], ['data_scope' => 'all']);
        $staff = $this->makeStaff('scoped_editor');

        $ownCourse = $this->makeCourse('own-course', $staff->id);
        $legacyCourse = $this->makeCourse('legacy-course', null);

        $this->adminSession($staff)->get(route('admin.courses'))
            ->assertOk()
            ->assertViewHas('courses', fn ($courses) => count($courses) === 2);

        // Switching the account to own-scope filters the existing session immediately.
        $staff->data_scope = 'own';
        $staff->save();
        app(PermissionService::class)->flushCache();

        $this->adminSession($staff)->get(route('admin.courses'))
            ->assertOk()
            ->assertViewHas('courses', fn ($courses) => array_keys($courses) === ['own-course']);

        // A deny override blocks an old session and resetting it to inherit restores access.
        $staff->permission_denies = ['courses.view'];
        $staff->save();
        app(PermissionService::class)->flushCache();

        $this->adminSession($staff)->get(route('admin.courses'))
            ->assertRedirect(route('admin.dashboard'))
            ->assertSessionHas('error');

        $super = $this->makeSuperAdmin();
        $this->adminSession($super)->put(route('admin.staff.update', $staff), [
            'name' => $staff->name,
            'email' => $staff->email,
            'role' => 'scoped_editor',
            'data_scope' => 'own',
            'overrides' => ['courses.view' => 'inherit'],
        ])->assertSessionHas('success');
        app(PermissionService::class)->flushCache();

        $this->adminSession($staff)->get(route('admin.courses'))->assertOk();

        // Deleting a custom role with reassignment takes effect on the member's old session.
        $this->adminSession($staff)->get(route('admin.blogs'))->assertOk();

        $this->adminSession($super)->delete(route('admin.roles.destroy', $role), [
            'reassign_role' => 'staff',
        ])->assertSessionHas('success');
        app(PermissionService::class)->flushCache();

        $this->adminSession($staff)->get(route('admin.blogs'))
            ->assertRedirect(route('admin.dashboard'))
            ->assertSessionHas('error');
        $this->assertSame('staff', $staff->fresh()->role);
    }

    public function test_download_and_signed_lecture_handlers_recheck_permissions_without_relogin(): void
    {
        $dir = public_path('uploads/elibrary');
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $filename = 'rbac-session-test-' . uniqid() . '.pdf';
        $absolute = $dir . DIRECTORY_SEPARATOR . $filename;
        file_put_contents($absolute, '%PDF-1.4 test');

        try {
            $this->makeCustomRole('live_library', ['library.view', 'courses.view', 'courses.edit'], ['data_scope' => 'own']);
            $staff = $this->makeStaff('live_library');
            $course = $this->makeCourse('staff-course', $staff->id);
            $resource = $this->makeResource('staff-book', $staff->id, [
                'file_path' => 'uploads/elibrary/' . $filename,
                'file_name' => $filename,
            ]);
            $lecture = $this->makeLecture($course->id, $staff->id, [
                'status' => 'ready',
                'original_path' => 'originals/missing.mp4',
                'hls_path' => null,
            ]);

            $this->adminSession($staff)->get(route('e-library.download', 'staff-book'))->assertOk();
            $this->assertSame(1, $resource->fresh()->downloads);
            $this->adminSession($staff)->get(route('admin.lectures.preview', $lecture))->assertOk();

            // Revoke library access only: the download handler must reject the old session immediately.
            $staff->permission_denies = ['library.view'];
            $staff->save();
            app(PermissionService::class)->flushCache();

            $this->adminSession($staff)->get(route('e-library.download', 'staff-book'))->assertStatus(403);
            $this->assertSame(1, $resource->fresh()->downloads);

            // Reset library access, then revoke course view+edit and verify AJAX + stream handlers.
            $staff->permission_denies = ['courses.view', 'courses.edit'];
            $staff->save();
            app(PermissionService::class)->flushCache();

            $this->adminSession($staff)->getJson(route('admin.lectures.status', $lecture))->assertStatus(403);
            $this->adminSession($staff)->getJson(route('admin.lectures.preview', $lecture))->assertStatus(403);

            $signedUrl = \Illuminate\Support\Facades\URL::temporarySignedRoute(
                'lectures.hls',
                now()->addMinutes(5),
                ['video' => $lecture->id, 'file' => 'missing.m3u8']
            );
            $this->adminSession($staff)->get($signedUrl)->assertStatus(403);
        } finally {
            if (is_file($absolute)) {
                @unlink($absolute);
            }
        }
    }

    public function test_inactive_administrator_can_be_removed_without_blocking_last_admin_guard(): void
    {
        $super = $this->makeSuperAdmin();
        $inactiveAdmin = $this->makeStaff('admin', ['is_active' => false]);

        $this->adminSession($super)->delete(route('admin.staff.destroy', $inactiveAdmin))
            ->assertSessionHas('success');
        $this->assertNull($inactiveAdmin->fresh());
    }

    public function test_role_assignment_and_staff_page_require_expected_permissions(): void
    {
        $this->makeCustomRole('role_admin', [
            'roles.view', 'roles.create', 'roles.edit', 'roles.delete',
            'staff.view',
        ], ['data_scope' => 'all']);

        $actor = $this->makeStaff('role_admin');
        $this->adminSession($actor)->get(route('admin.roles'))->assertOk();
        $this->adminSession($actor)->get(route('admin.staff'))->assertOk();

        // Has staff.view but not staff.create/edit/delete.
        $target = $this->makeStaff('staff');
        $this->adminSession($actor)->post(route('admin.staff.store'), [
            'name' => 'Not Allowed',
            'email' => 'not-allowed@example.com',
            'role' => 'staff',
            'password' => 'secret-pass',
        ])->assertRedirect(route('admin.dashboard'));
        $this->adminSession($actor)->put(route('admin.staff.update', $target), [
            'name' => 'Renamed',
            'email' => $target->email,
            'role' => 'staff',
        ])->assertRedirect(route('admin.dashboard'));
        $this->adminSession($actor)->deleteJson(route('admin.staff.destroy', $target))->assertStatus(403);
        $this->assertDatabaseHas('users', ['id' => $target->id, 'name' => $target->name]);
    }
}
