<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\PermissionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class AdminStaffController extends Controller
{
    public function __construct(
        protected PermissionService $rbac,
        protected AuditLogger $audit
    ) {
    }

    public function index(Request $request)
    {
        $search = trim((string) $request->query('search', ''));
        $roleFilter = (string) $request->query('role', '');
        $statusFilter = (string) $request->query('status', '');

        $roleKeys = $this->allRoleKeys();
        $query = User::query()->whereIn('role', $roleKeys);

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', '%' . $search . '%')
                    ->orWhere('email', 'like', '%' . $search . '%');
            });
        }

        if ($roleFilter !== '' && in_array($roleFilter, $roleKeys, true)) {
            $query->where('role', $roleFilter);
        }

        if ($statusFilter === 'active') {
            $query->where('is_active', true);
        } elseif ($statusFilter === 'inactive') {
            $query->where('is_active', false);
        }

        $staff = $query
            ->orderByRaw("CASE role WHEN 'super_admin' THEN 0 WHEN 'admin' THEN 1 WHEN 'instructor' THEN 2 WHEN 'staff' THEN 3 ELSE 4 END")
            ->orderBy('name')
            ->paginate(15)
            ->withQueryString();

        $roles = $this->rbac->staffRoles();
        $roleDefinitions = $this->roleDefinitions($roles);
        $effectiveMaps = [];
        $roleLabels = [];
        $roleScopes = [];

        foreach ($staff as $member) {
            $role = $this->rbac->role((string) $member->role);
            $effectiveMaps[$member->id] = $this->rbac->effectivePermissionMap($member, $role);
            $roleLabels[$member->role] = $this->rbac->roleLabel($member->role);
            $roleScopes[$member->role] = $this->rbac->dataScope($member, $role);
        }

        $actor = $this->rbac->actingAdmin();
        $isSuperAdmin = $actor && $this->rbac->isSuperAdmin($actor);
        $currentEmail = $actor?->email ?: session('admin_user.email');

        $canCreate = $actor && $this->rbac->can($actor, 'staff.create');
        $canEdit = $actor && $this->rbac->can($actor, 'staff.edit');
        $canDelete = $actor && $this->rbac->can($actor, 'staff.delete');
        $canManageRoles = $actor && $this->rbac->can($actor, 'roles.view');

        return view('backend.staff.index', [
            'staff' => $staff,
            'roles' => $roles,
            'roleDefinitions' => $roleDefinitions,
            'modules' => $this->rbac->modules(),
            'actionColumns' => $this->rbac->actionColumns(),
            'permissionKeys' => $this->rbac->permissionKeys(),
            'catalog' => $this->rbac->catalog(),
            'dataScopes' => $this->rbac->dataScopes(),
            'effectiveMaps' => $effectiveMaps,
            'roleLabels' => $roleLabels,
            'roleScopes' => $roleScopes,
            'search' => $search,
            'roleFilter' => $roleFilter,
            'statusFilter' => $statusFilter,
            'currentEmail' => $currentEmail,
            'actorId' => $actor?->id,
            'isSuperAdmin' => $isSuperAdmin,
            'canCreate' => $canCreate,
            'canEdit' => $canEdit,
            'canDelete' => $canDelete,
            'canManageRoles' => $canManageRoles,
        ]);
    }

    public function store(Request $request)
    {
        $roleKeys = $this->allRoleKeys();

        $data = $request->validate([
            'name' => 'required|string|max:120',
            'email' => 'required|email|max:190|unique:users,email',
            'role' => ['required', Rule::in($roleKeys)],
            'password' => 'required|string|min:8',
            'overrides' => 'nullable|array',
            'permissions' => 'nullable|array',
            'permissions.*' => 'nullable|string',
            'permission_denies' => 'nullable|array',
            'permission_denies.*' => 'nullable|string',
            'data_scope' => ['nullable', 'string', Rule::in(array_keys($this->rbac->dataScopes()))],
            'is_active' => 'nullable|boolean',
        ]);

        $roleKey = $data['role'];
        $actor = $this->rbac->actingAdmin();

        if ($roleKey === 'super_admin' && (! $actor || ! $this->rbac->isSuperAdmin($actor))) {
            return back()->withInput()->with('error', 'Only a Super Admin can create Super Admin accounts.');
        }

        $role = $this->rbac->role($roleKey);

        if (! $this->rbac->isSystemRole($roleKey) && (! $role || ! $role->is_active)) {
            return back()->withInput()->with('error', 'That role is inactive and cannot be assigned.');
        }

        $overrideInput = $this->resolveOverrideInput($request) ?? ['grants' => [], 'denies' => []];
        $grants = $overrideInput['grants'];
        $denies = $overrideInput['denies'];
        $dataScope = $data['data_scope'] ?? null;

        if ($error = $this->antiEscalationError($roleKey, $grants, $dataScope, null)) {
            return back()->withInput()->with('error', $error);
        }

        $created = DB::transaction(function () use ($data, $roleKey, $grants, $denies, $dataScope, $request) {
            $created = User::create([
                'name' => trim($data['name']),
                'email' => strtolower(trim($data['email'])),
                'role' => $roleKey,
                'password' => Hash::make($data['password']),
                'permissions' => $grants,
                'permission_denies' => $denies,
                'data_scope' => $dataScope,
                'is_active' => $request->has('is_active') ? $request->boolean('is_active') : true,
            ]);

            $this->audit->record('staff.created', $created, [], [
                'name' => $created->name,
                'email' => $created->email,
                'role' => $created->role,
                'permissions' => array_values((array) ($created->permissions ?? [])),
                'permission_denies' => array_values((array) ($created->permission_denies ?? [])),
                'data_scope' => $created->data_scope,
                'is_active' => (bool) $created->is_active,
            ]);

            return $created;
        });

        return back()->with('success', $data['name'] . ' can now sign in to the admin studio.');
    }

    public function update(Request $request, User $staff)
    {
        $this->ensureStaffUser($staff);
        $roleKeys = $this->allRoleKeys();

        $data = $request->validate([
            'name' => 'required|string|max:120',
            'email' => ['required', 'email', 'max:190', Rule::unique('users', 'email')->ignore($staff->id)],
            'role' => ['required', Rule::in($roleKeys)],
            'password' => 'nullable|string|min:8',
            'overrides' => 'nullable|array',
            'permissions' => 'nullable|array',
            'permissions.*' => 'nullable|string',
            'permission_denies' => 'nullable|array',
            'permission_denies.*' => 'nullable|string',
            'data_scope' => ['nullable', 'string', Rule::in(array_keys($this->rbac->dataScopes()))],
            'is_active' => 'nullable|boolean',
        ]);

        $actor = $this->rbac->actingAdmin();
        $isSuper = $actor && $this->rbac->isSuperAdmin($actor);
        $isSelf = $actor && (int) $actor->id === (int) $staff->id;

        $newRoleKey = $data['role'];
        $newRole = $this->rbac->role($newRoleKey);
        $isActive = $request->has('is_active') ? $request->boolean('is_active') : (bool) $staff->is_active;

        if (! $this->rbac->isSystemRole($newRoleKey) && (! $newRole || ! $newRole->is_active) && $newRoleKey !== $staff->role) {
            return back()->withInput()->with('error', 'That role is inactive and cannot be assigned.');
        }

        if ($isSelf && ! $isActive) {
            return back()->with('error', 'You cannot deactivate your own account.');
        }

        if ($isSelf && $newRoleKey !== $staff->role && in_array($staff->role, ['super_admin', 'admin'], true)) {
            return back()->with('error', 'You cannot remove your own administrator access.');
        }

        if (! $isSuper && ($staff->role === 'super_admin' || $newRoleKey === 'super_admin')) {
            return back()->with('error', 'Only a Super Admin can manage Super Admin accounts.');
        }

        $overrideInput = $this->resolveOverrideInput($request);
        $grants = $overrideInput !== null ? $overrideInput['grants'] : (array) ($staff->permissions ?? []);
        $denies = $overrideInput !== null ? $overrideInput['denies'] : (array) ($staff->permission_denies ?? []);
        $newDataScope = $request->exists('data_scope')
            ? ($data['data_scope'] ?? null)
            : $staff->data_scope;

        if ($isSelf && ! $isSuper && $overrideInput !== null) {
            $existingGrants = $this->rbac->expand((array) ($staff->permissions ?? []));
            $existingDenies = $this->rbac->expand((array) ($staff->permission_denies ?? []));
            if ($grants !== $existingGrants || $denies !== $existingDenies) {
                return back()->with('error', 'You cannot change your own permissions.');
            }
        }

        if ($isSelf && ! $isSuper && $newRoleKey !== $staff->role) {
            return back()->with('error', 'You cannot change your own role.');
        }

        if ($isSelf && ! $isSuper && $newDataScope !== $staff->data_scope) {
            return back()->with('error', 'You cannot change your own data scope.');
        }

        if (! ($isSelf && ! $isSuper) && ($error = $this->antiEscalationError($newRoleKey, $grants, $newDataScope, $staff))) {
            return back()->withInput()->with('error', $error);
        }

        $before = [
            'name' => $staff->name,
            'email' => $staff->email,
            'role' => $staff->role,
            'permissions' => array_values((array) ($staff->permissions ?? [])),
            'permission_denies' => array_values((array) ($staff->permission_denies ?? [])),
            'data_scope' => $staff->data_scope,
            'is_active' => (bool) $staff->is_active,
        ];

        $result = DB::transaction(function () use ($staff, $data, $newRoleKey, $grants, $denies, $newDataScope, $isActive, $before) {
            $lockError = $this->lastAdministratorError($staff, $staff->role, $newRoleKey, $isActive, true);
            if ($lockError !== null) {
                return $lockError;
            }

            $staff->fill([
                'name' => trim($data['name']),
                'email' => strtolower(trim($data['email'])),
                'role' => $newRoleKey,
                'permissions' => $grants,
                'permission_denies' => $denies,
                'data_scope' => $newDataScope,
                'is_active' => $isActive,
            ]);

            if (! empty($data['password'])) {
                $staff->password = Hash::make($data['password']);
            }

            $staff->save();

            $this->audit->record('staff.updated', $staff, $before, [
                'name' => $staff->name,
                'email' => $staff->email,
                'role' => $staff->role,
                'permissions' => array_values((array) ($staff->permissions ?? [])),
                'permission_denies' => array_values((array) ($staff->permission_denies ?? [])),
                'data_scope' => $staff->data_scope,
                'is_active' => (bool) $staff->is_active,
            ], [
                'password_changed' => ! empty($data['password']),
            ]);

            return null;
        });

        if ($result !== null) {
            return back()->with('error', $result);
        }

        if ($isSelf) {
            $this->rbac->flushCache();
            $fresh = $staff->fresh();
            $role = $this->rbac->role((string) $fresh->role);
            session([
                'admin_user.name' => $fresh->name,
                'admin_user.email' => $fresh->email,
                'admin_user.role' => $this->rbac->displayRole($fresh->role),
                'admin_user.role_key' => $fresh->role,
                'admin_user.permissions' => $this->rbac->effectivePermissions($fresh, $role),
                'admin_user.is_super_admin' => $this->rbac->isSuperAdmin($fresh),
                'admin_user.data_scope' => $this->rbac->dataScope($fresh, $role),
            ]);
        }

        return back()->with('success', 'Staff account updated.');
    }

    public function destroy(Request $request, User $staff)
    {
        $this->ensureStaffUser($staff);

        $actor = $this->rbac->actingAdmin();

        if ($actor && (int) $actor->id === (int) $staff->id) {
            return back()->with('error', 'You cannot delete your own account.');
        }

        if ($actor && ! $this->rbac->isSuperAdmin($actor) && $staff->role === 'super_admin') {
            return back()->with('error', 'Only a Super Admin can remove Super Admin accounts.');
        }

        $before = [
            'name' => $staff->name,
            'email' => $staff->email,
            'role' => $staff->role,
            'is_active' => (bool) $staff->is_active,
        ];
        $staffId = $staff->id;

        if ($actor && ! $this->rbac->isSuperAdmin($actor)) {
            $escalationError = $this->antiEscalationError(
                (string) $staff->role,
                array_values((array) ($staff->permissions ?? [])),
                $staff->data_scope,
                $staff
            );
            if ($escalationError !== null) {
                return back()->with('error', $escalationError);
            }
        }

        $result = DB::transaction(function () use ($staff, $staffId, $before) {
            $lockedTarget = User::query()->lockForUpdate()->find($staffId);
            if (! $lockedTarget) {
                return 'Staff account no longer exists.';
            }

            $error = $this->lastAdministratorError($lockedTarget, $lockedTarget->role, '', false, true);
            if ($error !== null) {
                return $error;
            }

            $escalationError = $this->antiEscalationError(
                (string) $lockedTarget->role,
                array_values((array) ($lockedTarget->permissions ?? [])),
                $lockedTarget->data_scope,
                $lockedTarget
            );
            if ($escalationError !== null) {
                return $escalationError;
            }

            $lockedTarget->delete();

            $this->audit->record('staff.deleted', ['type' => 'User', 'id' => $staffId], $before, [], [
                'staff_id' => $staffId,
                'email' => $before['email'],
            ]);

            return null;
        });

        if ($result !== null) {
            return back()->with('error', $result);
        }

        return back()->with('success', 'Staff account removed.');
    }

    protected function ensureStaffUser(User $user): void
    {
        if (! in_array($user->role, $this->allRoleKeys(), true)) {
            abort(404);
        }
    }

    /**
     * All role keys that can exist on staff accounts (system + custom).
     *
     * @return array<int, string>
     */
    protected function allRoleKeys(): array
    {
        $keys = $this->rbac->staffRoles()->pluck('key')->all();
        $keys = array_merge($keys, $this->rbac->systemRoleKeys());

        return array_values(array_unique($keys));
    }

    protected function lastAdministratorError(
        User $target,
        string $currentRole,
        string $newRole,
        bool $newIsActive,
        bool $lock = false
    ): ?string {
        if (! $target->is_active) {
            return null;
        }

        $removesSuper = $currentRole === 'super_admin'
            && ($newRole !== 'super_admin' || ! $newIsActive);
        $removesAdmin = $currentRole === 'admin'
            && ($newRole !== 'admin' || ! $newIsActive);

        if (! $removesSuper && ! $removesAdmin) {
            return null;
        }

        $query = User::query()
            ->where('is_active', true)
            ->whereIn('role', ['admin', 'super_admin']);

        if ($lock) {
            $query->lockForUpdate();
        }

        $activeAdministrators = $query->get(['id', 'role']);

        if ($removesSuper && ! $activeAdministrators->contains(
            fn ($row) => $row->role === 'super_admin' && (int) $row->id !== (int) $target->id
        )) {
            return 'At least one active Super Admin must remain.';
        }

        if ($removesAdmin && ! $activeAdministrators->contains(
            fn ($row) => $row->role === 'admin' && (int) $row->id !== (int) $target->id
        )) {
            return 'At least one active administrator must remain.';
        }

        return null;
    }

    /**
     * Normalize an override submission into granular grants + denies.
     *
     * Accepts:
     *  - overrides[permission] = inherit|grant|deny (new UI)
     *  - permissions[] + permission_denies[] (legacy/API)
     * Returns null when the request does not touch overrides at all.
     *
     * @return array{grants: array<int, string>, denies: array<int, string>}|null
     */
    protected function resolveOverrideInput(Request $request): ?array
    {
        $catalog = $this->rbac->permissionKeys();
        $hasOverrides = $request->exists('overrides');
        $hasLegacy = $request->exists('permissions') || $request->exists('permission_denies');

        if (! $hasOverrides && ! $hasLegacy) {
            return null;
        }

        $grants = [];
        $denies = [];

        if ($hasOverrides) {
            $overrides = (array) $request->input('overrides', []);
            foreach ($overrides as $permission => $mode) {
                if (! is_string($permission) || ! is_string($mode)) {
                    continue;
                }
                if (! in_array($mode, ['grant', 'deny'], true)) {
                    continue;
                }
                foreach ($this->rbac->expand([$permission]) as $expanded) {
                    if ($mode === 'grant') {
                        $grants[] = $expanded;
                    } else {
                        $denies[] = $expanded;
                    }
                }
            }
        } else {
            $grants = $this->rbac->expand(array_values((array) $request->input('permissions', [])));
            $denies = $this->rbac->expand(array_values((array) $request->input('permission_denies', [])));
        }

        $grants = array_values(array_intersect($catalog, array_unique($grants)));
        $denies = array_values(array_intersect($catalog, array_unique($denies)));

        // Deny always overrides grant.
        $grants = array_values(array_diff($grants, $denies));

        return ['grants' => $grants, 'denies' => $denies];
    }

    /**
     * Prevent privilege escalation: non-Super-Admins can only assign roles,
     * grants and data scopes inside their own effective access.
     */
    protected function antiEscalationError(string $roleKey, array $grants, ?string $dataScope, ?User $existing): ?string
    {
        $actor = $this->rbac->actingAdmin();
        if (! $actor || $this->rbac->isSuperAdmin($actor)) {
            return null;
        }

        $actorEffective = $this->rbac->effectivePermissions($actor);
        $rolePermissions = $this->rbac->rolePermissions($roleKey);

        foreach ($rolePermissions as $permission) {
            if (! in_array($permission, $actorEffective, true)) {
                return 'You cannot assign a role with permissions you do not have.';
            }
        }

        foreach ($grants as $permission) {
            if (! in_array($permission, $actorEffective, true)) {
                return 'You cannot grant permissions you do not have.';
            }
        }

        if ($existing) {
            foreach ($this->rbac->effectivePermissions($existing) as $permission) {
                if (! in_array($permission, $actorEffective, true)) {
                    return 'You cannot modify an account with broader permissions than your own.';
                }
            }
        }

        $role = $this->rbac->role($roleKey);
        $systemScope = $this->rbac->systemRoles()[$roleKey]['data_scope'] ?? 'all';
        $resolvedScope = $dataScope ?: ($role?->data_scope ?: $systemScope);
        $actorScope = $this->rbac->dataScope($actor);

        if ($actorScope === 'own' && $resolvedScope === 'all') {
            return 'You cannot grant broader data access than your own scope.';
        }

        return null;
    }

    /**
     * Role metadata passed to the UI for live permission matrix previews.
     *
     * @param  iterable<Role>  $roles
     * @return array<string, array<string, mixed>>
     */
    protected function roleDefinitions(iterable $roles): array
    {
        $definitions = [];

        foreach ($this->rbac->systemRoles() as $key => $system) {
            $definitions[$key] = [
                'key' => $key,
                'name' => $system['name'] ?? ucfirst($key),
                'description' => $system['description'] ?? '',
                'permissions' => $this->rbac->rolePermissions($key),
                'data_scope' => $system['data_scope'] ?? 'all',
                'is_system' => true,
                'is_active' => true,
            ];
        }

        foreach ($roles as $role) {
            $definitions[$role->key] = [
                'key' => $role->key,
                'name' => $role->name,
                'description' => $role->description ?? '',
                'permissions' => $this->rbac->rolePermissionsFor($role),
                'data_scope' => $role->data_scope ?: 'all',
                'is_system' => (bool) $role->is_system,
                'is_active' => $this->rbac->isRoleActive($role),
            ];
        }

        return $definitions;
    }
}
