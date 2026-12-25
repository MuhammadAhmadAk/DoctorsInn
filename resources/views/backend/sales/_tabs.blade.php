@php
    $tabAdmin = session('admin_user', []);
    $tabIsSuper = ! empty($tabAdmin['is_super_admin']) || ($tabAdmin['role_key'] ?? '') === 'super_admin';
    $tabPermissions = app(\App\Services\PermissionService::class)->expand((array) ($tabAdmin['permissions'] ?? []));
    $tabCan = fn (string $permission) => $tabIsSuper || in_array($permission, $tabPermissions, true);
@endphp

<div class="adm-card mb-4">
    <div class="adm-card-body py-2">
        <ul class="nav nav-pills gap-2 flex-wrap">
            @if ($tabCan('sales_agents.view'))
            <li class="nav-item">
                <a class="nav-link {{ request()->routeIs('admin.sales.index') || request()->routeIs('admin.sales.agents.*') ? 'active' : '' }}"
                    href="{{ route('admin.sales.index') }}" style="font-size: 12.5px; padding: 7px 14px;">
                    <i class="fa-solid fa-user-tie me-1"></i> Agents
                </a>
            </li>
            @endif
            @if ($tabCan('coupons.view'))
            <li class="nav-item">
                <a class="nav-link {{ request()->routeIs('admin.sales.coupons*') ? 'active' : '' }}"
                    href="{{ route('admin.sales.coupons') }}" style="font-size: 12.5px; padding: 7px 14px;">
                    <i class="fa-solid fa-receipt me-1"></i> Coupons
                </a>
            </li>
            @endif
            @if ($tabCan('commissions.view'))
            <li class="nav-item">
                <a class="nav-link {{ request()->routeIs('admin.sales.commissions*') ? 'active' : '' }}"
                    href="{{ route('admin.sales.commissions') }}" style="font-size: 12.5px; padding: 7px 14px;">
                    <i class="fa-solid fa-sack-dollar me-1"></i> Commissions &amp; Payouts
                </a>
            </li>
            @endif
            @if ($tabCan('sales_reports.view'))
            <li class="nav-item">
                <a class="nav-link {{ request()->routeIs('admin.sales.reports*') ? 'active' : '' }}"
                    href="{{ route('admin.sales.reports') }}" style="font-size: 12.5px; padding: 7px 14px;">
                    <i class="fa-solid fa-chart-line me-1"></i> Reports
                </a>
            </li>
            @endif
        </ul>
    </div>
</div>

@foreach (['success' => '#10B981', 'error' => '#EF4444', 'warning' => '#F59E0B'] as $flashKey => $flashColor)
    @if (session($flashKey))
        <div class="alert d-flex align-items-center gap-2 py-2 px-3 mb-3 border-0 rounded-3 text-white" style="background: {{ $flashColor }}; font-size: 12.5px;">
            <i class="fa-solid fa-circle-info"></i>
            <span>{{ session($flashKey) }}</span>
        </div>
    @endif
@endforeach

@if ($errors->any())
    <div class="alert alert-danger py-2 px-3 mb-3" style="font-size: 12.5px;">
        <div class="fw-semibold mb-1">Please fix the following:</div>
        <ul class="mb-0 ps-3">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    </div>
@endif
