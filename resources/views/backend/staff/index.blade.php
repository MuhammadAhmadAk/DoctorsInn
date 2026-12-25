@extends('backend.layouts.master')

@section('title', 'Staff Access')

@section('extra_css')
<style>
    .rbac-tabs .nav-link { border-radius: 8px; font-size: 12.5px; font-weight: 600; color: #475569; padding: 8px 14px; }
    .rbac-tabs .nav-link.active { background: #4F46E5; color: #fff; }
    .rbac-muted { font-size: 11px; color: #64748B; line-height: 1.35; }
    .rbac-matrix-wrap { border: 1px solid #E2E8F0; border-radius: 8px; overflow: auto; max-height: 430px; }
    .rbac-matrix { font-size: 12px; margin: 0; }
    .rbac-matrix thead th { background: #F8FAFC; color: #475569; font-weight: 600; font-size: 11px; position: sticky; top: 0; z-index: 2; white-space: nowrap; }
    .rbac-matrix td { vertical-align: middle; }
    .rbac-matrix .form-select { min-width: 78px; font-size: 11.5px; padding: 2px 20px 2px 6px; border-radius: 8px; }
    .rbac-dash { color: #CBD5E1; }
    .rbac-preview { background: #F8FAFC; border: 1px solid #E2E8F0; border-radius: 8px; padding: 12px 14px; }
    .rbac-chip { display: inline-flex; align-items: center; gap: 4px; font-size: 11px; font-weight: 600; padding: 3px 7px; border-radius: 8px; border: 1px solid transparent; }
    .rbac-chip-role { background: #EEF2FF; color: #4338CA; border-color: #C7D2FE; }
    .rbac-chip-grant { background: #DCFCE7; color: #166534; border-color: #BBF7D0; }
    .rbac-chip-deny { background: #FEE2E2; color: #991B1B; border-color: #FECACA; text-decoration: line-through; }
    .rbac-chip-none { background: #F1F5F9; color: #64748B; border-color: #E2E8F0; }
    .rbac-filter-bar { background: #F8FAFC; border: 1px solid #E2E8F0; border-radius: 8px; padding: 10px 12px; }
    .rbac-last-login { font-size: 11.5px; color: #475569; white-space: nowrap; }
    .rbac-role-locked { font-size: 11px; color: #64748B; }
    .adm-modal-xl { max-width: 1080px; }
    .btn-adm.is-loading { opacity: .75; pointer-events: none; }
</style>
@endsection

@section('content')
<div class="page-header flex-wrap gap-3">
    <div>
        <h1 class="page-title">Staff Access</h1>
        <p class="page-subtitle">Manage staff logins, roles and fine-grained permissions. Effective access updates immediately after saving.</p>
    </div>
    <div class="page-actions d-flex align-items-center gap-2 flex-wrap">
        @if ($canManageRoles)
            <a href="{{ route('admin.roles') }}" class="btn-adm btn-adm-outline">
                <i class="fa-solid fa-user-lock"></i> Roles &amp; Permissions
            </a>
        @endif
        @if ($canCreate)
            <button type="button" class="btn-adm btn-adm-primary" data-bs-toggle="modal" data-bs-target="#addStaffModal">
                <i class="fa-solid fa-user-plus"></i> Add Staff
            </button>
        @endif
    </div>
</div>

<ul class="nav nav-pills rbac-tabs mb-3">
    <li class="nav-item">
        <a class="nav-link active" href="{{ route('admin.staff') }}"><i class="fa-solid fa-user-shield me-1"></i> Staff Members</a>
    </li>
    @if ($canManageRoles)
        <li class="nav-item">
            <a class="nav-link" href="{{ route('admin.roles') }}"><i class="fa-solid fa-user-lock me-1"></i> Roles &amp; Permissions</a>
        </li>
    @endif
</ul>

@foreach (['success' => '#10B981', 'error' => '#EF4444', 'warning' => '#F59E0B'] as $key => $color)
    @if (session($key))
        <div class="alert d-flex align-items-center gap-2 py-2 px-3 mb-3 border-0 rounded-3 text-white" style="background: {{ $color }}; font-size: 12.5px;">
            <i class="fa-solid fa-circle-info"></i>
            <span>{{ session($key) }}</span>
        </div>
    @endif
@endforeach

@if ($errors->any())
    <div class="alert alert-danger rounded-3 mb-3" style="font-size: 12.5px;">{{ $errors->first() }}</div>
@endif

<div class="adm-card">
    <div class="adm-card-header flex-wrap gap-2">
        <h2 class="adm-card-title mb-0">
            <i class="fa-solid fa-user-shield text-primary"></i>
            Team Accounts ({{ number_format($staff->total()) }})
        </h2>
        <form action="{{ route('admin.staff') }}" method="GET" class="d-flex align-items-center gap-2 flex-wrap rbac-filter-bar">
            <input type="text" name="search" value="{{ $search }}" class="form-control form-control-sm"
                placeholder="Search name or email…" style="min-width: 180px;" aria-label="Search staff">
            <select name="role" class="form-select form-select-sm" style="min-width: 150px;" aria-label="Filter by role">
                <option value="">All roles</option>
                @foreach ($roles as $role)
                    <option value="{{ $role->key }}" @selected($roleFilter === $role->key)>{{ $role->name }}</option>
                @endforeach
            </select>
            <select name="status" class="form-select form-select-sm" style="min-width: 125px;" aria-label="Filter by status">
                <option value="">All status</option>
                <option value="active" @selected($statusFilter === 'active')>Active</option>
                <option value="inactive" @selected($statusFilter === 'inactive')>Disabled</option>
            </select>
            <button type="submit" class="btn-adm btn-adm-outline"><i class="fa-solid fa-magnifying-glass"></i> Filter</button>
            @if ($search !== '' || $roleFilter !== '' || $statusFilter !== '')
                <a href="{{ route('admin.staff') }}" class="btn-adm btn-adm-outline" title="Clear filters"><i class="fa-solid fa-xmark"></i></a>
            @endif
        </form>
    </div>
    <div class="table-responsive">
        <table class="adm-table">
            <thead>
                <tr>
                    <th>Member</th>
                    <th>Role</th>
                    <th>Permission summary</th>
                    <th>Last activity</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($staff as $member)
                    @php
                        $map = $effectiveMaps[$member->id] ?? [];
                        $effectivePermissions = [];
                        $grantCount = 0;
                        $denyCount = 0;
                        $modulesWithAccess = [];
                        foreach ($map as $permission => $state) {
                            if (! empty($state['effective'])) {
                                $effectivePermissions[] = $permission;
                                $moduleKey = explode('.', $permission)[0];
                                $modulesWithAccess[$moduleKey] = $modules[$moduleKey]['label'] ?? ucfirst($moduleKey);
                            }
                            if (! empty($state['grant']) && empty($state['deny'])) {
                                $grantCount++;
                            }
                            if (! empty($state['deny'])) {
                                $denyCount++;
                            }
                        }
                        $roleDef = $roleDefinitions[$member->role] ?? null;
                        $roleInactive = $roleDef && empty($roleDef['is_active']);
                        $isSelf = $actorId && (int) $actorId === (int) $member->id;
                        $isSuperMember = $member->role === 'super_admin';
                        $isFullAccess = count($effectivePermissions) === count($permissionKeys) && count($permissionKeys) > 0;
                    @endphp
                    <tr>
                        <td>
                            <div class="item-thumb-box">
                                <img src="{{ asset($member->avatar ?: 'frontend/img/team/team_2_1.jpg') }}" alt="{{ $member->name }}">
                                <div>
                                    <div class="title">
                                        {{ $member->name }}
                                        @if ($isSelf)
                                            <span class="adm-badge adm-badge-primary ms-1">You</span>
                                        @endif
                                    </div>
                                    <div class="subtitle">{{ $member->email }}</div>
                                </div>
                            </div>
                        </td>
                        <td>
                            <span class="adm-badge {{ $isSuperMember ? 'adm-badge-danger' : (($member->role === 'admin' || $member->role === 'instructor') ? 'adm-badge-primary' : 'adm-badge-warning') }}">
                                {{ $roleLabels[$member->role] ?? $member->role }}
                            </span>
                            <div class="rbac-role-locked mt-1">
                                <i class="fa-solid fa-database me-1"></i>{{ $roleScopes[$member->role] === 'own' ? 'Own records' : 'All records' }}
                            </div>
                        </td>
                        <td style="min-width: 230px;">
                            @if ($isFullAccess)
                                <span class="adm-badge adm-badge-primary">Full access ({{ count($permissionKeys) }})</span>
                            @elseif (empty($effectivePermissions))
                                <span class="small text-muted">No permissions</span>
                            @else
                                <div class="d-flex flex-wrap gap-1">
                                    @foreach (array_slice($modulesWithAccess, 0, 4, true) as $moduleLabel)
                                        <span class="adm-badge adm-badge-success">{{ $moduleLabel }}</span>
                                    @endforeach
                                    @if (count($modulesWithAccess) > 4)
                                        <span class="adm-badge adm-badge-secondary">+{{ count($modulesWithAccess) - 4 }} modules</span>
                                    @endif
                                </div>
                                <div class="rbac-muted mt-1">{{ count($effectivePermissions) }} of {{ count($permissionKeys) }} actions</div>
                            @endif
                            @if ($grantCount > 0 || $denyCount > 0)
                                <div class="mt-1 d-flex flex-wrap gap-1">
                                    @if ($grantCount > 0)
                                        <span class="rbac-chip rbac-chip-grant">+{{ $grantCount }} granted</span>
                                    @endif
                                    @if ($denyCount > 0)
                                        <span class="rbac-chip rbac-chip-deny">{{ $denyCount }} denied</span>
                                    @endif
                                </div>
                            @endif
                        </td>
                        <td>
                            @if ($member->last_login_at)
                                <div class="rbac-last-login" title="{{ $member->last_login_at->format('M d, Y h:i A') }}">
                                    {{ $member->last_login_at->diffForHumans() }}
                                </div>
                                <div class="rbac-muted">{{ $member->last_login_at->format('M d, Y') }}</div>
                            @else
                                <span class="rbac-last-login text-muted">Never signed in</span>
                            @endif
                        </td>
                        <td>
                            @if ($member->is_active)
                                <span class="adm-badge adm-badge-success">Active</span>
                            @else
                                <span class="adm-badge adm-badge-danger">Disabled</span>
                            @endif
                            @if ($roleInactive)
                                <div class="mt-1"><span class="adm-badge adm-badge-warning">Role inactive</span></div>
                            @endif
                        </td>
                        <td>
                            <div class="d-flex gap-2 flex-wrap">
                                @if ($canEdit)
                                    <button type="button" class="btn-adm btn-adm-outline" data-bs-toggle="modal" data-bs-target="#editStaff{{ $member->id }}">
                                        <i class="fa-solid fa-pen"></i> Edit
                                    </button>
                                @endif
                                @if ($canDelete && ! $isSelf && (! $isSuperMember || $isSuperAdmin))
                                    <form action="{{ route('admin.staff.destroy', $member) }}" method="POST" data-submit-loading onsubmit="return confirm('Remove {{ addslashes($member->name) }} from the studio? This cannot be undone.');">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn-adm btn-adm-outline" style="color: #DC2626; border-color: #FCA5A5;">
                                            <i class="fa-solid fa-trash-can"></i> Remove
                                        </button>
                                    </form>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="text-center text-muted py-4">No staff accounts found.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($staff->hasPages())
        <div class="p-3 border-top">{{ $staff->links() }}</div>
    @endif
</div>

{{-- Add staff --}}
@if ($canCreate)
    @php
        $defaultRole = $roles->firstWhere('key', 'staff')
            ?? $roles->first(fn ($role) => $role->is_active && ! in_array($role->key, ['super_admin', 'admin'], true))
            ?? $roles->first();
        $addRoleDefault = old('role', optional($defaultRole)->key ?? 'staff');
    @endphp
    <div class="modal fade" id="addStaffModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-xl adm-modal-xl">
            <div class="modal-content border-0" style="border-radius: 10px; box-shadow: 0 10px 30px rgba(0,0,0,0.12);">
                <form action="{{ route('admin.staff.store') }}" method="POST" data-rbac-staff-form data-submit-loading>
                    @csrf
                    <div class="modal-header py-3 px-4 border-bottom">
                        <h5 class="modal-title fw-bold font-16 text-dark mb-0"><i class="fa-solid fa-user-plus me-1"></i> Add Staff Account</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body p-4">
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold text-dark">Full Name</label>
                                <input type="text" name="name" class="form-control form-control-sm" value="{{ old('name') }}" placeholder="e.g. Dr. Ayesha Khan" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold text-dark">Email Address</label>
                                <input type="email" name="email" class="form-control form-control-sm" value="{{ old('email') }}" placeholder="staff@doctorsinnelite.com" required>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold text-dark">Role</label>
                                <select name="role" class="form-select form-select-sm" data-rbac-role-select required>
                                    @foreach ($roles as $role)
                                        @php $def = $roleDefinitions[$role->key] ?? null; @endphp
                                        @if ($def && ($def['is_active'] || old('role') === $role->key))
                                            <option value="{{ $role->key }}" @selected($addRoleDefault === $role->key)>
                                                {{ $def['name'] }}{{ $def['is_active'] ? '' : ' (inactive)' }}
                                            </option>
                                        @endif
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold text-dark">Password</label>
                                <input type="password" name="password" class="form-control form-control-sm" minlength="8" placeholder="Minimum 8 characters" required>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold text-dark">Data access scope</label>
                                <select name="data_scope" class="form-select form-select-sm" data-rbac-scope-select>
                                    <option value="">Use role default</option>
                                    @foreach ($dataScopes as $scopeKey => $scopeLabel)
                                        <option value="{{ $scopeKey }}" @selected(old('data_scope') === $scopeKey)>{{ $scopeLabel }}</option>
                                    @endforeach
                                </select>
                                <div class="rbac-muted mt-1" data-rbac-scope-hint></div>
                            </div>
                            <div class="col-12">
                                <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
                                    <div>
                                        <div class="small fw-semibold text-dark">Permission overrides</div>
                                        <div class="rbac-muted">Inherit uses the role's permissions. Grant adds access, Deny removes access. Deny wins over Grant.</div>
                                    </div>
                                    <button type="button" class="btn-adm btn-adm-outline btn-sm" data-rbac-reset>
                                        <i class="fa-solid fa-rotate-left"></i> Reset overrides
                                    </button>
                                </div>
                                @include('backend.staff._staff_matrix', [
                                    'matrixKey' => 'add-staff',
                                    'overrides' => [],
                                    'matrixDisabled' => false,
                                ])
                            </div>
                            <div class="col-12">
                                <div class="rbac-preview" data-rbac-preview>
                                    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                                        <strong class="small text-dark">Effective access preview</strong>
                                        <span class="small text-muted" data-rbac-preview-count></span>
                                    </div>
                                    <div class="rbac-muted mt-1">Shows what this account will be able to do before you save.</div>
                                    <div class="d-flex flex-wrap gap-1 mt-2" data-rbac-preview-chips></div>
                                    <div class="rbac-muted mt-2" data-rbac-preview-overrides></div>
                                </div>
                            </div>
                            <div class="col-12">
                                <label class="form-check d-flex align-items-center gap-2 m-0" style="font-size: 13px; cursor: pointer;">
                                    <input class="form-check-input m-0" type="checkbox" name="is_active" value="1" checked>
                                    <span class="fw-semibold text-dark">Account is active and can sign in</span>
                                </label>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer py-2.5 px-4 border-top">
                        <button type="button" class="btn-adm btn-adm-outline" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn-adm btn-adm-primary">
                            <i class="fa-solid fa-check"></i> Create Account
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
@endif

{{-- Edit staff --}}
@foreach ($staff as $member)
    @php
        $memberMap = $effectiveMaps[$member->id] ?? [];
        $overrideModes = [];
        foreach ($permissionKeys as $permission) {
            $state = $memberMap[$permission] ?? ['grant' => false, 'deny' => false];
            $overrideModes[$permission] = ! empty($state['deny']) ? 'deny' : (! empty($state['grant']) ? 'grant' : 'inherit');
        }
        $isSelf = $actorId && (int) $actorId === (int) $member->id;
        $matrixLocked = $isSelf && ! $isSuperAdmin;
    @endphp
    @if ($canEdit)
        <div class="modal fade" id="editStaff{{ $member->id }}" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered modal-xl adm-modal-xl">
                <div class="modal-content border-0" style="border-radius: 10px; box-shadow: 0 10px 30px rgba(0,0,0,0.12);">
                    <form action="{{ route('admin.staff.update', $member) }}" method="POST" data-rbac-staff-form data-submit-loading>
                        @csrf
                        @method('PUT')
                        <div class="modal-header py-3 px-4 border-bottom">
                            <h5 class="modal-title fw-bold font-16 text-dark mb-0">
                                <i class="fa-solid fa-user-pen me-1"></i> Edit {{ $member->name }}
                                @if ($member->role === 'super_admin')
                                    <span class="adm-badge adm-badge-danger ms-1">Super Admin</span>
                                @endif
                            </h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body p-4">
                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label class="form-label small fw-semibold text-dark">Full Name</label>
                                    <input type="text" name="name" class="form-control form-control-sm" value="{{ $member->name }}" required>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label small fw-semibold text-dark">Email Address</label>
                                    <input type="email" name="email" class="form-control form-control-sm" value="{{ $member->email }}" required>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label small fw-semibold text-dark">Role</label>
                                    <select name="role" class="form-select form-select-sm" data-rbac-role-select required @disabled($matrixLocked)>
                                        @foreach ($roles as $role)
                                            @php $def = $roleDefinitions[$role->key] ?? null; @endphp
                                            @if ($def && ($def['is_active'] || $member->role === $role->key))
                                                <option value="{{ $role->key }}" @selected($member->role === $role->key)>
                                                    {{ $def['name'] }}{{ $def['is_active'] ? '' : ' (inactive)' }}
                                                </option>
                                            @endif
                                        @endforeach
                                    </select>
                                    @if ($matrixLocked)
                                        <input type="hidden" name="role" value="{{ $member->role }}">
                                    @endif
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label small fw-semibold text-dark">New Password <span class="text-muted font-11">(Leave blank to keep)</span></label>
                                    <input type="password" name="password" class="form-control form-control-sm" minlength="8" placeholder="••••••••">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label small fw-semibold text-dark">Data access scope</label>
                                    <select name="data_scope" class="form-select form-select-sm" data-rbac-scope-select @disabled($matrixLocked)>
                                        <option value="">Use role default</option>
                                        @foreach ($dataScopes as $scopeKey => $scopeLabel)
                                            <option value="{{ $scopeKey }}" @selected(($member->data_scope ?? '') === $scopeKey)>{{ $scopeLabel }}</option>
                                        @endforeach
                                    </select>
                                    <div class="rbac-muted mt-1" data-rbac-scope-hint></div>
                                </div>
                                <div class="col-12">
                                    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
                                        <div>
                                            <div class="small fw-semibold text-dark">Permission overrides</div>
                                            <div class="rbac-muted">
                                                @if ($matrixLocked)
                                                    You cannot change your own role or permissions.
                                                @else
                                                    Inherit uses the role's permissions. Grant adds access, Deny removes access. Deny wins over Grant.
                                                @endif
                                            </div>
                                        </div>
                                        @if (! $matrixLocked)
                                            <button type="button" class="btn-adm btn-adm-outline btn-sm" data-rbac-reset>
                                                <i class="fa-solid fa-rotate-left"></i> Reset overrides
                                            </button>
                                        @endif
                                    </div>
                                    @include('backend.staff._staff_matrix', [
                                        'matrixKey' => 'edit-staff-' . $member->id,
                                        'overrides' => $overrideModes,
                                        'matrixDisabled' => $matrixLocked,
                                    ])
                                </div>
                                <div class="col-12">
                                    <div class="rbac-preview" data-rbac-preview>
                                        <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                                            <strong class="small text-dark">Effective access preview</strong>
                                            <span class="small text-muted" data-rbac-preview-count></span>
                                        </div>
                                        <div class="rbac-muted mt-1">Shows what this account will be able to do before you save.</div>
                                        <div class="d-flex flex-wrap gap-1 mt-2" data-rbac-preview-chips></div>
                                        <div class="rbac-muted mt-2" data-rbac-preview-overrides></div>
                                    </div>
                                </div>
                                <div class="col-12">
                                    <label class="form-check d-flex align-items-center gap-2 m-0" style="font-size: 13px; cursor: pointer;">
                                        <input class="form-check-input m-0" type="checkbox" name="is_active" value="1" @checked($member->is_active) @disabled($isSelf)>
                                        <span class="fw-semibold text-dark">Account is active and can sign in</span>
                                        @if ($isSelf)
                                            <span class="rbac-muted">(You cannot deactivate your own account)</span>
                                        @endif
                                    </label>
                                </div>
                            </div>
                        </div>
                        <div class="modal-footer py-2.5 px-4 border-top">
                            <button type="button" class="btn-adm btn-adm-outline" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn-adm btn-adm-primary">
                                <i class="fa-solid fa-check"></i> Save Changes
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    @endif
@endforeach
@endsection

@section('extra_js')
<script>
    (function () {
        var roleDefinitions = @json($roleDefinitions);
        var permissionKeys = @json($permissionKeys);
        var catalog = @json($catalog);

        function updatePreview(form) {
            var roleSelect = form.querySelector('[data-rbac-role-select]');
            var preview = form.querySelector('[data-rbac-preview]');
            if (!roleSelect || !preview) return;

            var roleKey = roleSelect.value;
            var roleDef = roleDefinitions[roleKey] || { permissions: [], data_scope: 'all', name: roleKey };
            var rolePermissions = roleDef.permissions || [];
            var overrideSelects = form.querySelectorAll('.rbac-override-select');

            var effective = [];
            var sourceByPermission = {};
            var grantCount = 0;
            var denyCount = 0;

            overrideSelects.forEach(function (select) {
                var permission = select.dataset.permission;
                var mode = select.value;
                var inRole = rolePermissions.indexOf(permission) !== -1;
                var allowed = inRole;
                var source = inRole ? 'role' : 'none';

                if (mode === 'grant') {
                    allowed = true;
                    source = 'grant';
                    grantCount++;
                } else if (mode === 'deny') {
                    allowed = false;
                    source = 'deny';
                    denyCount++;
                }

                sourceByPermission[permission] = source;
                if (allowed) {
                    effective.push(permission);
                }
            });

            var chips = preview.querySelector('[data-rbac-preview-chips]');
            var countEl = preview.querySelector('[data-rbac-preview-count]');
            var overridesEl = preview.querySelector('[data-rbac-preview-overrides]');
            chips.innerHTML = '';

            if (effective.length === 0) {
                var none = document.createElement('span');
                none.className = 'rbac-chip rbac-chip-none';
                none.textContent = 'No permissions';
                chips.appendChild(none);
            } else {
                effective.forEach(function (permission) {
                    var chip = document.createElement('span');
                    var source = sourceByPermission[permission];
                    chip.className = 'rbac-chip ' + (source === 'grant' ? 'rbac-chip-grant' : 'rbac-chip-role');
                    chip.textContent = (catalog[permission] || permission) + (source === 'grant' ? ' • grant' : ' • role');
                    chip.title = source === 'grant' ? 'Granted by individual override' : 'Inherited from role';
                    chips.appendChild(chip);
                });
            }

            countEl.textContent = effective.length + ' of ' + permissionKeys.length + ' actions effective';

            var overrideSummary = [];
            if (grantCount > 0) overrideSummary.push(grantCount + ' granted override(s)');
            if (denyCount > 0) overrideSummary.push(denyCount + ' denied override(s)');
            overridesEl.textContent = overrideSummary.length
                ? 'Override summary: ' + overrideSummary.join(', ') + '. Denied permissions stay blocked even if granted.'
                : 'No individual overrides applied — using role permissions only.';

            var scopeHint = form.querySelector('[data-rbac-scope-hint]');
            if (scopeHint) {
                var scopeLabel = roleDef.data_scope === 'own' ? 'Own records only' : 'All records';
                scopeHint.textContent = 'Role default: ' + scopeLabel;
            }
        }

        document.querySelectorAll('[data-rbac-staff-form]').forEach(function (form) {
            var roleSelect = form.querySelector('[data-rbac-role-select]');
            if (roleSelect) {
                roleSelect.addEventListener('change', function () { updatePreview(form); });
            }
            form.querySelectorAll('.rbac-override-select').forEach(function (select) {
                select.addEventListener('change', function () { updatePreview(form); });
            });
            var resetBtn = form.querySelector('[data-rbac-reset]');
            if (resetBtn) {
                resetBtn.addEventListener('click', function () {
                    form.querySelectorAll('.rbac-override-select').forEach(function (select) {
                        select.value = 'inherit';
                    });
                    updatePreview(form);
                });
            }
            updatePreview(form);
        });

        document.querySelectorAll('form[data-submit-loading]').forEach(function (form) {
            form.addEventListener('submit', function () {
                var button = form.querySelector('button[type="submit"]');
                if (!button) return;
                button.classList.add('is-loading');
                button.disabled = true;
                var icon = button.querySelector('i');
                if (icon) {
                    icon.className = 'fa-solid fa-spinner fa-spin';
                }
            });
        });
    })();
</script>
@endsection
