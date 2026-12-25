@extends('backend.layouts.master')

@section('title', 'Sales Agents')

@section('content')
<div class="page-header sales-page-header">
    <div>
        <h1 class="page-title">Sales &amp; Agents</h1>
        <p class="page-subtitle">Manage sales agents, coupon attribution and agent performance.</p>
    </div>
    <div class="page-actions">
        <form action="{{ route('admin.sales.index') }}" method="GET" class="d-flex align-items-center gap-2">
            <input type="text" name="search" value="{{ $search }}" class="form-control form-control-sm"
                placeholder="Agent name, email or phone…" style="min-width: 220px;">
            <select name="status" class="form-select form-select-sm" style="min-width: 130px;">
                <option value="">All statuses</option>
                <option value="active" @selected($status === 'active')>Active</option>
                <option value="inactive" @selected($status === 'inactive')>Inactive</option>
            </select>
            <button type="submit" class="btn-adm btn-adm-outline"><i class="fa-solid fa-magnifying-glass"></i></button>
            @if ($search !== '' || $status !== '')
                <a href="{{ route('admin.sales.index') }}" class="btn-adm btn-adm-outline" title="Clear filters"><i class="fa-solid fa-xmark"></i></a>
            @endif
        </form>
        @if ($canCreate)
            <button type="button" class="btn-adm btn-adm-primary" data-bs-toggle="modal" data-bs-target="#createAgentModal">
                <i class="fa-solid fa-user-plus"></i> Add Agent
            </button>
        @endif
    </div>
</div>

@include('backend.sales._tabs')

<div class="adm-card mb-4">
    <div class="adm-card-header">
        <h2 class="adm-card-title">
            <i class="fa-solid fa-user-tie text-primary"></i>
            Sales Agents ({{ number_format($agents->total()) }})
        </h2>
        <span class="adm-badge adm-badge-success">Live Database</span>
    </div>
    <div class="table-responsive">
        <table class="adm-table">
            <thead>
                <tr>
                    <th>Agent</th>
                    <th>Commission Rate</th>
                    <th>Coupons</th>
                    <th>Paid Sales</th>
                    <th>Paid Revenue</th>
                    <th>Pending Commission</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($agents as $agent)
                    @php $user = $agent->user; @endphp
                    <tr>
                        <td>
                            <div class="fw-bold text-dark">{{ $user->name ?? 'Deleted user' }}</div>
                            <div class="small text-muted">{{ $user->email ?? '—' }}</div>
                            @if ($user && $user->phone)
                                <div class="small text-muted">{{ $user->phone }}</div>
                            @endif
                        </td>
                        <td><span class="fw-bold text-dark">{{ rtrim(rtrim(number_format((float) $agent->commission_rate, 2), '0'), '.') }}%</span></td>
                        <td>
                            <span class="fw-bold text-dark">{{ $agent->coupons_count }}</span>
                            <span class="small text-muted">({{ $agent->active_coupons_count }} active)</span>
                        </td>
                        <td>{{ $agent->paid_sales_count }}</td>
                        <td><span class="fw-bold text-dark">Rs {{ number_format(((int) $agent->paid_revenue) / 100, 2) }}</span></td>
                        <td>Rs {{ number_format(((int) $agent->pending_commission_total) / 100, 2) }}</td>
                        <td>
                            @if ($agent->is_active && ($user->is_active ?? false))
                                <span class="adm-badge adm-badge-success">Active</span>
                            @else
                                <span class="adm-badge" style="background: #FEE2E2; color: #B91C1C;">Inactive</span>
                            @endif
                        </td>
                        <td>
                            <div class="d-flex gap-1 flex-wrap">
                                <a href="{{ route('admin.sales.agents.show', $agent) }}" class="btn-adm btn-adm-outline">
                                    <i class="fa-solid fa-eye"></i> View
                                </a>
                                @if ($canEdit)
                                    <button type="button" class="btn-adm btn-adm-outline edit-agent-btn"
                                        data-bs-toggle="modal" data-bs-target="#editAgentModal"
                                        data-action="{{ route('admin.sales.agents.update', $agent) }}"
                                        data-name="{{ $user->name ?? '' }}"
                                        data-email="{{ $user->email ?? '' }}"
                                        data-phone="{{ $user->phone ?? '' }}"
                                        data-rate="{{ $agent->commission_rate }}"
                                        data-active="{{ $agent->is_active ? '1' : '0' }}">
                                        <i class="fa-solid fa-pen"></i> Edit
                                    </button>
                                @endif
                                @if ($canActivate)
                                    <form action="{{ route('admin.sales.agents.toggle', $agent) }}" method="POST" onsubmit="return confirm('Toggle this agent\'s active status?');">
                                        @csrf
                                        <button type="submit" class="btn-adm btn-adm-outline" style="color: {{ $agent->is_active ? '#B45309' : '#059669' }}; border-color: {{ $agent->is_active ? '#FDE68A' : '#A7F3D0' }};">
                                            {{ $agent->is_active ? 'Deactivate' : 'Activate' }}
                                        </button>
                                    </form>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="text-center text-muted py-4">No sales agents match these filters.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($agents->hasPages())
        <div class="p-3 border-top">{{ $agents->links() }}</div>
    @endif
</div>

@if ($canCreate)
<div class="modal fade" id="createAgentModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" style="border-radius: 12px;">
            <form action="{{ route('admin.sales.agents.store') }}" method="POST">
                @csrf
                <div class="modal-header">
                    <h5 class="modal-title">Add Sales Agent</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Full Name</label>
                        <input type="text" name="name" class="form-control form-control-sm" required maxlength="120" value="{{ old('name') }}">
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Email</label>
                        <input type="email" name="email" class="form-control form-control-sm" required maxlength="190" value="{{ old('email') }}">
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Phone <span class="text-muted">(optional)</span></label>
                        <input type="text" name="phone" class="form-control form-control-sm" maxlength="30" value="{{ old('phone') }}">
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Password</label>
                        <input type="password" name="password" class="form-control form-control-sm" required minlength="8" autocomplete="new-password">
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Commission Rate (%)</label>
                        <input type="number" name="commission_rate" class="form-control form-control-sm" required min="0" max="100" step="0.01" value="{{ old('commission_rate', '10') }}">
                    </div>
                    <div class="form-check">
                        <input type="checkbox" name="is_active" value="1" class="form-check-input" id="createAgentActive" checked>
                        <label class="form-check-label small" for="createAgentActive">Active account</label>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn-adm btn-adm-outline" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn-adm btn-adm-primary"><i class="fa-solid fa-circle-plus"></i> Create Agent</button>
                </div>
            </form>
        </div>
    </div>
</div>
@endif

@if ($canEdit)
<div class="modal fade" id="editAgentModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" style="border-radius: 12px;">
            <form id="editAgentForm" method="POST" action="">
                @csrf
                @method('PUT')
                <div class="modal-header">
                    <h5 class="modal-title">Edit Sales Agent</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Full Name</label>
                        <input type="text" name="name" id="editAgentName" class="form-control form-control-sm" required maxlength="120">
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Email</label>
                        <input type="email" name="email" id="editAgentEmail" class="form-control form-control-sm" required maxlength="190">
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Phone <span class="text-muted">(optional)</span></label>
                        <input type="text" name="phone" id="editAgentPhone" class="form-control form-control-sm" maxlength="30">
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">New Password <span class="text-muted">(leave blank to keep current)</span></label>
                        <input type="password" name="password" class="form-control form-control-sm" minlength="8" autocomplete="new-password">
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Commission Rate (%)</label>
                        <input type="number" name="commission_rate" id="editAgentRate" class="form-control form-control-sm" required min="0" max="100" step="0.01">
                    </div>
                    <div class="form-check">
                        <input type="checkbox" name="is_active" value="1" class="form-check-input" id="editAgentActive">
                        <label class="form-check-label small" for="editAgentActive">Active account</label>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn-adm btn-adm-outline" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn-adm btn-adm-primary"><i class="fa-solid fa-check"></i> Save Changes</button>
                </div>
            </form>
        </div>
    </div>
</div>
@endif
@endsection

@section('extra_js')
@if ($canEdit)
<script>
    document.querySelectorAll('.edit-agent-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var form = document.getElementById('editAgentForm');
            form.action = btn.dataset.action;
            document.getElementById('editAgentName').value = btn.dataset.name || '';
            document.getElementById('editAgentEmail').value = btn.dataset.email || '';
            document.getElementById('editAgentPhone').value = btn.dataset.phone || '';
            document.getElementById('editAgentRate').value = btn.dataset.rate || '0';
            document.getElementById('editAgentActive').checked = btn.dataset.active === '1';
        });
    });
</script>
@endif
@endsection
