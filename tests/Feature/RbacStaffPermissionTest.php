<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Services\PermissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\RbacTestHelpers;
use Tests\TestCase;

class RbacStaffPermissionTest extends TestCase
{
    use RefreshDatabase;
    use RbacTestHelpers;

    public function test_staff_access_page_renders_matrix_summaries_and_filters(): void
    {
        $super = $this->makeSuperAdmin();
        $this->makeCustomRole('support_agent', ['students.view', 'library.view']);
        $this->makeStaff('support_agent', ['name' => 'Support Person']);

        $response = $this->adminSession($super)->get(route('admin.staff'));

        $response->assertOk();
        $response->assertSee('Staff Access');
        $response->assertSee('Support Person');
        $response->assertSee('Support agent');
        $response->assertSee('Add Staff');
        $response->assertSee('Roles &amp; Permissions', false);

        $filtered = $this->adminSession($super)->get(route('admin.staff', ['search' => 'Support Person']));
        $filtered->assertOk();
        $filtered->assertSee('Support Person');
    }

    public function test_add_staff_modal_defaults_to_non_privileged_role(): void
    {
        $super = $this->makeSuperAdmin();

        $html = $this->adminSession($super)->get(route('admin.staff'))->assertOk()->getContent();

        $start = (int) strpos($html, 'id="addStaffModal"');
        $end = strpos($html, 'id="editStaff', $start);
        $modal = substr($html, $start, $end === false ? null : $end - $start);

        $this->assertMatchesRegularExpression('/<option value="staff"\s+selected/', $modal);
        $this->assertDoesNotMatchRegularExpression('/<option value="super_admin"\s+selected/', $modal);
    }

    public function test_super_admin_can_create_staff_with_role_and_individual_overrides(): void
    {
        $super = $this->makeSuperAdmin();
        $role = $this->makeCustomRole('content_editor', ['students.view', 'courses.view']);

        $response = $this->adminSession($super)->post(route('admin.staff.store'), [
            'name' => 'Editor One',
            'email' => 'editor.one@example.com',
            'role' => 'content_editor',
            'password' => 'secret-pass',
            'data_scope' => 'own',
            'is_active' => '1',
            'overrides' => [
                'courses.create' => 'grant',
                'students.view' => 'deny',
            ],
        ]);

        $response->assertSessionHas('success');

        $staff = User::where('email', 'editor.one@example.com')->first();
        $this->assertNotNull($staff);
        $this->assertSame('content_editor', $staff->role);
        $this->assertSame('own', $staff->data_scope);
        $this->assertTrue($staff->is_active);
        $this->assertContains('courses.create', $staff->permissions);
        $this->assertContains('students.view', $staff->permission_denies);

        $rbac = app(PermissionService::class);
        $effective = $rbac->effectivePermissions($staff);
        $this->assertContains('courses.view', $effective);
        $this->assertContains('courses.create', $effective);
        $this->assertNotContains('students.view', $effective);
    }

    public function test_legacy_and_override_inputs_apply_deny_precedence(): void
    {
        $super = $this->makeSuperAdmin();
        $this->makeCustomRole('content_editor', ['students.view', 'courses.view']);

        $this->adminSession($super)->post(route('admin.staff.store'), [
            'name' => 'Editor Two',
            'email' => 'editor.two@example.com',
            'role' => 'content_editor',
            'password' => 'secret-pass',
            'permissions' => ['students.view', 'blogs.view'],
            'permission_denies' => ['students.view'],
        ])->assertSessionHas('success');

        $staff = User::where('email', 'editor.two@example.com')->first();
        $this->assertSame(['blogs.view'], $staff->permissions);
        $this->assertSame(['students.view'], $staff->permission_denies);

        $rbac = app(PermissionService::class);
        $effective = $rbac->effectivePermissions($staff);
        $this->assertContains('blogs.view', $effective);
        $this->assertContains('courses.view', $effective);
        $this->assertNotContains('students.view', $effective);
    }

    public function test_staff_update_can_grant_deny_and_reset_overrides(): void
    {
        $super = $this->makeSuperAdmin();
        $this->makeCustomRole('content_editor', ['students.view', 'courses.view']);
        $staff = $this->makeStaff('content_editor', [
            'data_scope' => 'own',
            'permissions' => ['blogs.view'],
            'permission_denies' => ['courses.view'],
        ]);

        // Update only profile fields: overrides and data scope must be preserved.
        $this->adminSession($super)->put(route('admin.staff.update', $staff), [
            'name' => 'Renamed Editor',
            'email' => $staff->email,
            'role' => 'content_editor',
            'is_active' => '1',
        ])->assertSessionHas('success');

        $staff->refresh();
        $this->assertSame('Renamed Editor', $staff->name);
        $this->assertSame('own', $staff->data_scope);
        $this->assertSame(['blogs.view'], $staff->permissions);
        $this->assertSame(['courses.view'], $staff->permission_denies);

        // Grant additional + switch deny.
        $this->adminSession($super)->put(route('admin.staff.update', $staff), [
            'name' => 'Renamed Editor',
            'email' => $staff->email,
            'role' => 'content_editor',
            'data_scope' => 'own',
            'is_active' => '1',
            'overrides' => [
                'courses.create' => 'grant',
                'students.view' => 'deny',
            ],
        ])->assertSessionHas('success');

        $staff->refresh();
        $this->assertSame(['courses.create'], $staff->permissions);
        $this->assertSame(['students.view'], $staff->permission_denies);

        // Reset overrides (all inherit).
        $this->adminSession($super)->put(route('admin.staff.update', $staff), [
            'name' => 'Renamed Editor',
            'email' => $staff->email,
            'role' => 'content_editor',
            'data_scope' => 'own',
            'is_active' => '1',
            'overrides' => [
                'courses.create' => 'inherit',
                'students.view' => 'inherit',
            ],
        ])->assertSessionHas('success');

        $staff->refresh();
        $this->assertSame([], $staff->permissions);
        $this->assertSame([], $staff->permission_denies);

        $effective = app(PermissionService::class)->effectivePermissions($staff);
        $this->assertContains('students.view', $effective);
        $this->assertContains('courses.view', $effective);
    }

    public function test_individual_grant_allows_access_and_individual_deny_blocks_role_permission(): void
    {
        $this->makeCustomRole('viewer_role', []);
        $staff = $this->makeStaff('viewer_role');

        $this->adminSession($staff)->get(route('admin.students'))
            ->assertRedirect(route('admin.dashboard'));

        $staff->permissions = ['students.view'];
        $staff->save();

        $this->adminSession($staff)->get(route('admin.students'))->assertOk();

        // Role grants students.view but an individual deny overrides it.
        $this->makeCustomRole('student_team', ['students.view']);
        $denied = $this->makeStaff('student_team', ['permission_denies' => ['students.view']]);

        $this->adminSession($denied)->get(route('admin.students'))
            ->assertRedirect(route('admin.dashboard'));

        // Super Admin cannot be denied by an individual override.
        $super = $this->makeSuperAdmin(['permission_denies' => ['students.view', 'roles.delete']]);
        $this->adminSession($super)->get(route('admin.students'))->assertOk();
        $rbac = app(PermissionService::class);
        $this->assertTrue($rbac->can($super, 'roles.delete'));
    }

    public function test_staff_destroy_removes_account_and_guards_self(): void
    {
        $super = $this->makeSuperAdmin();
        $staff = $this->makeStaff('staff');

        $this->adminSession($super)->delete(route('admin.staff.destroy', $super))
            ->assertSessionHas('error');
        $this->assertNotNull($super->fresh());

        $this->adminSession($super)->delete(route('admin.staff.destroy', $staff))
            ->assertSessionHas('success');
        $this->assertNull($staff->fresh());
    }
}
