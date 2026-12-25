<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class RbacMigrationTest extends TestCase
{
    protected string $targetMigration = '2026_12_24_000001_upgrade_rbac_roles_and_permissions.php';

    protected function setUp(): void
    {
        parent::setUp();

        foreach ($this->baseMigrationFiles() as $file) {
            $migration = require $file;
            $migration->up();
        }
    }

    protected function baseMigrationFiles(): array
    {
        $files = glob(database_path('migrations/*.php'));
        sort($files);

        return array_values(array_filter($files, function ($file) {
            return basename($file) !== $this->targetMigration;
        }));
    }

    protected function runTargetMigration(string $direction): void
    {
        $migration = require database_path('migrations/' . $this->targetMigration);
        $migration->{$direction}();
    }

    protected function insertUser(string $email, string $role, ?array $permissions, bool $isActive = true): int
    {
        return (int) DB::table('users')->insertGetId([
            'name' => ucfirst(explode('@', $email)[0]),
            'email' => $email,
            'password' => 'hashed',
            'role' => $role,
            'permissions' => $permissions === null ? null : json_encode($permissions),
            'is_active' => $isActive ? 1 : 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    protected function readUser(int $id): object
    {
        return DB::table('users')->where('id', $id)->first();
    }

    protected function decode(?string $value): ?array
    {
        if ($value === null) {
            return null;
        }

        return json_decode($value, true);
    }

    protected function rolePermissions(string $roleKey): array
    {
        $raw = DB::table('roles')->where('key', $roleKey)->value('permissions');

        return $this->decode($raw) ?? [];
    }

    public function test_migration_preserves_legacy_access_and_seeds_roles(): void
    {
        $adminId = $this->insertUser('legacy-admin@example.com', 'admin', ['courses', 'blogs']);
        $instructorId = $this->insertUser('instructor@example.com', 'instructor', ['courses', 'enrollments']);
        $instructorNoPerms = $this->insertUser('instructor-bare@example.com', 'instructor', []);
        $instructorUnknown = $this->insertUser('instructor-unknown@example.com', 'instructor', ['nonsense']);
        $staffId = $this->insertUser('staff@example.com', 'staff', ['students', 'library']);
        $staffWildcard = $this->insertUser('staff-star@example.com', 'staff', ['*']);
        $studentId = $this->insertUser('student@example.com', 'student', ['something']);

        $this->runTargetMigration('up');

        // Roles table seeded with the four system roles and granular permissions.
        $this->assertSame(
            ['admin', 'instructor', 'staff', 'super_admin'],
            DB::table('roles')->orderBy('key')->pluck('key')->all()
        );
        $this->assertSame(4, DB::table('roles')->where('is_system', true)->count());
        $this->assertContains('courses.view', $this->rolePermissions('instructor'));
        $this->assertContains('library.delete', $this->rolePermissions('staff'));
        $this->assertContains('roles.delete', $this->rolePermissions('admin'));

        // New columns exist on users and content tables.
        foreach (['permission_denies', 'data_scope', 'last_login_at'] as $column) {
            $this->assertTrue(Schema::hasColumn('users', $column), "users.$column missing");
        }
        foreach (['courses', 'mock_tests', 'blogs', 'elibrary_resources', 'lecture_videos'] as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'created_by'), "$table.created_by missing");
        }

        // Existing admin becomes super_admin with no overrides.
        $admin = $this->readUser($adminId);
        $this->assertSame('super_admin', $admin->role);
        $this->assertSame([], $this->decode($admin->permissions));
        $this->assertSame([], $this->decode($admin->permission_denies));

        // Instructor kept exactly courses + enrollments; tests are denied.
        $instructor = $this->readUser($instructorId);
        $this->assertSame('instructor', $instructor->role);
        $this->assertSame([], $this->decode($instructor->permissions));
        $denies = $this->decode($instructor->permission_denies);
        foreach (['tests.view', 'tests.create', 'tests.edit', 'tests.delete'] as $denied) {
            $this->assertContains($denied, $denies);
        }
        foreach (['courses.view', 'enrollments.revoke'] as $kept) {
            $this->assertNotContains($kept, $denies);
        }

        // Empty legacy permissions meant no sections: all role defaults denied.
        $bare = $this->readUser($instructorNoPerms);
        $this->assertSame([], $this->decode($bare->permissions));
        $this->assertCount(count($this->rolePermissions('instructor')), $this->decode($bare->permission_denies));

        // Unknown legacy keys grant nothing.
        $unknown = $this->readUser($instructorUnknown);
        $this->assertSame([], $this->decode($unknown->permissions));
        $this->assertCount(count($this->rolePermissions('instructor')), $this->decode($unknown->permission_denies));

        // Staff with students + library only keeps those and loses enrollments.
        $staff = $this->readUser($staffId);
        $this->assertSame([], $this->decode($staff->permissions));
        $staffDenies = $this->decode($staff->permission_denies);
        $this->assertEqualsCanonicalizing([
            'enrollments.view', 'enrollments.create', 'enrollments.revoke', 'enrollments.restore',
        ], $staffDenies);

        // Wildcard staff keeps every catalog permission as grants over the role.
        $star = $this->readUser($staffWildcard);
        $this->assertSame([], $this->decode($star->permission_denies));
        $grants = $this->decode($star->permissions);
        $this->assertContains('roles.delete', $grants);
        $this->assertContains('settings.edit', $grants);
        $this->assertNotContains('students.view', $grants);

        // Non-staff accounts are untouched.
        $student = $this->readUser($studentId);
        $this->assertSame('student', $student->role);
        $this->assertSame(['something'], $this->decode($student->permissions));
        $this->assertNull($student->permission_denies);
        $this->assertNull($student->data_scope);
    }

    public function test_migration_down_reconstructs_legacy_sections_and_drops_schema(): void
    {
        $adminId = $this->insertUser('legacy-admin@example.com', 'admin', ['courses']);
        $instructorId = $this->insertUser('instructor@example.com', 'instructor', ['courses', 'enrollments']);
        $staffId = $this->insertUser('staff@example.com', 'staff', ['students', 'library']);
        $staffStarId = $this->insertUser('staff-star@example.com', 'staff', ['*']);
        $studentId = $this->insertUser('student@example.com', 'student', []);

        $this->runTargetMigration('up');
        $this->runTargetMigration('down');

        // super_admin reverted to admin; admin resolves back to all legacy sections.
        $admin = $this->readUser($adminId);
        $this->assertSame('admin', $admin->role);
        $this->assertEqualsCanonicalizing([
            'cms', 'courses', 'tests', 'library', 'blogs', 'students', 'enrollments', 'settings', 'staff',
        ], $this->decode($admin->permissions));

        // Section arrays reconstructed from effective permissions.
        $instructor = $this->readUser($instructorId);
        $this->assertEqualsCanonicalizing(['courses', 'enrollments'], $this->decode($instructor->permissions));

        $staff = $this->readUser($staffId);
        $this->assertEqualsCanonicalizing(['students', 'library'], $this->decode($staff->permissions));

        $staffStar = $this->readUser($staffStarId);
        $this->assertEqualsCanonicalizing([
            'cms', 'courses', 'tests', 'library', 'blogs', 'students', 'enrollments', 'settings', 'staff',
        ], $this->decode($staffStar->permissions));

        $student = $this->readUser($studentId);
        $this->assertSame([], $this->decode($student->permissions));

        // Schema reverted.
        $this->assertFalse(Schema::hasTable('roles'));
        foreach (['permission_denies', 'data_scope', 'last_login_at'] as $column) {
            $this->assertFalse(Schema::hasColumn('users', $column), "users.$column still exists");
        }
        foreach (['courses', 'mock_tests', 'blogs', 'elibrary_resources', 'lecture_videos'] as $table) {
            $this->assertFalse(Schema::hasColumn($table, 'created_by'), "$table.created_by still exists");
        }
    }

    public function test_only_one_active_primary_admin_is_promoted_and_inactive_admins_stay_admin(): void
    {
        $firstActiveId = $this->insertUser('primary-admin@example.com', 'admin', ['courses']);
        $secondActiveId = $this->insertUser('secondary-admin@example.com', 'admin', ['blogs']);
        $inactiveId = $this->insertUser('disabled-admin@example.com', 'admin', ['courses'], false);
        $staffId = $this->insertUser('staff@example.com', 'staff', ['students']);
        $studentId = $this->insertUser('student@example.com', 'student', ['courses']);

        $this->runTargetMigration('up');

        $first = $this->readUser($firstActiveId);
        $this->assertSame('super_admin', $first->role);
        $this->assertSame([], $this->decode($first->permissions));
        $this->assertSame([], $this->decode($first->permission_denies));

        // Other active admins keep full Admin Studio access as system admins,
        // without protected Super Admin authority.
        foreach ([$secondActiveId, $inactiveId] as $id) {
            $admin = $this->readUser($id);
            $this->assertSame('admin', $admin->role);
            $this->assertSame([], $this->decode($admin->permissions));
            $this->assertSame([], $this->decode($admin->permission_denies));
        }

        $this->assertSame('staff', $this->readUser($staffId)->role);
        $this->assertSame('student', $this->readUser($studentId)->role);
        $this->assertSame(1, DB::table('users')->where('role', 'super_admin')->count());
    }

    public function test_inactive_legacy_admin_is_not_promoted_when_no_active_super_admin_exists(): void
    {
        $inactiveId = $this->insertUser('disabled-admin@example.com', 'admin', ['courses'], false);

        $this->runTargetMigration('up');

        $inactive = $this->readUser($inactiveId);
        $this->assertSame('admin', $inactive->role);
        $this->assertSame([], $this->decode($inactive->permissions));
        $this->assertSame([], $this->decode($inactive->permission_denies));
        $this->assertSame(0, DB::table('users')->where('role', 'super_admin')->count());
    }

    public function test_rerunning_migration_is_idempotent_and_preserves_custom_roles_and_overrides(): void
    {
        $primaryAdminId = $this->insertUser('primary-admin@example.com', 'admin', ['courses']);
        $instructorId = $this->insertUser('instructor@example.com', 'instructor', ['courses']);

        $this->runTargetMigration('up');

        $instructorAfterFirst = $this->readUser($instructorId);
        $grantsAfterFirst = $this->decode($instructorAfterFirst->permissions);
        $deniesAfterFirst = $this->decode($instructorAfterFirst->permission_denies);

        DB::table('roles')->insert([
            'key' => 'custom_editor',
            'name' => 'Custom Editor',
            'description' => 'Created after RBAC rollout',
            'permissions' => json_encode(['blogs.view']),
            'data_scope' => 'own',
            'is_system' => false,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $customUserId = (int) DB::table('users')->insertGetId([
            'name' => 'Custom User',
            'email' => 'custom@example.com',
            'password' => 'hashed',
            'role' => 'custom_editor',
            'permissions' => json_encode(['library.view']),
            'permission_denies' => json_encode([]),
            'data_scope' => 'own',
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Simulate a partially seeded roles table before the retry.
        DB::table('roles')->where('key', 'staff')->delete();

        $this->runTargetMigration('up');

        $this->assertSame(
            ['admin', 'custom_editor', 'instructor', 'staff', 'super_admin'],
            DB::table('roles')->orderBy('key')->pluck('key')->all()
        );
        $this->assertSame('super_admin', $this->readUser($primaryAdminId)->role);
        $this->assertSame(1, DB::table('users')->where('role', 'super_admin')->count());

        $instructorAfterRerun = $this->readUser($instructorId);
        $this->assertSame($grantsAfterFirst, $this->decode($instructorAfterRerun->permissions));
        $this->assertSame($deniesAfterFirst, $this->decode($instructorAfterRerun->permission_denies));
        $this->assertNotContains('courses.view', $this->decode($instructorAfterRerun->permission_denies));

        $customUser = $this->readUser($customUserId);
        $this->assertSame('custom_editor', $customUser->role);
        $this->assertSame(['library.view'], $this->decode($customUser->permissions));
        $this->assertSame([], $this->decode($customUser->permission_denies));
        $this->assertSame('own', $customUser->data_scope);
        $this->assertDatabaseHas('roles', ['key' => 'custom_editor', 'is_active' => 1]);
    }
}
