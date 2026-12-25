<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseReview;
use App\Models\Role;
use App\Models\User;
use App\Services\PermissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RbacTestHelpers;
use Tests\TestCase;

class RbacPermissionServiceTest extends TestCase
{
    use RefreshDatabase;
    use RbacTestHelpers;

    protected function service(): PermissionService
    {
        return app(PermissionService::class);
    }

    public function test_system_roles_are_seeded_and_super_admin_has_everything(): void
    {
        $keys = Role::query()->pluck('key')->all();

        $this->assertContains('super_admin', $keys);
        $this->assertContains('admin', $keys);
        $this->assertContains('instructor', $keys);
        $this->assertContains('staff', $keys);

        $rbac = $this->service();
        $super = $this->makeSuperAdmin();

        $this->assertTrue($rbac->isSuperAdmin($super));
        $this->assertSame($rbac->permissionKeys(), $rbac->effectivePermissions($super));
        $this->assertTrue($rbac->can($super, 'roles.delete'));
        $this->assertSame('all', $rbac->dataScope($super));
    }

    public function test_legacy_section_and_wildcard_permissions_expand_and_unknowns_are_discarded(): void
    {
        $rbac = $this->service();

        $courses = $rbac->expand(['courses']);
        $this->assertContains('courses.view', $courses);
        $this->assertContains('courses.approve', $courses);
        $this->assertNotContains('tests.view', $courses);

        $this->assertSame(
            ['blogs.view', 'blogs.create', 'blogs.edit', 'blogs.delete'],
            $rbac->expand(['blogs.*'])
        );

        $this->assertSame($rbac->permissionKeys(), $rbac->expand(['*']));
        $this->assertSame([], $rbac->expand(['does.not.exist', 'courses.fly', '']));
    }

    public function test_effective_permissions_merge_role_grants_and_denies_with_deny_winning(): void
    {
        $this->makeCustomRole('content_editor', [
            'students.view',
            'courses.view',
            'courses.edit',
        ]);

        $user = $this->makeStaff('content_editor', [
            'permissions' => ['courses.create', 'students.view', 'blogs.view'],
            'permission_denies' => ['students.view', 'courses.edit'],
        ]);

        $rbac = $this->service();
        $effective = $rbac->effectivePermissions($user->fresh());

        $this->assertContains('courses.view', $effective);
        $this->assertContains('courses.create', $effective);
        $this->assertContains('blogs.view', $effective);
        $this->assertNotContains('students.view', $effective);
        $this->assertNotContains('courses.edit', $effective);

        $map = $rbac->effectivePermissionMap($user->fresh());
        $this->assertTrue($map['courses.view']['role']);
        $this->assertFalse($map['courses.view']['grant']);
        $this->assertTrue($map['courses.view']['effective']);

        $this->assertTrue($map['courses.create']['grant']);
        $this->assertFalse($map['courses.create']['role']);
        $this->assertTrue($map['courses.create']['effective']);

        $this->assertTrue($map['students.view']['grant']);
        $this->assertTrue($map['students.view']['deny']);
        $this->assertFalse($map['students.view']['effective']);
        $this->assertTrue($map['courses.edit']['role']);
        $this->assertTrue($map['courses.edit']['deny']);
        $this->assertFalse($map['courses.edit']['effective']);
    }

    public function test_inactive_custom_role_grants_nothing_while_system_role_stays_active(): void
    {
        $role = $this->makeCustomRole('dormant_role', ['students.view'], ['is_active' => false]);
        $user = $this->makeStaff('dormant_role');

        $rbac = $this->service();
        $this->assertFalse($rbac->isRoleActive($role));
        $this->assertFalse($rbac->isActiveStaff($user));
        $this->assertSame([], $rbac->rolePermissions('dormant_role'));
        $this->assertSame([], $rbac->effectivePermissions($user));

        $staff = $this->makeStaff('staff');
        $this->assertTrue($rbac->isActiveStaff($staff));
        $this->assertContains('students.view', $rbac->effectivePermissions($staff));
    }

    public function test_own_data_scope_filters_queries_and_record_access_and_reserved_scopes_fail_closed(): void
    {
        $this->makeCustomRole('own_editor', ['courses.view', 'courses.edit'], ['data_scope' => 'own']);
        $owner = $this->makeStaff('own_editor');
        $other = $this->makeStaff('own_editor');

        $ownCourse = $this->makeCourse('own-course', $owner->id);
        $otherCourse = $this->makeCourse('other-course', $other->id);

        $rbac = $this->service();

        $visible = $rbac->scopeQuery(Course::query(), $owner)->pluck('slug')->all();
        $this->assertSame(['own-course'], $visible);

        $this->assertTrue($rbac->canAccessRecord($ownCourse, $owner));
        $this->assertFalse($rbac->canAccessRecord($otherCourse, $owner));
        $this->assertFalse($rbac->canAccessRecord($ownCourse, null));

        $review = CourseReview::create([
            'course_id' => $otherCourse->id,
            'name' => 'Student',
            'rating' => 5,
            'comment' => 'Nice',
            'status' => 'approved',
        ]);
        $this->assertFalse($rbac->canAccessCourseRecord($review, $owner));

        $review->course_id = $ownCourse->id;
        $review->save();
        $this->assertTrue($rbac->canAccessCourseRecord($review->fresh(), $owner));

        $reserved = $this->makeStaff('own_editor', ['data_scope' => 'assigned']);
        $this->assertSame([], $rbac->scopeQuery(Course::query(), $reserved)->pluck('slug')->all());
        $this->assertFalse($rbac->canAccessRecord($ownCourse, $reserved));
    }

    public function test_role_and_user_data_scope_resolution_order(): void
    {
        $this->makeCustomRole('own_role', ['students.view'], ['data_scope' => 'own']);

        $byRole = $this->makeStaff('own_role');
        $withOverride = $this->makeStaff('own_role', ['data_scope' => 'all']);
        $withLegacyScope = $this->makeStaff('own_role', ['data_scope' => 'restricted']);

        $rbac = $this->service();

        $this->assertSame('own', $rbac->dataScope($byRole));
        $this->assertFalse($rbac->hasFullDataScope($byRole));
        $this->assertSame('all', $rbac->dataScope($withOverride));
        $this->assertTrue($rbac->hasFullDataScope($withOverride));
        $this->assertSame('restricted', $rbac->dataScope($withLegacyScope));
        $this->assertFalse($rbac->hasFullDataScope($withLegacyScope));
    }

    public function test_permission_catalog_is_generated_from_config_modules(): void
    {
        $rbac = $this->service();

        $modules = $rbac->modules();
        $keys = $rbac->permissionKeys();
        $catalog = $rbac->catalog();

        foreach ($modules as $moduleKey => $module) {
            foreach (array_keys($module['actions'] ?? []) as $action) {
                $permission = $moduleKey . '.' . $action;
                $this->assertContains($permission, $keys);
                $this->assertArrayHasKey($permission, $catalog);
            }
        }

        foreach (['view', 'create', 'edit', 'delete', 'approve', 'revoke', 'restore'] as $column) {
            $this->assertArrayHasKey($column, $rbac->actionColumns());
        }

        // Adding a definition through config must flow through without code changes.
        config(['staff.modules.custom_module' => [
            'label' => 'Custom Module',
            'description' => 'Temporary test module',
            'actions' => ['view' => 'View custom', 'edit' => 'Edit custom'],
        ]]);

        $this->assertContains('custom_module.view', $rbac->permissionKeys());
        $this->assertContains('custom_module.edit', $rbac->expand(['custom_module']));
        $this->assertTrue($rbac->can($this->makeSuperAdmin(), 'custom_module.edit'));

        // Keep the test DB clean for any later assertions.
        config(['staff.modules' => array_diff_key($modules, ['custom_module' => true])]);
    }
}
