<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\PermissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\RbacTestHelpers;
use Tests\TestCase;

class StaffDeletionEscalationTest extends TestCase
{
    use RefreshDatabase;
    use RbacTestHelpers;

    private function actorSession(User $actor, array $permissions): self
    {
        app(PermissionService::class)->flushCache();

        return $this->withSession([
            'admin_user' => [
                'email' => $actor->email,
                'role_key' => $actor->role,
                'permissions' => $permissions,
                'is_super_admin' => $actor->role === 'super_admin',
            ],
        ]);
    }

    public function test_custom_role_actor_can_delete_lower_privilege_staff_but_not_broader_accounts(): void
    {
        $actorRole = $this->makeCustomRole('staff_manager', [
            'staff.view',
            'staff.delete',
            'students.view',
        ]);
        $this->makeCustomRole('junior_staff', ['students.view']);
        $this->makeCustomRole('senior_manager', [
            'staff.view',
            'staff.delete',
            'students.view',
            'courses.edit',
        ]);

        $actor = $this->makeStaff('staff_manager');
        $junior = $this->makeStaff('junior_staff');
        $broaderRole = $this->makeStaff('senior_manager');
        $broaderGrant = $this->makeStaff('junior_staff', [
            'permissions' => ['courses.edit'],
        ]);

        $sessionPermissions = [
            'staff.view',
            'staff.delete',
            'students.view',
        ];

        $this->actorSession($actor, $sessionPermissions)
            ->delete(route('admin.staff.destroy', $broaderRole))
            ->assertSessionHas('error');
        $this->assertNotNull($broaderRole->fresh());
        $this->assertSame(0, AuditLog::where('action', 'staff.deleted')->count());

        $this->actorSession($actor, $sessionPermissions)
            ->delete(route('admin.staff.destroy', $broaderGrant))
            ->assertSessionHas('error');
        $this->assertNotNull($broaderGrant->fresh());
        $this->assertSame(0, AuditLog::where('action', 'staff.deleted')->count());

        $this->actorSession($actor, $sessionPermissions)
            ->delete(route('admin.staff.destroy', $junior))
            ->assertSessionHas('success');
        $this->assertNull($junior->fresh());

        $audit = AuditLog::where('action', 'staff.deleted')->firstOrFail();
        $this->assertSame($actor->id, (int) $audit->actor_admin_id);
        $this->assertSame('User', $audit->target_type);
        $this->assertSame($junior->id, (int) $audit->target_id);
        $this->assertSame('junior_staff', $audit->before['role']);
        $this->assertSame($junior->email, $audit->metadata['email']);

        $this->assertTrue($actorRole->is_active);
    }

    public function test_actor_without_staff_delete_permission_is_blocked_by_middleware(): void
    {
        $this->makeCustomRole('viewer', ['staff.view']);
        $actor = $this->makeStaff('viewer');
        $target = $this->makeStaff('staff');

        $this->actorSession($actor, ['staff.view'])
            ->delete(route('admin.staff.destroy', $target))
            ->assertRedirect(route('admin.dashboard'))
            ->assertSessionHas('error');

        $this->assertNotNull($target->fresh());
        $this->assertSame(0, AuditLog::where('action', 'staff.deleted')->count());
    }

    public function test_non_super_admin_cannot_delete_super_admin_or_self(): void
    {
        $admin = $this->makeStaff('admin');
        $super = $this->makeSuperAdmin();
        $staff = $this->makeStaff('staff');

        $this->actorSession($admin, ['staff.delete'])
            ->delete(route('admin.staff.destroy', $super))
            ->assertSessionHas('error');
        $this->assertNotNull($super->fresh());
        $this->assertSame(0, AuditLog::where('action', 'staff.deleted')->count());

        $this->actorSession($admin, ['staff.delete'])
            ->delete(route('admin.staff.destroy', $admin))
            ->assertSessionHas('error');
        $this->assertNotNull($admin->fresh());
        $this->assertSame(0, AuditLog::where('action', 'staff.deleted')->count());

        $this->actorSession($admin, ['staff.delete'])
            ->delete(route('admin.staff.destroy', $staff))
            ->assertSessionHas('success');
        $this->assertNull($staff->fresh());
    }

    public function test_super_admin_delete_keeps_super_admin_and_last_administrator_protections(): void
    {
        $super = $this->makeSuperAdmin();
        $secondSuper = $this->makeSuperAdmin();
        $onlyAdmin = $this->makeStaff('admin');
        $staff = $this->makeStaff('staff');

        $this->actorSession($super, ['staff.delete'])
            ->delete(route('admin.staff.destroy', $super))
            ->assertSessionHas('error');
        $this->assertNotNull($super->fresh());

        // Deleting the only active "admin" account is blocked even for a Super Admin.
        $this->actorSession($super, ['staff.delete'])
            ->delete(route('admin.staff.destroy', $onlyAdmin))
            ->assertSessionHas('error');
        $this->assertNotNull($onlyAdmin->fresh());
        $this->assertSame(0, AuditLog::where('action', 'staff.deleted')->count());

        $this->actorSession($super, ['staff.delete'])
            ->delete(route('admin.staff.destroy', $secondSuper))
            ->assertSessionHas('success');
        $this->assertNull($secondSuper->fresh());
        $this->assertSame(1, AuditLog::where('action', 'staff.deleted')->count());

        $this->actorSession($super, ['staff.delete'])
            ->delete(route('admin.staff.destroy', $staff))
            ->assertSessionHas('success');
        $this->assertNull($staff->fresh());
        $this->assertSame(2, AuditLog::where('action', 'staff.deleted')->count());
    }
}
