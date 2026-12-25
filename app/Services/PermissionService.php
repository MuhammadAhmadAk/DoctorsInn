<?php

namespace App\Services;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class PermissionService
{
    /** @var array<string, Role|null> */
    protected array $roleCache = [];

    protected ?User $actor = null;
    protected bool $actorResolved = false;

    /**
     * Flattened permission catalog: key => "Module — Action".
     *
     * @return array<string, string>
     */
    public function catalog(): array
    {
        $catalog = [];

        foreach ($this->modules() as $moduleKey => $module) {
            $label = $module['label'] ?? ucfirst($moduleKey);
            foreach (($module['actions'] ?? []) as $action => $actionLabel) {
                $catalog[$moduleKey . '.' . $action] = $label . ' — ' . $actionLabel;
            }
        }

        return $catalog;
    }

    /**
     * @return array<int, string>
     */
    public function permissionKeys(): array
    {
        return array_keys($this->catalog());
    }

    public function modules(): array
    {
        return (array) config('staff.modules', []);
    }

    public function actionColumns(): array
    {
        return (array) config('staff.action_columns', []);
    }

    public function dataScopes(): array
    {
        return (array) config('staff.data_scopes', []);
    }

    public function systemRoles(): array
    {
        return (array) config('staff.system_roles', []);
    }

    public function systemRoleKeys(): array
    {
        return array_keys($this->systemRoles());
    }

    public function isSystemRole(string $roleKey): bool
    {
        return array_key_exists($roleKey, $this->systemRoles());
    }

    /**
     * Expand wildcards, module keys and module.* entries into granular
     * permissions. Unknown entries are discarded so stale data can never grant
     * access to a nonexistent permission.
     *
     * @param  array<int, string>  $permissions
     * @return array<int, string>
     */
    public function expand(array $permissions): array
    {
        $all = $this->permissionKeys();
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
                foreach ($this->modules()[$module]['actions'] ?? [] as $action => $_) {
                    $result[] = $module . '.' . $action;
                }
                continue;
            }

            if (isset($this->modules()[$permission])) {
                foreach ($this->modules()[$permission]['actions'] ?? [] as $action => $_) {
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

    public function allPermissions(): array
    {
        return $this->permissionKeys();
    }

    public function role(string $roleKey): ?Role
    {
        if (array_key_exists($roleKey, $this->roleCache)) {
            return $this->roleCache[$roleKey];
        }

        $role = Role::query()->where('key', $roleKey)->first();
        $this->roleCache[$roleKey] = $role;

        return $role;
    }

    public function flushCache(): void
    {
        $this->roleCache = [];
        $this->actor = null;
        $this->actorResolved = false;
    }

    /**
     * All roles that can sign into the Admin Studio.
     *
     * @return Collection<int, Role>
     */
    public function staffRoles(bool $activeOnly = false): Collection
    {
        $roles = Role::query()->get();

        if ($activeOnly) {
            $roles = $roles->filter(fn (Role $role) => $this->isRoleActive($role));
        }

        $systemOrder = array_flip($this->systemRoleKeys());

        return $roles
            ->sortBy(function (Role $role) use ($systemOrder) {
                return sprintf(
                    '%02d-%s',
                    $systemOrder[$role->key] ?? 99,
                    strtolower((string) $role->name)
                );
            })
            ->values();
    }

    public function isRoleActive(Role $role): bool
    {
        if ($this->isSystemRole($role->key)) {
            return true;
        }

        return (bool) $role->is_active;
    }

    public function isActiveStaffRole(?string $roleKey): bool
    {
        if (! $roleKey) {
            return false;
        }

        if ($this->isSystemRole($roleKey)) {
            return true;
        }

        $role = $this->role($roleKey);

        return $role !== null && $this->isRoleActive($role);
    }

    /**
     * Label shown in the navbar for a role key.
     */
    public function roleLabel(?string $roleKey): string
    {
        if (! $roleKey) {
            return 'Staff';
        }

        $system = $this->systemRoles()[$roleKey] ?? null;
        if ($system) {
            return $system['name'] ?? ucfirst($roleKey);
        }

        return $this->role($roleKey)?->name ?: ucfirst(str_replace('_', ' ', $roleKey));
    }

    /**
     * Human label for the navbar / session display.
     */
    public function displayRole(?string $roleKey): string
    {
        if (! $roleKey) {
            return 'Staff';
        }

        if ($roleKey === 'admin') {
            return 'Chief Administrator';
        }

        return $this->roleLabel($roleKey);
    }

    /**
     * Canonical permissions for a role. System roles resolve live from config so
     * adding a new module never requires rewriting role records.
     *
     * @return array<int, string>
     */
    public function rolePermissions(string $roleKey): array
    {
        $system = $this->systemRoles()[$roleKey] ?? null;
        if ($system) {
            return $this->expand((array) ($system['permissions'] ?? []));
        }

        $role = $this->role($roleKey);
        if (! $role || ! $role->is_active) {
            return [];
        }

        return $this->expand((array) ($role->permissions ?? []));
    }

    public function rolePermissionsFor(?Role $role): array
    {
        return $role ? $this->rolePermissions($role->key) : [];
    }

    /**
     * Configured permissions for management screens, including inactive roles.
     * Inactive roles still grant nothing at runtime (rolePermissions returns []),
     * but admins must be able to see and safely edit their stored configuration.
     *
     * @return array<int, string>
     */
    public function storedRolePermissionsFor(?Role $role): array
    {
        if (! $role) {
            return [];
        }

        if ($this->isSystemRole($role->key)) {
            return $this->rolePermissions($role->key);
        }

        return $this->expand((array) ($role->permissions ?? []));
    }

    /**
     * Resolve effective permissions: role permissions + individual grants -
     * individual denies. Super Admin bypasses everything.
     *
     * @return array<int, string>
     */
    public function effectivePermissions(User $user, ?Role $role = null): array
    {
        if ($this->isSuperAdmin($user)) {
            return $this->allPermissions();
        }

        $rolePermissions = $role && $role->key === $user->role && ! $this->isSystemRole($role->key)
            ? ($role->is_active ? $this->expand((array) ($role->permissions ?? [])) : [])
            : $this->rolePermissions((string) $user->role);

        $grants = $this->expand((array) ($user->permissions ?? []));
        $denies = $this->expand((array) ($user->permission_denies ?? []));

        $effective = array_values(array_unique(array_merge($rolePermissions, $grants)));

        if (! empty($denies)) {
            $effective = array_values(array_diff($effective, $denies));
        }

        // Keep the canonical catalog order for a stable UI/preview.
        return array_values(array_intersect($this->allPermissions(), $effective));
    }

    /**
     * Detailed effective map for previews and audit-style UI.
     *
     * @return array<string, array{role: bool, grant: bool, deny: bool, effective: bool}>
     */
    public function effectivePermissionMap(User $user, ?Role $role = null): array
    {
        $rolePermissions = $this->isSuperAdmin($user)
            ? $this->allPermissions()
            : ($role && $role->key === $user->role && ! $this->isSystemRole($role->key)
                ? ($role->is_active ? $this->expand((array) ($role->permissions ?? [])) : [])
                : $this->rolePermissions((string) $user->role));

        $grants = $this->expand((array) ($user->permissions ?? []));
        $denies = $this->expand((array) ($user->permission_denies ?? []));

        $map = [];
        foreach ($this->allPermissions() as $permission) {
            $inRole = in_array($permission, $rolePermissions, true);
            $granted = in_array($permission, $grants, true);
            $denied = in_array($permission, $denies, true);
            $map[$permission] = [
                'role' => $inRole,
                'grant' => $granted,
                'deny' => $denied,
                'effective' => $this->isSuperAdmin($user) ? true : (($inRole || $granted) && ! $denied),
            ];
        }

        return $map;
    }

    public function isSuperAdmin(User $user): bool
    {
        return $user->role === 'super_admin';
    }

    /**
     * Administrative roles share the platform-wide staff bypass. Ordinary
     * staff, instructors and custom roles never receive it.
     */
    public function isAdminRole(?string $roleKey): bool
    {
        return in_array($roleKey, ['admin', 'super_admin'], true);
    }

    public function isActiveStaff(User $user): bool
    {
        return $user->is_active !== false && $this->isActiveStaffRole($user->role);
    }

    /**
     * Check one permission or an array/pipe separated list of alternatives.
     *
     * @param  string|array<int, string>  $permissions
     */
    public function can(User $user, string|array $permissions, string $mode = 'any'): bool
    {
        if ($this->isSuperAdmin($user)) {
            return true;
        }

        $required = is_array($permissions)
            ? $permissions
            : (array_filter(explode('|', $permissions), fn ($item) => $item !== ''));

        $required = $this->expand($required);
        $effective = $this->effectivePermissions($user);

        if ($mode === 'all') {
            foreach ($required as $permission) {
                if (! in_array($permission, $effective, true)) {
                    return false;
                }
            }

            return true;
        }

        foreach ($required as $permission) {
            if (in_array($permission, $effective, true)) {
                return true;
            }
        }

        return false;
    }

    public function canAny(User $user, array $permissions): bool
    {
        return $this->can($user, $permissions, 'any');
    }

    /**
     * Data scope: user override, otherwise role default, otherwise all.
     */
    public function dataScope(User $user, ?Role $role = null): string
    {
        if ($this->isSuperAdmin($user)) {
            return 'all';
        }

        if (! empty($user->data_scope)) {
            return (string) $user->data_scope;
        }

        $role = $role ?: $this->role((string) $user->role);
        $scope = $role?->data_scope;

        if (! $scope) {
            $scope = $this->systemRoles()[$user->role]['data_scope'] ?? 'all';
        }

        return $scope;
    }

    public function hasFullDataScope(User $user, ?Role $role = null): bool
    {
        return $this->dataScope($user, $role) === 'all';
    }

    /**
     * Enforce data-level access on backend queries.
     */
    public function scopeQuery(Builder $query, ?User $actor = null, string $ownerColumn = 'created_by'): Builder
    {
        $actor = $actor ?: $this->actingAdmin();
        if (! $actor) {
            return $query->whereRaw('1 = 0');
        }

        if ($this->hasFullDataScope($actor)) {
            return $query;
        }

        $scope = $this->dataScope($actor);
        if ($scope === 'own') {
            return $query->where($query->qualifyColumn($ownerColumn), $actor->id);
        }

        // "assigned" and "restricted" are reserved for relations that carry an
        // explicit assignment list; none exist yet, so fail closed.
        return $query->whereRaw('1 = 0');
    }

    public function canAccessRecord(object $record, ?User $actor = null, ?string $ownerColumn = 'created_by'): bool
    {
        $actor = $actor ?: $this->actingAdmin();
        if (! $actor) {
            return false;
        }

        if ($this->hasFullDataScope($actor)) {
            return true;
        }

        if ($this->dataScope($actor) !== 'own') {
            return false;
        }

        $ownerId = $ownerColumn && isset($record->{$ownerColumn}) ? (int) $record->{$ownerColumn} : 0;

        return $ownerId > 0 && $ownerId === (int) $actor->id;
    }

    public function canAccessCourseRecord(object $record, ?User $actor = null): bool
    {
        $actor = $actor ?: $this->actingAdmin();
        if (! $actor) {
            return false;
        }

        if ($this->hasFullDataScope($actor)) {
            return true;
        }

        $course = null;
        if (method_exists($record, 'course')) {
            $course = $record->course;
        } elseif (isset($record->course)) {
            $course = $record->course;
        }

        if ($course) {
            return $this->canAccessRecord($course, $actor);
        }

        return false;
    }

    /**
     * Current Admin Studio user from the admin session (fresh DB row).
     */
    public function actingAdmin(): ?User
    {
        if ($this->actorResolved) {
            return $this->actor;
        }

        $this->actorResolved = true;
        $email = session('admin_user.email');
        $this->actor = $email ? User::query()->where('email', $email)->first() : null;

        return $this->actor;
    }

    public function forgetActor(): void
    {
        $this->actor = null;
        $this->actorResolved = false;
    }
}
