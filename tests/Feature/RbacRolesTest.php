<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\RbacTestHelpers;
use Tests\TestCase;

class RbacRolesTest extends TestCase
{
    use RefreshDatabase;
    use RbacTestHelpers;

    public function test_roles_page_renders_generated_matrix_and_staff_counts(): void
    {
        $super = $this->makeSuperAdmin();
        $this->makeCustomRole('content_editor', ['cms.view', 'blogs.view']);
        $this->makeStaff('content_editor', ['name' => 'Editor Person']);

        $response = $this->adminSession($super)->get(route('admin.roles'));

        $response->assertOk();
        $response->assertSee('Roles &amp; Permissions', false);
        $response->assertSee('Generated Permission Matrix');
        $response->assertSee('Content editor');
        $response->assertSee('Website CMS');
        $response->assertSee('Roles &amp; Permissions', false);
        $response->assertSee('Add Role');
    }

    public function test_super_admin_can_create_custom_role_with_granular_permissions(): void
    {
        $super = $this->makeSuperAdmin();

        $response = $this->adminSession($super)->post(route('admin.roles.store'), [
            'name' => 'Content Editor',
            'key' => 'content_editor',
            'description' => 'Manages CMS and blog content.',
            'data_scope' => 'own',
            'is_active' => '1',
            'permissions' => ['cms.view', 'cms.edit', 'blogs', 'bogus.permission'],
        ]);

        $response->assertRedirect(route('admin.roles'));
        $response->assertSessionHas('success');

        $role = Role::where('key', 'content_editor')->first();
        $this->assertNotNull($role);
        $this->assertSame('Content Editor', $role->name);
        $this->assertSame('own', $role->data_scope);
        $this->assertFalse($role->is_system);
        $this->assertTrue($role->is_active);

        $permissions = $role->permissions;
        $this->assertContains('cms.view', $permissions);
        $this->assertContains('cms.edit', $permissions);
        $this->assertContains('blogs.view', $permissions);
        $this->assertContains('blogs.create', $permissions);
        $this->assertContains('blogs.edit', $permissions);
        $this->assertContains('blogs.delete', $permissions);
        $this->assertNotContains('bogus.permission', $permissions);
    }

    public function test_role_key_is_generated_when_left_empty_and_reserved_keys_rejected(): void
    {
        $super = $this->makeSuperAdmin();

        $this->adminSession($super)->post(route('admin.roles.store'), [
            'name' => 'Library Team',
            'permissions' => ['library.view'],
        ])->assertRedirect(route('admin.roles'));

        $this->assertDatabaseHas('roles', ['key' => 'library_team', 'name' => 'Library Team']);

        $this->adminSession($super)->post(route('admin.roles.store'), [
            'name' => 'Sneaky Admin',
            'key' => 'admin',
        ])->assertSessionHasErrors('key');

        $this->assertSame(1, Role::where('key', 'admin')->count());
    }

    public function test_custom_role_can_be_updated_and_changes_persist(): void
    {
        $super = $this->makeSuperAdmin();
        $role = $this->makeCustomRole('content_editor', ['cms.view']);

        $response = $this->adminSession($super)->put(route('admin.roles.update', $role), [
            'name' => 'Senior Content Editor',
            'description' => 'Updated description',
            'data_scope' => 'own',
            'is_active' => '1',
            'permissions' => ['students.view', 'students'],
        ]);

        $response->assertRedirect(route('admin.roles'));
        $response->assertSessionHas('success');

        $role->refresh();
        $this->assertSame('Senior Content Editor', $role->name);
        $this->assertSame('Updated description', $role->description);
        $this->assertSame('own', $role->data_scope);
        $this->assertSame(['students.view'], $role->permissions);

        // Deactivate through update.
        $this->adminSession($super)->put(route('admin.roles.update', $role), [
            'name' => 'Senior Content Editor',
            'data_scope' => 'own',
            'permissions' => ['students.view'],
            'is_active' => '0',
        ])->assertRedirect(route('admin.roles'));

        $this->assertFalse($role->fresh()->is_active);
    }

    public function test_system_roles_cannot_be_modified_toggled_or_deleted(): void
    {
        $super = $this->makeSuperAdmin();
        $adminRole = Role::where('key', 'admin')->firstOrFail();

        $this->adminSession($super)->put(route('admin.roles.update', $adminRole), [
            'name' => 'Hacked Admin',
            'permissions' => ['students.view'],
        ])->assertSessionHas('error');

        $this->assertSame('Administrator', $adminRole->fresh()->name);
        $this->assertTrue($adminRole->fresh()->is_active);

        $this->adminSession($super)->post(route('admin.roles.toggle', $adminRole))
            ->assertSessionHas('error');
        $this->assertTrue($adminRole->fresh()->is_active);

        $this->adminSession($super)->delete(route('admin.roles.destroy', $adminRole))
            ->assertSessionHas('error');
        $this->assertNotNull(Role::where('key', 'admin')->first());
    }

    public function test_role_can_be_duplicated_with_same_permissions_and_scope(): void
    {
        $super = $this->makeSuperAdmin();
        $role = $this->makeCustomRole('content_editor', ['cms.view', 'cms.edit'], ['data_scope' => 'own']);

        $response = $this->adminSession($super)->post(route('admin.roles.duplicate', $role), [
            'name' => 'Content Editor Copy',
            'key' => 'content_editor_copy',
        ]);

        $response->assertRedirect(route('admin.roles'));
        $response->assertSessionHas('success');

        $copy = Role::where('key', 'content_editor_copy')->first();
        $this->assertNotNull($copy);
        $this->assertSame('Content Editor Copy', $copy->name);
        $this->assertSame(['cms.view', 'cms.edit'], $copy->permissions);
        $this->assertSame('own', $copy->data_scope);
        $this->assertFalse($copy->is_system);
        $this->assertTrue($copy->is_active);
    }

    public function test_role_toggle_controls_assignment_and_cannot_assign_inactive_role(): void
    {
        $super = $this->makeSuperAdmin();
        $role = $this->makeCustomRole('support_agent', ['students.view']);

        $this->adminSession($super)->post(route('admin.roles.toggle', $role))
            ->assertSessionHas('success');
        $this->assertFalse($role->fresh()->is_active);

        $this->adminSession($super)->post(route('admin.staff.store'), [
            'name' => 'Blocked Agent',
            'email' => 'blocked-agent@example.com',
            'role' => 'support_agent',
            'password' => 'secret-pass',
        ])->assertSessionHas('error');

        $this->assertDatabaseMissing('users', ['email' => 'blocked-agent@example.com']);

        $this->adminSession($super)->post(route('admin.roles.toggle', $role))
            ->assertSessionHas('success');
        $this->assertTrue($role->fresh()->is_active);

        $this->adminSession($super)->post(route('admin.staff.store'), [
            'name' => 'Allowed Agent',
            'email' => 'allowed-agent@example.com',
            'role' => 'support_agent',
            'password' => 'secret-pass',
        ])->assertSessionHas('success');

        $this->assertDatabaseHas('users', [
            'email' => 'allowed-agent@example.com',
            'role' => 'support_agent',
        ]);
    }

    public function test_assigned_custom_role_requires_safe_reassignment_before_deletion(): void
    {
        $super = $this->makeSuperAdmin();
        $role = $this->makeCustomRole('support_agent', ['students.view']);
        $agent = $this->makeStaff('support_agent');

        $this->adminSession($super)->delete(route('admin.roles.destroy', $role))
            ->assertSessionHasErrors('reassign_role');

        $this->assertNotNull(Role::where('key', 'support_agent')->first());
        $this->assertSame('support_agent', $agent->fresh()->role);

        // Reassigning to an inactive role must be rejected.
        $inactive = $this->makeCustomRole('inactive_alt', ['students.view'], ['is_active' => false]);
        $this->adminSession($super)->delete(route('admin.roles.destroy', $role), [
            'reassign_role' => 'inactive_alt',
        ])->assertSessionHas('error');
        $this->assertNotNull(Role::where('key', 'support_agent')->first());
        $this->assertNotNull(Role::where('key', 'inactive_alt')->first());

        // Reassigning to a valid system role succeeds and removes the custom role.
        $this->adminSession($super)->delete(route('admin.roles.destroy', $role), [
            'reassign_role' => 'staff',
        ])->assertSessionHas('success');

        $this->assertSame('staff', $agent->fresh()->role);
        $this->assertNull(Role::where('key', 'support_agent')->first());
    }

    public function test_unassigned_custom_role_can_be_deleted_directly(): void
    {
        $super = $this->makeSuperAdmin();
        $role = $this->makeCustomRole('temp_role', ['students.view']);

        $this->adminSession($super)->delete(route('admin.roles.destroy', $role))
            ->assertSessionHas('success');

        $this->assertNull(Role::where('key', 'temp_role')->first());
    }

    public function test_inactive_role_retains_configured_permissions_for_edit_while_runtime_grants_none(): void
    {
        $super = $this->makeSuperAdmin();
        $role = $this->makeCustomRole('support_agent', ['students.view', 'library.view'], ['is_active' => false]);

        $response = $this->adminSession($super)->get(route('admin.roles'));
        $response->assertOk();

        $definitions = $response->viewData('definitions');
        $this->assertFalse($definitions['support_agent']['is_active']);
        $this->assertEqualsCanonicalizing(['students.view', 'library.view'], $definitions['support_agent']['permissions']);
        $totalPermissions = count(app(\App\Services\PermissionService::class)->allPermissions());
        $response->assertSee('2 of ' . $totalPermissions . ' perms');

        $rbac = app(\App\Services\PermissionService::class);
        $rbac->flushCache();
        $this->assertSame([], $rbac->rolePermissions('support_agent'));

        $this->adminSession($super)->put(route('admin.roles.update', $role), [
            'name' => 'Support Agent',
            'description' => 'Inactive role edited safely',
            'data_scope' => 'own',
            'permissions' => ['students.view', 'library.view'],
            'is_active' => '0',
        ])->assertRedirect(route('admin.roles'))->assertSessionHas('success');

        $role->refresh();
        $this->assertFalse($role->is_active);
        $this->assertEqualsCanonicalizing(['students.view', 'library.view'], $role->permissions);
        $this->assertSame('Inactive role edited safely', $role->description);
    }

    public function test_delegated_non_super_admin_cannot_self_manage_role_or_assign_super_admin(): void
    {
        $all = app(\App\Services\PermissionService::class)->permissionKeys();
        $ownRole = $this->makeCustomRole('delegated_admin', $all, ['data_scope' => 'all']);
        $actor = $this->makeStaff('delegated_admin');

        // Even a non-super account with every permission cannot mint Super Admins.
        $this->adminSession($actor)->post(route('admin.staff.store'), [
            'name' => 'Forged Super',
            'email' => 'forged-super@example.com',
            'role' => 'super_admin',
            'password' => 'secret-pass',
        ])->assertSessionHas('error');
        $this->assertDatabaseMissing('users', ['email' => 'forged-super@example.com']);

        // Indirect escalation through role deletion reassignment is blocked too.
        $managed = $this->makeCustomRole('managed_role', ['courses.view']);
        $member = $this->makeStaff('managed_role');

        $this->adminSession($actor)->delete(route('admin.roles.destroy', $managed), [
            'reassign_role' => 'super_admin',
        ])->assertSessionHas('error');
        $this->assertNotNull($managed->fresh());
        $this->assertSame('managed_role', $member->fresh()->role);

        // The actor cannot edit, deactivate, or delete the role attached to their own account.
        $this->adminSession($actor)->put(route('admin.roles.update', $ownRole), [
            'name' => 'Hijacked Role',
            'permissions' => ['courses.view'],
        ])->assertSessionHas('error');
        $this->assertSame('Delegated admin', $ownRole->fresh()->name);
        $this->assertContains('roles.delete', (array) $ownRole->fresh()->permissions);

        $this->adminSession($actor)->post(route('admin.roles.toggle', $ownRole))
            ->assertSessionHas('error');
        $this->assertTrue((bool) $ownRole->fresh()->is_active);

        $this->adminSession($actor)->delete(route('admin.roles.destroy', $ownRole))
            ->assertSessionHas('error');
        $this->assertNotNull($ownRole->fresh());
    }
}
