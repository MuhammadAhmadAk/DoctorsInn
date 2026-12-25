<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\PermissionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AdminRoleController extends Controller
{
    public function __construct(
        protected PermissionService $rbac,
        protected AuditLogger $audit
    ) {
    }

    public function index()
    {
        $roles = $this->rbac->staffRoles();
        $roleKeys = $roles->pluck('key')->all();

        $staffCounts = User::query()
            ->whereIn('role', $roleKeys)
            ->selectRaw('role, count(*) as aggregate')
            ->groupBy('role')
            ->pluck('aggregate', 'role')
            ->toArray();

        $actor = $this->rbac->actingAdmin();
        $isSuperAdmin = $actor && $this->rbac->isSuperAdmin($actor);

        $canCreate = $actor && $this->rbac->can($actor, 'roles.create');
        $canEdit = $actor && $this->rbac->can($actor, 'roles.edit');
        $canDelete = $actor && $this->rbac->can($actor, 'roles.delete');

        $definitions = [];
        foreach ($roles as $role) {
            $definitions[$role->key] = [
                'key' => $role->key,
                'name' => $role->name,
                'description' => $role->description ?? '',
                'permissions' => $this->storedRolePermissions($role),
                'data_scope' => $role->data_scope ?: 'all',
                'is_system' => (bool) $role->is_system || $this->rbac->isSystemRole($role->key),
                'is_active' => $this->rbac->isRoleActive($role),
                'staff_count' => (int) ($staffCounts[$role->key] ?? 0),
            ];
        }

        return view('backend.staff.roles', [
            'roles' => $roles,
            'definitions' => $definitions,
            'staffCounts' => $staffCounts,
            'modules' => $this->rbac->modules(),
            'actionColumns' => $this->rbac->actionColumns(),
            'permissionKeys' => $this->rbac->permissionKeys(),
            'catalog' => $this->rbac->catalog(),
            'dataScopes' => $this->rbac->dataScopes(),
            'isSuperAdmin' => $isSuperAdmin,
            'canCreate' => $canCreate,
            'canEdit' => $canEdit,
            'canDelete' => $canDelete,
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'key' => ['nullable', 'string', 'max:60', 'regex:/^[a-z][a-z0-9_]*$/', Rule::unique('roles', 'key')],
            'description' => 'nullable|string|max:500',
            'permissions' => 'nullable|array',
            'permissions.*' => 'nullable|string',
            'data_scope' => ['nullable', 'string', Rule::in(array_keys($this->rbac->dataScopes()))],
            'is_active' => 'nullable|boolean',
        ]);

        $key = trim((string) ($data['key'] ?? ''));
        if ($key === '') {
            $key = $this->generateUniqueRoleKey($data['name']);
        }

        if ($this->rbac->isSystemRole($key)) {
            return back()->withInput()->with('error', 'That role key is reserved for a system role.');
        }

        $permissions = $this->normalizePermissions((array) ($data['permissions'] ?? []));
        $dataScope = $data['data_scope'] ?? 'all';

        if ($error = $this->antiEscalationError($permissions, $dataScope, null)) {
            return back()->withInput()->with('error', $error);
        }

        $created = DB::transaction(function () use ($key, $data, $permissions, $dataScope, $request) {
            $created = Role::create([
                'key' => $key,
                'name' => trim($data['name']),
                'description' => trim((string) ($data['description'] ?? '')) ?: null,
                'permissions' => $permissions,
                'data_scope' => $dataScope,
                'is_system' => false,
                'is_active' => $request->has('is_active') ? $request->boolean('is_active') : true,
            ]);

            $this->audit->record('role.created', $created, [], $this->roleSnapshot($created));

            return $created;
        });

        $this->rbac->flushCache();

        return redirect()->route('admin.roles')->with('success', 'Role "' . $data['name'] . '" created with ' . count($permissions) . ' permission(s).');
    }

    public function update(Request $request, Role $role)
    {
        if ($this->rbac->isSystemRole($role->key)) {
            return back()->with('error', 'System roles are protected and cannot be modified.');
        }

        if ($this->isOwnRole($role)) {
            return back()->with('error', 'You cannot modify the role assigned to your own account.');
        }

        $data = $request->validate([
            'name' => 'required|string|max:100',
            'description' => 'nullable|string|max:500',
            'permissions' => 'nullable|array',
            'permissions.*' => 'nullable|string',
            'data_scope' => ['nullable', 'string', Rule::in(array_keys($this->rbac->dataScopes()))],
            'is_active' => 'nullable|boolean',
        ]);

        $permissions = $this->normalizePermissions((array) ($data['permissions'] ?? []));
        $dataScope = $data['data_scope'] ?? ($role->data_scope ?: 'all');
        $isActive = $request->has('is_active') ? $request->boolean('is_active') : (bool) $role->is_active;

        if ($error = $this->antiEscalationError($permissions, $dataScope, $role)) {
            return back()->withInput()->with('error', $error);
        }

        $before = $this->roleSnapshot($role);
        DB::transaction(function () use ($role, $data, $permissions, $dataScope, $isActive, $before) {
            $role->fill([
                'name' => trim($data['name']),
                'description' => trim((string) ($data['description'] ?? '')) ?: null,
                'permissions' => $permissions,
                'data_scope' => $dataScope,
                'is_active' => $isActive,
            ]);
            $role->save();

            $this->audit->record('role.updated', $role, $before, $this->roleSnapshot($role));
        });

        $this->rbac->flushCache();

        return redirect()->route('admin.roles')->with('success', 'Role "' . $role->name . '" updated.');
    }

    public function duplicate(Request $request, Role $role)
    {
        $data = $request->validate([
            'name' => 'nullable|string|max:100',
            'key' => ['nullable', 'string', 'max:60', 'regex:/^[a-z][a-z0-9_]*$/', Rule::unique('roles', 'key')],
        ]);

        $permissions = $this->storedRolePermissions($role);
        $dataScope = $role->data_scope ?: 'all';

        if ($error = $this->antiEscalationError($permissions, $dataScope, null)) {
            return back()->with('error', $error);
        }

        $name = trim((string) ($data['name'] ?? '')) ?: ($role->name . ' (Copy)');
        $key = trim((string) ($data['key'] ?? ''));
        if ($key === '') {
            $key = $this->generateUniqueRoleKey($name);
        }

        if ($this->rbac->isSystemRole($key)) {
            return back()->with('error', 'That role key is reserved for a system role.');
        }

        $created = DB::transaction(function () use ($key, $name, $role, $permissions, $dataScope) {
            $created = Role::create([
                'key' => $key,
                'name' => $name,
                'description' => trim((string) ($role->description ?? '')) ?: ('Copy of ' . $role->name),
                'permissions' => $permissions,
                'data_scope' => $dataScope,
                'is_system' => false,
                'is_active' => true,
            ]);

            $this->audit->record('role.created', $created, [], $this->roleSnapshot($created), [
                'duplicated_from' => $role->key,
            ]);

            return $created;
        });

        $this->rbac->flushCache();

        return redirect()->route('admin.roles')->with('success', 'Role duplicated as "' . $name . '".');
    }

    public function toggle(Role $role)
    {
        if ($this->rbac->isSystemRole($role->key)) {
            return back()->with('error', 'System roles are protected and cannot be deactivated.');
        }

        if ($this->isOwnRole($role)) {
            return back()->with('error', 'You cannot change the status of the role assigned to your own account.');
        }

        if ($error = $this->antiEscalationError(
            $this->storedRolePermissions($role),
            $role->data_scope ?: 'all',
            $role
        )) {
            return back()->with('error', $error);
        }

        $before = $this->roleSnapshot($role);
        DB::transaction(function () use ($role, $before) {
            $role->is_active = ! $role->is_active;
            $role->save();
            $this->audit->record($role->is_active ? 'role.activated' : 'role.deactivated', $role, $before, $this->roleSnapshot($role));
        });
        $this->rbac->flushCache();

        return back()->with('success', 'Role "' . $role->name . '" ' . ($role->is_active ? 'activated' : 'deactivated') . '.');
    }

    public function destroy(Request $request, Role $role)
    {
        if ($this->rbac->isSystemRole($role->key)) {
            return back()->with('error', 'System roles are protected and cannot be deleted.');
        }

        if ($this->isOwnRole($role)) {
            return back()->with('error', 'You cannot delete the role assigned to your own account.');
        }

        if ($error = $this->antiEscalationError(
            $this->storedRolePermissions($role),
            $role->data_scope ?: 'all',
            $role
        )) {
            return back()->with('error', $error);
        }

        $assigned = User::query()->where('role', $role->key)->count();
        $reassignKey = null;

        if ($assigned > 0) {
            $data = $request->validate([
                'reassign_role' => ['required', 'string'],
            ], [
                'reassign_role.required' => "This role is assigned to {$assigned} staff member(s). Choose a replacement role first.",
            ]);

            $reassignKey = (string) $data['reassign_role'];
            if ($reassignKey === $role->key) {
                return back()->with('error', 'Choose a different role for reassignment.');
            }

            $actor = $this->rbac->actingAdmin();
            if ($reassignKey === 'super_admin' && (! $actor || ! $this->rbac->isSuperAdmin($actor))) {
                return back()->with('error', 'Only a Super Admin can assign users the Super Admin role.');
            }

            $target = $this->rbac->role($reassignKey);
            $valid = $this->rbac->isSystemRole($reassignKey) || ($target && $target->is_active);
            if (! $valid) {
                return back()->with('error', 'The replacement role is invalid or inactive.');
            }

            if ($error = $this->antiEscalationError(
                $this->rbac->rolePermissions($reassignKey),
                $target?->data_scope ?: ($this->rbac->systemRoles()[$reassignKey]['data_scope'] ?? 'all'),
                null
            )) {
                return back()->with('error', $error);
            }
        }

        $name = $role->name;
        $before = $this->roleSnapshot($role);
        $roleId = $role->id;
        DB::transaction(function () use ($role, $roleId, $before, $assigned, $reassignKey) {
            if ($assigned > 0 && $reassignKey !== null) {
                $affectedIds = User::query()
                    ->where('role', $role->key)
                    ->lockForUpdate()
                    ->pluck('id')
                    ->all();

                User::query()->whereIn('id', $affectedIds)->update(['role' => $reassignKey]);

                $this->audit->record('role.users_reassigned', ['type' => 'Role', 'id' => $roleId], [
                    'role' => $role->key,
                    'user_ids' => $affectedIds,
                ], [
                    'role' => $reassignKey,
                    'user_ids' => $affectedIds,
                ], [
                    'replacement_role' => $reassignKey,
                    'reassigned_count' => count($affectedIds),
                ]);
            }

            $role->delete();
            $this->audit->record('role.deleted', ['type' => 'Role', 'id' => $roleId], $before, [], [
                'reassigned_staff' => $assigned,
                'replacement_role' => $assigned > 0 ? $reassignKey : null,
            ]);
        });
        $this->rbac->flushCache();

        return back()->with('success', $assigned > 0
            ? "Role \"{$name}\" deleted. {$assigned} staff member(s) moved to the replacement role."
            : "Role \"{$name}\" deleted.");
    }

    protected function roleSnapshot(Role $role): array
    {
        return [
            'key' => $role->key,
            'name' => $role->name,
            'description' => $role->description,
            'permissions' => array_values((array) ($role->permissions ?? [])),
            'data_scope' => $role->data_scope,
            'is_active' => (bool) $role->is_active,
        ];
    }

    /**
     * @param  array<int, mixed>  $permissions
     * @return array<int, string>
     */
    protected function normalizePermissions(array $permissions): array
    {
        $raw = [];
        foreach ($permissions as $permission) {
            if (is_string($permission) && $permission !== '') {
                $raw[] = $permission;
            }
        }

        $expanded = $this->rbac->expand($raw);

        return array_values(array_intersect($this->rbac->permissionKeys(), $expanded));
    }

    protected function storedRolePermissions(Role $role): array
    {
        return $this->rbac->storedRolePermissionsFor($role);
    }

    protected function generateUniqueRoleKey(string $name): string
    {
        $base = Str::slug($name, '_');
        $base = preg_replace('/[^a-z0-9_]/', '', strtolower($base)) ?: 'custom_role';
        if (! preg_match('/^[a-z]/', $base)) {
            $base = 'role_' . $base;
        }
        $base = substr($base, 0, 50);

        $candidate = $base;
        $counter = 2;

        while (
            $this->rbac->isSystemRole($candidate)
            || Role::query()->where('key', $candidate)->exists()
        ) {
            $candidate = $base . '_' . $counter;
            $counter++;
        }

        return $candidate;
    }

    protected function isOwnRole(Role $role): bool
    {
        $actor = $this->rbac->actingAdmin();

        return $actor && (string) $actor->role === (string) $role->key;
    }

    protected function antiEscalationError(array $permissions, string $dataScope, ?Role $existing): ?string
    {
        $actor = $this->rbac->actingAdmin();
        if (! $actor || $this->rbac->isSuperAdmin($actor)) {
            return null;
        }

        $actorEffective = $this->rbac->effectivePermissions($actor);

        foreach ($permissions as $permission) {
            if (! in_array($permission, $actorEffective, true)) {
                return 'You cannot assign permissions you do not have.';
            }
        }

        if ($existing) {
            $existingPermissions = $this->storedRolePermissions($existing);
            foreach ($existingPermissions as $permission) {
                if (! in_array($permission, $actorEffective, true)) {
                    return 'You cannot modify a role with broader permissions than your own.';
                }
            }

            if ($this->rbac->dataScope($actor) === 'own' && ($existing->data_scope ?: 'all') === 'all') {
                return 'You cannot modify a role with broader data access than your own.';
            }
        }

        if ($this->rbac->dataScope($actor) === 'own' && $dataScope === 'all') {
            return 'You cannot grant broader data access than your own scope.';
        }

        return null;
    }
}
