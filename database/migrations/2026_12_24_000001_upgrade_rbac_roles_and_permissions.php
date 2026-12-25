<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Expand legacy section keys and wildcards into granular permissions using
     * the config catalog so the migration stays aligned with the application.
     */
    protected function expandPermissions(array $permissions): array
    {
        $modules = (array) config('staff.modules', []);
        $all = [];

        foreach ($modules as $moduleKey => $module) {
            foreach (($module['actions'] ?? []) as $action => $_) {
                $all[] = $moduleKey . '.' . $action;
            }
        }

        $result = [];

        foreach ($permissions as $permission) {
            if (! is_string($permission) || $permission === '') {
                continue;
            }

            if ($permission === '*' || $permission === '*.*') {
                return $all;
            }

            if (str_ends_with($permission, '.*')) {
                $module = substr($permission, 0, -2);
                foreach ($modules[$module]['actions'] ?? [] as $action => $_) {
                    $result[] = $module . '.' . $action;
                }
                continue;
            }

            if (isset($modules[$permission])) {
                foreach ($modules[$permission]['actions'] ?? [] as $action => $_) {
                    $result[] = $permission . '.' . $action;
                }
                continue;
            }

            if (in_array($permission, $all, true)) {
                $result[] = $permission;
            }
        }

        return array_values(array_unique($result));
    }

    protected function systemRolePermissions(string $roleKey): array
    {
        $role = config('staff.system_roles.' . $roleKey, []);

        return $this->expandPermissions((array) ($role['permissions'] ?? []));
    }

    public function up(): void
    {
        if (! Schema::hasTable('roles')) {
            Schema::create('roles', function (Blueprint $table) {
                $table->id();
                $table->string('key', 60)->unique();
                $table->string('name', 100);
                $table->text('description')->nullable();
                $table->json('permissions')->nullable();
                $table->string('data_scope', 20)->default('all');
                $table->boolean('is_system')->default(false);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        $now = now();
        foreach ((array) config('staff.system_roles', []) as $key => $definition) {
            $payload = [
                'name' => $definition['name'] ?? ucfirst($key),
                'description' => $definition['description'] ?? null,
                'permissions' => json_encode($this->systemRolePermissions($key)),
                'data_scope' => $definition['data_scope'] ?? 'all',
                'is_system' => true,
                'is_active' => true,
                'updated_at' => $now,
            ];

            if (DB::table('roles')->where('key', $key)->exists()) {
                DB::table('roles')->where('key', $key)->update($payload);
            } else {
                DB::table('roles')->insert($payload + [
                    'key' => $key,
                    'created_at' => $now,
                ]);
            }
        }

        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'permission_denies')) {
                $table->json('permission_denies')->nullable()->after('permissions');
            }
            if (! Schema::hasColumn('users', 'data_scope')) {
                $table->string('data_scope', 20)->nullable()->after('permission_denies');
            }
            if (! Schema::hasColumn('users', 'last_login_at')) {
                $table->timestamp('last_login_at')->nullable()->after('data_scope');
            }
        });

        foreach (['courses', 'mock_tests', 'blogs', 'elibrary_resources', 'lecture_videos'] as $tableName) {
            if (Schema::hasTable($tableName) && ! Schema::hasColumn($tableName, 'created_by')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->unsignedBigInteger('created_by')->nullable()->index();
                });
            }
        }

        // Only active legacy admins are eligible. Promote a single primary
        // active admin so a protected highest authority exists without
        // handing Super Admin authority to every legacy admin or to disabled
        // accounts. Remaining legacy admins keep full Admin Studio access via
        // the system "admin" role.
        $legacyAdmins = DB::table('users')
            ->where('role', 'admin')
            ->whereNull('permission_denies')
            ->orderBy('id')
            ->get(['id', 'is_active']);

        $hasActiveSuperAdmin = DB::table('users')
            ->where('role', 'super_admin')
            ->where('is_active', true)
            ->exists();

        $primaryAdminId = null;
        if (! $hasActiveSuperAdmin) {
            foreach ($legacyAdmins as $admin) {
                if ((bool) $admin->is_active) {
                    $primaryAdminId = (int) $admin->id;
                    break;
                }
            }
        }

        foreach ($legacyAdmins as $admin) {
            if ((int) $admin->id === $primaryAdminId) {
                DB::table('users')->where('id', $admin->id)->update([
                    'role' => 'super_admin',
                    'permissions' => json_encode([]),
                    'permission_denies' => json_encode([]),
                ]);
                continue;
            }

            // Legacy admins bypassed permission checks entirely, so their old
            // stored section array was not an effective restriction. Clear it
            // instead of turning it into deny overrides on the full admin role.
            DB::table('users')->where('id', $admin->id)->update([
                'permissions' => json_encode([]),
                'permission_denies' => json_encode([]),
            ]);
        }

        // Convert legacy section permissions into role + individual overrides
        // without granting any extra access or removing legitimate access.
        // Rows that already have permission_denies were converted previously
        // and are skipped so re-running the migration stays consistent.
        $roleKeys = array_keys((array) config('staff.system_roles', []));
        $conversionRoles = array_values(array_diff($roleKeys, ['super_admin', 'admin']));

        if ($conversionRoles !== []) {
            DB::table('users')
                ->whereNull('permission_denies')
                ->whereIn('role', $conversionRoles)
                ->select(['id', 'role', 'permissions'])
                ->orderBy('id')
                ->chunkById(200, function ($users) {
                    foreach ($users as $user) {
                        $rolePermissions = $this->systemRolePermissions((string) $user->role);
                        $raw = $user->permissions;
                        $legacy = is_string($raw) ? json_decode($raw, true) : $raw;
                        $legacy = is_array($legacy) ? $legacy : [];

                        if (empty($legacy)) {
                            // The old middleware checked the stored array directly, so an
                            // empty array meant "no sections". Preserve that exactly.
                            $grants = [];
                            $denies = $rolePermissions;
                        } else {
                            $oldGranular = $this->expandPermissions($legacy);
                            $grants = array_values(array_diff($oldGranular, $rolePermissions));
                            $denies = array_values(array_diff($rolePermissions, $oldGranular));
                        }

                        DB::table('users')->where('id', $user->id)->update([
                            'permissions' => json_encode($grants),
                            'permission_denies' => json_encode($denies),
                        ]);
                    }
                });
        }

        $knownRoleKeys = array_values(array_unique(array_merge(
            $roleKeys,
            DB::table('roles')->pluck('key')->all()
        )));

        DB::table('users')->whereNotIn('role', $knownRoleKeys)->update([
            'permission_denies' => null,
            'data_scope' => null,
        ]);
    }

    public function down(): void
    {
        $modules = (array) config('staff.modules', []);

        if (Schema::hasColumn('users', 'permission_denies')) {
            // Super Admin did not exist before this migration.
            DB::table('users')->where('role', 'super_admin')->update([
                'role' => 'admin',
                'permissions' => json_encode([]),
                'permission_denies' => json_encode([]),
            ]);

            $roleKeys = array_keys((array) config('staff.system_roles', []));

            DB::table('users')->select(['id', 'role', 'permissions', 'permission_denies'])->orderBy('id')->chunkById(200, function ($users) use ($roleKeys, $modules) {
                foreach ($users as $user) {
                    if (! in_array($user->role, $roleKeys, true) || $user->role === 'super_admin') {
                        continue;
                    }

                    $rolePermissions = $this->systemRolePermissions((string) $user->role);
                    $grantsRaw = is_string($user->permissions) ? json_decode($user->permissions, true) : $user->permissions;
                    $deniesRaw = is_string($user->permission_denies) ? json_decode($user->permission_denies, true) : $user->permission_denies;

                    $effective = array_values(array_unique(array_merge(
                        $rolePermissions,
                        $this->expandPermissions(is_array($grantsRaw) ? $grantsRaw : [])
                    )));
                    $effective = array_values(array_diff(
                        $effective,
                        $this->expandPermissions(is_array($deniesRaw) ? $deniesRaw : [])
                    ));

                    $legacySections = [];
                    $legacyModules = ['cms', 'courses', 'tests', 'library', 'blogs', 'students', 'enrollments', 'settings', 'staff'];
                    foreach ($modules as $moduleKey => $module) {
                        if (! in_array($moduleKey, $legacyModules, true)) {
                            continue;
                        }
                        foreach (array_keys($module['actions'] ?? []) as $action) {
                            if (in_array($moduleKey . '.' . $action, $effective, true)) {
                                $legacySections[] = $moduleKey;
                                break;
                            }
                        }
                    }

                    DB::table('users')->where('id', $user->id)->update([
                        'permissions' => json_encode(array_values(array_unique($legacySections))),
                    ]);
                }
            });
        }

        foreach (['courses', 'mock_tests', 'blogs', 'elibrary_resources', 'lecture_videos'] as $tableName) {
            if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'created_by')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->dropIndex(['created_by']);
                });
                Schema::table($tableName, function (Blueprint $table) {
                    $table->dropColumn('created_by');
                });
            }
        }

        $userColumns = array_values(array_filter(
            ['permission_denies', 'data_scope', 'last_login_at'],
            fn ($column) => Schema::hasColumn('users', $column)
        ));

        if ($userColumns !== []) {
            Schema::table('users', function (Blueprint $table) use ($userColumns) {
                $table->dropColumn($userColumns);
            });
        }

        Schema::dropIfExists('roles');
    }
};
