@extends('backend.layouts.master')

@section('title', 'Roles & Permissions')

@section('extra_css')
<style>
    .rbac-tabs .nav-link { border-radius: 8px; font-size: 12.5px; font-weight: 600; color: #475569; padding: 8px 14px; }
    .rbac-tabs .nav-link.active { background: #4F46E5; color: #fff; }
    .rbac-muted { font-size: 11px; color: #64748B; line-height: 1.35; }
    .rbac-matrix-wrap { border: 1px solid #E2E8F0; border-radius: 8px; overflow: auto; max-height: 470px; }
    .rbac-matrix { font-size: 12px; margin: 0; }
    .rbac-matrix thead th { background: #F8FAFC; color: #475569; font-weight: 600; font-size: 11px; position: sticky; top: 0; z-index: 2; white-space: nowrap; }
    .rbac-matrix td { vertical-align: middle; }
    .rbac-matrix .form-check-input { cursor: pointer; }
    .rbac-dash { color: #CBD5E1; }
    .rbac-preview { background: #F8FAFC; border: 1px solid #E2E8F0; border-radius: 8px; padding: 12px 14px; }
    .rbac-chip { display: inline-flex; align-items: center; gap: 4px; font-size: 11px; font-weight: 600; padding: 3px 7px; border-radius: 8px; border: 1px solid transparent; }
    .rbac-chip-role { background: #EEF2FF; color: #4338CA; border-color: #C7D2FE; }
    .rbac-chip-none { background: #F1F5F9; color: #64748B; border-color: #E2E8F0; }
    .rbac-chip-role-mini { background: #F1F5F9; color: #475569; border-color: #E2E8F0; font-size: 10px; padding: 2px 5px; }
    .rbac-role-card { border: 1px solid #E2E8F0; border-radius: 8px; padding: 14px; height: 100%; background: #fff; }
    .rbac-role-card.is-system { background: #FAFAFE; }
    .rbac-role-card .role-name { font-size: 14px; font-weight: 700; color: #0F172A; }
    .rbac-role-card .role-key { font-size: 11px; color: #64748B; font-family: monospace; }
    .rbac-role-card .role-desc { font-size: 12px; color: #475569; margin: 8px 0; min-height: 32px; }
    .rbac-role-stats { font-size: 11.5px; color: #475569; display: flex; gap: 10px; flex-wrap: wrap; margin-bottom: 10px; }
    .rbac-overview-table { font-size: 12px; margin: 0; }
    .rbac-overview-table th { background: #F8FAFC; font-size: 11px; color: #475569; white-space: nowrap; }
    .rbac-overview-table td { vertical-align: top; }
    .adm-modal-xl { max-width: 1080px; }
    #roleFormModal .modal-content > form { display: flex; flex-direction: column; flex: 1 1 auto; min-height: 0; }
    .btn-adm.is-loading { opacity: .75; pointer-events: none; }
</style>
@endsection

@section('content')
<div class="page-header flex-wrap gap-3">
    <div>
        <h1 class="page-title">Roles &amp; Permissions</h1>
        <p class="page-subtitle">Create custom staff roles, assign granular module/action permissions and control data visibility. Changes apply immediately to active sessions.</p>
    </div>
    <div class="page-actions d-flex align-items-center gap-2 flex-wrap">
        <a href="{{ route('admin.staff') }}" class="btn-adm btn-adm-outline">
            <i class="fa-solid fa-arrow-left"></i> Staff Access
        </a>
        @if ($canCreate)
            <button type="button" class="btn-adm btn-adm-primary" data-role-create>
                <i class="fa-solid fa-plus"></i> Add Role
            </button>
        @endif
    </div>
</div>

<ul class="nav nav-pills rbac-tabs mb-3">
    <li class="nav-item">
        <a class="nav-link" href="{{ route('admin.staff') }}"><i class="fa-solid fa-user-shield me-1"></i> Staff Members</a>
    </li>
    <li class="nav-item">
        <a class="nav-link active" href="{{ route('admin.roles') }}"><i class="fa-solid fa-user-lock me-1"></i> Roles &amp; Permissions</a>
    </li>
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

<div class="adm-card mb-4">
    <div class="adm-card-header flex-wrap gap-2">
        <h2 class="adm-card-title mb-0">
            <i class="fa-solid fa-user-tag text-primary"></i>
            Roles ({{ $roles->count() }})
        </h2>
        <span class="rbac-muted">System roles are protected. Custom roles can be edited, duplicated, activated/deactivated or deleted safely.</span>
    </div>
    <div class="p-3">
        <div class="row g-3">
            @foreach ($roles as $role)
                @php
                    $def = $definitions[$role->key] ?? null;
                    $isSystem = $def['is_system'] ?? false;
                    $isActive = $def['is_active'] ?? true;
                    $perms = $def['permissions'] ?? [];
                    $scope = $def['data_scope'] ?? 'all';
                    $staffCount = $def['staff_count'] ?? 0;
                    $moduleSummary = [];
                    foreach ($perms as $permission) {
                        $moduleKey = explode('.', $permission)[0];
                        $moduleSummary[$moduleKey] = $modules[$moduleKey]['label'] ?? ucfirst($moduleKey);
                    }
                @endphp
                <div class="col-xl-4 col-md-6">
                    <div class="rbac-role-card {{ $isSystem ? 'is-system' : '' }}">
                        <div class="d-flex justify-content-between align-items-start gap-2">
                            <div>
                                <div class="role-name">{{ $role->name }}</div>
                                <div class="role-key">{{ $role->key }}</div>
                            </div>
                            <div class="d-flex flex-column gap-1 align-items-end">
                                @if ($isSystem)
                                    <span class="adm-badge adm-badge-primary"><i class="fa-solid fa-lock me-1"></i>System</span>
                                @else
                                    <span class="adm-badge adm-badge-warning">Custom</span>
                                @endif
                                <span class="adm-badge {{ $isActive ? 'adm-badge-success' : 'adm-badge-danger' }}">
                                    {{ $isActive ? 'Active' : 'Inactive' }}
                                </span>
                            </div>
                        </div>

                        <p class="role-desc">{{ $role->description ?: 'No description provided.' }}</p>

                        <div class="rbac-role-stats">
                            <span><i class="fa-solid fa-users me-1"></i>{{ $staffCount }} staff</span>
                            <span><i class="fa-solid fa-key me-1"></i>{{ count($perms) === count($permissionKeys) && count($permissionKeys) > 0 ? 'Full access' : count($perms) . ' of ' . count($permissionKeys) . ' perms' }}</span>
                            <span><i class="fa-solid fa-database me-1"></i>{{ $dataScopes[$scope] ?? $scope }}</span>
                        </div>

                        <div class="d-flex flex-wrap gap-1 mb-3">
                            @forelse (array_slice($moduleSummary, 0, 6) as $label)
                                <span class="rbac-chip rbac-chip-role-mini">{{ $label }}</span>
                            @empty
                                <span class="rbac-chip rbac-chip-none">No permissions</span>
                            @endforelse
                            @if (count($moduleSummary) > 6)
                                <span class="rbac-chip rbac-chip-role-mini">+{{ count($moduleSummary) - 6 }} more</span>
                            @endif
                        </div>

                        <div class="d-flex flex-wrap gap-2">
                            @if ($isSystem)
                                <span class="rbac-muted"><i class="fa-solid fa-shield-halved me-1"></i>Protected system role — cannot be edited or deleted.</span>
                                @if ($canCreate)
                                    <button type="button" class="btn-adm btn-adm-outline btn-adm-sm ms-auto"
                                        data-role-duplicate
                                        data-name="{{ $role->name }} (Copy)"
                                        data-action="{{ route('admin.roles.duplicate', $role) }}">
                                        <i class="fa-solid fa-copy"></i> Duplicate
                                    </button>
                                @endif
                            @else
                                @if ($canEdit)
                                    <button type="button" class="btn-adm btn-adm-outline btn-adm-sm"
                                        data-role-edit
                                        data-id="{{ $role->id }}"
                                        data-key="{{ $role->key }}"
                                        data-name="{{ $role->name }}"
                                        data-description="{{ $role->description }}"
                                        data-data-scope="{{ $scope }}"
                                        data-is-active="{{ $isActive ? '1' : '0' }}"
                                        data-permissions='@json($perms)'
                                        data-action="{{ route('admin.roles.update', $role) }}">
                                        <i class="fa-solid fa-pen"></i> Edit
                                    </button>
                                @endif
                                @if ($canCreate)
                                    <button type="button" class="btn-adm btn-adm-outline btn-adm-sm"
                                        data-role-duplicate
                                        data-name="{{ $role->name }} (Copy)"
                                        data-action="{{ route('admin.roles.duplicate', $role) }}">
                                        <i class="fa-solid fa-copy"></i> Duplicate
                                    </button>
                                @endif
                                @if ($canEdit)
                                    <form action="{{ route('admin.roles.toggle', $role) }}" method="POST" class="d-inline"
                                        onsubmit="return confirm('{{ $isActive ? 'Deactivate' : 'Activate' }} role {{ addslashes($role->name) }}? {{ $isActive ? 'Staff assigned to this role will be signed out immediately.' : 'Staff assigned to this role regain access immediately.' }}');">
                                        @csrf
                                        <button type="submit" class="btn-adm btn-adm-outline btn-adm-sm">
                                            <i class="fa-solid fa-power-off"></i> {{ $isActive ? 'Deactivate' : 'Activate' }}
                                        </button>
                                    </form>
                                @endif
                                @if ($canDelete)
                                    <button type="button" class="btn-adm btn-adm-outline btn-adm-sm text-danger"
                                        data-role-delete
                                        data-id="{{ $role->id }}"
                                        data-key="{{ $role->key }}"
                                        data-name="{{ $role->name }}"
                                        data-staff-count="{{ $staffCount }}"
                                        data-action="{{ route('admin.roles.destroy', $role) }}">
                                        <i class="fa-solid fa-trash"></i> Delete
                                    </button>
                                @endif
                            @endif
                        </div>
                    </div>
                </div>
            @endforeach
        </div>
    </div>
</div>

<div class="adm-card">
    <div class="adm-card-header flex-wrap gap-2">
        <h2 class="adm-card-title mb-0">
            <i class="fa-solid fa-table-cells text-primary"></i>
            Generated Permission Matrix
        </h2>
        <span class="rbac-muted">Built automatically from the centralized permission definitions. Each cell shows which roles currently hold that permission.</span>
    </div>
    <div class="table-responsive">
        <table class="table table-sm align-middle rbac-overview-table">
            <thead>
                <tr>
                    <th style="min-width: 200px;">Module</th>
                    @foreach ($actionColumns as $columnKey => $columnLabel)
                        <th>{{ $columnLabel }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach ($modules as $moduleKey => $module)
                    <tr>
                        <td>
                            <div class="fw-semibold text-dark">{{ $module['label'] ?? ucfirst($moduleKey) }}</div>
                            <div class="rbac-muted">{{ $module['description'] ?? '' }}</div>
                        </td>
                        @foreach ($actionColumns as $columnKey => $columnLabel)
                            <td>
                                @if (array_key_exists($columnKey, $module['actions'] ?? []))
                                    @php
                                        $permission = $moduleKey . '.' . $columnKey;
                                        $holdingRoles = [];
                                        foreach ($definitions as $roleKey => $roleDef) {
                                            if (in_array($permission, $roleDef['permissions'], true)) {
                                                $holdingRoles[] = $roleDef['name'];
                                            }
                                        }
                                    @endphp
                                    <div class="d-flex flex-wrap gap-1">
                                        @forelse ($holdingRoles as $holderName)
                                            <span class="rbac-chip rbac-chip-role-mini">{{ $holderName }}</span>
                                        @empty
                                            <span class="rbac-dash">—</span>
                                        @endforelse
                                    </div>
                                    <div class="rbac-muted mt-1">{{ $catalog[$permission] ?? '' }}</div>
                                @else
                                    <span class="rbac-dash">—</span>
                                @endif
                            </td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>

{{-- Create / Edit role modal --}}
<div class="modal fade" id="roleFormModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <form id="roleForm" method="POST" action="{{ route('admin.roles.store') }}" data-role-form data-submit-loading>
                @csrf
                <input type="hidden" name="_method" value="POST" data-role-method>
                <div class="modal-header">
                    <h5 class="modal-title" data-role-modal-title>Add Role</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3 mb-3">
                        <div class="col-md-4">
                            <label class="form-label">Role name <span class="text-danger">*</span></label>
                            <input type="text" name="name" class="form-control form-control-sm" maxlength="100" required data-role-name-input>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Role key</label>
                            <input type="text" name="key" class="form-control form-control-sm" maxlength="60"
                                pattern="[a-z][a-z0-9_]*" placeholder="auto-generated if empty" data-role-key-input>
                            <div class="rbac-muted mt-1" data-role-key-help>Lowercase letters, numbers and underscores. Leave empty to generate from the name.</div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Data access scope</label>
                            <select name="data_scope" class="form-select form-select-sm" data-role-scope-select>
                                @foreach ($dataScopes as $scopeKey => $scopeLabel)
                                    <option value="{{ $scopeKey }}">{{ $scopeLabel }}</option>
                                @endforeach
                            </select>
                            <div class="rbac-muted mt-1">"Own records only" restricts content and course-linked records to records created by the assigned staff member.</div>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Description</label>
                        <textarea name="description" class="form-control form-control-sm" rows="2" maxlength="500"
                            placeholder="What is this role responsible for?" data-role-description-input></textarea>
                    </div>
                    <div class="form-check form-switch mb-3">
                        <input type="hidden" name="is_active" value="0">
                        <input type="checkbox" name="is_active" value="1" class="form-check-input" id="roleIsActive" checked data-role-active-input>
                        <label class="form-check-label" for="roleIsActive" style="font-size: 12.5px;">Role is active (can be assigned to staff)</label>
                    </div>

                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <label class="form-label mb-0">Permissions</label>
                        <div class="d-flex gap-2">
                            <button type="button" class="btn-adm btn-adm-outline btn-adm-sm" data-role-select-all>Select all</button>
                            <button type="button" class="btn-adm btn-adm-outline btn-adm-sm" data-role-clear-all>Clear</button>
                        </div>
                    </div>
                    <div class="table-responsive rbac-matrix-wrap mb-3">
                        <table class="table table-sm align-middle mb-0 rbac-matrix">
                            <thead>
                                <tr>
                                    <th style="min-width: 190px;">Module</th>
                                    @foreach ($actionColumns as $columnKey => $columnLabel)
                                        <th class="text-center">{{ $columnLabel }}</th>
                                    @endforeach
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($modules as $moduleKey => $module)
                                    <tr>
                                        <td>
                                            <div class="fw-semibold text-dark">{{ $module['label'] ?? ucfirst($moduleKey) }}</div>
                                            <div class="rbac-muted">{{ $module['description'] ?? '' }}</div>
                                        </td>
                                        @foreach ($actionColumns as $columnKey => $columnLabel)
                                            <td class="text-center">
                                                @if (array_key_exists($columnKey, $module['actions'] ?? []))
                                                    @php
                                                        $permission = $moduleKey . '.' . $columnKey;
                                                    @endphp
                                                    <input type="checkbox" class="form-check-input role-perm-checkbox"
                                                        name="permissions[]" value="{{ $permission }}"
                                                        id="perm-{{ $moduleKey }}-{{ $columnKey }}"
                                                        aria-label="{{ $catalog[$permission] ?? $permission }}"
                                                        title="{{ $catalog[$permission] ?? $permission }}">
                                                @else
                                                    <span class="rbac-dash">—</span>
                                                @endif
                                            </td>
                                        @endforeach
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <div class="rbac-preview">
                        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                            <strong style="font-size: 12.5px;">Effective role access preview</strong>
                            <span class="rbac-muted" data-role-preview-count>0 of {{ count($permissionKeys) }} actions selected</span>
                        </div>
                        <div class="d-flex flex-wrap gap-1 mb-2" data-role-preview-chips></div>
                        <div class="rbac-muted" data-role-preview-scope></div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn-adm btn-adm-outline" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn-adm btn-adm-primary" data-role-submit>
                        <i class="fa-solid fa-floppy-disk"></i> <span data-role-submit-label>Create Role</span>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

{{-- Duplicate role modal --}}
@if ($canCreate)
<div class="modal fade" id="duplicateRoleModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <form id="duplicateRoleForm" method="POST" action="" data-submit-loading>
                @csrf
                <div class="modal-header">
                    <h5 class="modal-title">Duplicate Role</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="rbac-muted mb-3">The new role starts with the same permissions and data scope as the source role. You can edit it afterwards.</p>
                    <div class="mb-3">
                        <label class="form-label">New role name</label>
                        <input type="text" name="name" class="form-control form-control-sm" maxlength="100" required data-duplicate-name-input>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">New role key</label>
                        <input type="text" name="key" class="form-control form-control-sm" maxlength="60"
                            pattern="[a-z][a-z0-9_]*" placeholder="auto-generated if empty">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn-adm btn-adm-outline" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn-adm btn-adm-primary">
                        <i class="fa-solid fa-copy"></i> Duplicate Role
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
@endif

{{-- Delete role modal --}}
@if ($canDelete)
<div class="modal fade" id="deleteRoleModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <form id="deleteRoleForm" method="POST" action="" data-submit-loading>
                @csrf
                <input type="hidden" name="_method" value="DELETE">
                <div class="modal-header">
                    <h5 class="modal-title">Delete Role</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="mb-3" style="font-size: 13px;">
                        Delete role <strong data-delete-role-name></strong>? This action cannot be undone.
                    </p>
                    <div data-delete-reassign-wrap class="d-none">
                        <div class="alert alert-warning rounded-3 py-2 px-3" style="font-size: 12px;">
                            <i class="fa-solid fa-triangle-exclamation me-1"></i>
                            This role is assigned to <strong data-delete-staff-count>0</strong> staff member(s).
                            Choose a replacement role; those staff will be moved safely before this role is deleted.
                        </div>
                        <label class="form-label">Replacement role <span class="text-danger">*</span></label>
                        <select name="reassign_role" class="form-select form-select-sm" data-delete-reassign-select>
                            <option value="">Select replacement role…</option>
                            @foreach ($roles as $role)
                                <option value="{{ $role->key }}">{{ $role->name }}</option>
                            @endforeach
                        </select>
                        <div class="rbac-muted mt-1">Inactive or incompatible roles are rejected by the server.</div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn-adm btn-adm-outline" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn-adm btn-adm-primary" style="background: #EF4444; border-color: #EF4444;">
                        <i class="fa-solid fa-trash"></i> Delete Role
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
@endif
@endsection

@section('extra_js')
<script>
(function () {
    var modules = @json($modules);
    var actionColumns = @json($actionColumns);
    var permissionKeys = @json($permissionKeys);
    var catalog = @json($catalog);
    var dataScopes = @json($dataScopes);

    var formModalEl = document.getElementById('roleFormModal');
    var roleForm = document.getElementById('roleForm');
    var formModal = formModalEl && window.bootstrap ? new bootstrap.Modal(formModalEl) : null;

    if (roleForm) {
        var nameInput = roleForm.querySelector('[data-role-name-input]');
        var keyInput = roleForm.querySelector('[data-role-key-input]');
        var keyHelp = roleForm.querySelector('[data-role-key-help]');
        var descriptionInput = roleForm.querySelector('[data-role-description-input]');
        var scopeSelect = roleForm.querySelector('[data-role-scope-select]');
        var activeInput = roleForm.querySelector('[data-role-active-input]');
        var methodInput = roleForm.querySelector('[data-role-method]');
        var modalTitle = roleForm.querySelector('[data-role-modal-title]');
        var submitLabel = roleForm.querySelector('[data-role-submit-label]');
        var previewChips = roleForm.querySelector('[data-role-preview-chips]');
        var previewCount = roleForm.querySelector('[data-role-preview-count]');
        var previewScope = roleForm.querySelector('[data-role-preview-scope]');
        var checkboxes = Array.prototype.slice.call(roleForm.querySelectorAll('.role-perm-checkbox'));

        var setMode = function (mode, role) {
            if (mode === 'create') {
                roleForm.action = @json(route('admin.roles.store'));
                methodInput.value = 'POST';
                modalTitle.textContent = 'Add Role';
                submitLabel.textContent = 'Create Role';
                nameInput.value = '';
                keyInput.value = '';
                keyInput.readOnly = false;
                keyInput.required = false;
                if (keyHelp) keyHelp.textContent = 'Lowercase letters, numbers and underscores. Leave empty to generate from the name.';
                descriptionInput.value = '';
                scopeSelect.value = 'all';
                activeInput.checked = true;
                checkboxes.forEach(function (cb) { cb.checked = false; });
            } else {
                roleForm.action = role.dataset.action;
                methodInput.value = 'PUT';
                modalTitle.textContent = 'Edit Role: ' + role.dataset.name;
                submitLabel.textContent = 'Save Changes';
                nameInput.value = role.dataset.name || '';
                keyInput.value = role.dataset.key || '';
                keyInput.readOnly = true;
                keyInput.required = false;
                if (keyHelp) keyHelp.textContent = 'Role key is permanent and cannot be changed after creation.';
                descriptionInput.value = role.dataset.description || '';
                scopeSelect.value = role.dataset.dataScope || 'all';
                activeInput.checked = role.dataset.isActive === '1';
                var selected = [];
                try { selected = JSON.parse(role.dataset.permissions || '[]'); } catch (e) { selected = []; }
                checkboxes.forEach(function (cb) { cb.checked = selected.indexOf(cb.value) !== -1; });
            }
            updatePreview();
        };

        var updatePreview = function () {
            var selected = checkboxes.filter(function (cb) { return cb.checked; }).map(function (cb) { return cb.value; });
            previewChips.innerHTML = '';

            if (selected.length === 0) {
                var none = document.createElement('span');
                none.className = 'rbac-chip rbac-chip-none';
                none.textContent = 'No permissions selected';
                previewChips.appendChild(none);
            } else {
                selected.forEach(function (permission) {
                    var chip = document.createElement('span');
                    chip.className = 'rbac-chip rbac-chip-role';
                    chip.textContent = catalog[permission] || permission;
                    chip.title = permission;
                    previewChips.appendChild(chip);
                });
            }

            previewCount.textContent = selected.length + ' of ' + permissionKeys.length + ' actions selected';
            previewScope.textContent = 'Data scope: ' + (dataScopes[scopeSelect.value] || scopeSelect.value)
                + '. Effective access = selected permissions, filtered by this data scope.';
        };

        roleForm.addEventListener('change', function (event) {
            if (event.target.classList.contains('role-perm-checkbox') || event.target === scopeSelect) {
                updatePreview();
            }
        });

        var selectAllBtn = roleForm.querySelector('[data-role-select-all]');
        if (selectAllBtn) {
            selectAllBtn.addEventListener('click', function () {
                checkboxes.forEach(function (cb) { cb.checked = true; });
                updatePreview();
            });
        }

        var clearAllBtn = roleForm.querySelector('[data-role-clear-all]');
        if (clearAllBtn) {
            clearAllBtn.addEventListener('click', function () {
                checkboxes.forEach(function (cb) { cb.checked = false; });
                updatePreview();
            });
        }

        document.querySelectorAll('[data-role-create]').forEach(function (button) {
            button.addEventListener('click', function () {
                setMode('create');
                if (formModal) formModal.show();
            });
        });

        document.querySelectorAll('[data-role-edit]').forEach(function (button) {
            button.addEventListener('click', function () {
                setMode('edit', button);
                if (formModal) formModal.show();
            });
        });

        updatePreview();
    }

    var duplicateModalEl = document.getElementById('duplicateRoleModal');
    var duplicateModal = duplicateModalEl && window.bootstrap ? new bootstrap.Modal(duplicateModalEl) : null;
    var duplicateForm = document.getElementById('duplicateRoleForm');
    if (duplicateForm) {
        document.querySelectorAll('[data-role-duplicate]').forEach(function (button) {
            button.addEventListener('click', function () {
                duplicateForm.action = button.dataset.action;
                var nameField = duplicateForm.querySelector('[data-duplicate-name-input]');
                if (nameField) nameField.value = button.dataset.name || '';
                var keyField = duplicateForm.querySelector('input[name="key"]');
                if (keyField) keyField.value = '';
                if (duplicateModal) duplicateModal.show();
            });
        });
    }

    var deleteModalEl = document.getElementById('deleteRoleModal');
    var deleteModal = deleteModalEl && window.bootstrap ? new bootstrap.Modal(deleteModalEl) : null;
    var deleteForm = document.getElementById('deleteRoleForm');
    if (deleteForm) {
        var deleteName = deleteForm.querySelector('[data-delete-role-name]');
        var reassignWrap = deleteForm.querySelector('[data-delete-reassign-wrap]');
        var reassignSelect = deleteForm.querySelector('[data-delete-reassign-select]');
        var countLabel = deleteForm.querySelector('[data-delete-staff-count]');

        document.querySelectorAll('[data-role-delete]').forEach(function (button) {
            button.addEventListener('click', function () {
                var staffCount = parseInt(button.dataset.staffCount || '0', 10);
                deleteForm.action = button.dataset.action;
                deleteName.textContent = button.dataset.name || '';
                countLabel.textContent = staffCount;

                if (staffCount > 0) {
                    reassignWrap.classList.remove('d-none');
                    reassignSelect.required = true;
                    reassignSelect.value = '';
                    var deleteOption = reassignSelect.querySelector('option[value="' + (button.dataset.key || '') + '"]');
                    Array.prototype.slice.call(reassignSelect.options).forEach(function (option) {
                        if (option.value === '') return;
                        var currentKey = button.dataset.key || '';
                        option.disabled = option.value === currentKey;
                    });
                } else {
                    reassignWrap.classList.add('d-none');
                    reassignSelect.required = false;
                    reassignSelect.value = '';
                }
                if (deleteModal) deleteModal.show();
            });
        });
    }

    document.querySelectorAll('form[data-submit-loading]').forEach(function (form) {
        form.addEventListener('submit', function () {
            var button = form.querySelector('button[type="submit"]');
            if (!button) return;
            button.classList.add('is-loading');
            button.disabled = true;
            var icon = button.querySelector('i');
            if (icon) icon.className = 'fa-solid fa-spinner fa-spin';
        });
    });
})();
</script>
@endsection
