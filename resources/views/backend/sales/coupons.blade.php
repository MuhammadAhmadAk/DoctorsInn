@extends('backend.layouts.master')

@section('title', 'Coupons')

@section('content')
<div class="page-header sales-page-header">
    <div>
        <h1 class="page-title">Sales &amp; Agents</h1>
        <p class="page-subtitle">Create and manage coupon codes assigned to sales agents.</p>
    </div>
    <div class="page-actions">
        <form action="{{ route('admin.sales.coupons') }}" method="GET" class="d-flex align-items-center gap-2">
            <input type="text" name="search" value="{{ $search }}" class="form-control form-control-sm"
                placeholder="Coupon code…" style="min-width: 160px;">
            <select name="agent_id" class="form-select form-select-sm" style="min-width: 150px;">
                <option value="">All agents</option>
                @foreach ($agents as $agent)
                    <option value="{{ $agent->id }}" @selected($agentFilter === $agent->id)>{{ $agent->name() }}</option>
                @endforeach
            </select>
            <select name="status" class="form-select form-select-sm" style="min-width: 130px;">
                <option value="">All statuses</option>
                <option value="running" @selected($status === 'running')>Running</option>
                <option value="active" @selected($status === 'active')>Active</option>
                <option value="inactive" @selected($status === 'inactive')>Inactive</option>
                <option value="expired" @selected($status === 'expired')>Expired</option>
            </select>
            <button type="submit" class="btn-adm btn-adm-outline"><i class="fa-solid fa-magnifying-glass"></i></button>
            @if ($search !== '' || $agentFilter > 0 || $status !== '')
                <a href="{{ route('admin.sales.coupons') }}" class="btn-adm btn-adm-outline" title="Clear filters"><i class="fa-solid fa-xmark"></i></a>
            @endif
        </form>
        @if ($canManage)
            <button type="button" class="btn-adm btn-adm-primary" data-bs-toggle="modal" data-bs-target="#createCouponModal">
                <i class="fa-solid fa-plus"></i> Add Coupon
            </button>
        @endif
    </div>
</div>

@include('backend.sales._tabs')

<div class="adm-card mb-4">
    <div class="adm-card-header">
        <h2 class="adm-card-title">
            <i class="fa-solid fa-receipt text-primary"></i>
            Coupons ({{ number_format($coupons->total()) }})
        </h2>
    </div>
    <div class="table-responsive">
        <table class="adm-table">
            <thead>
                <tr>
                    <th>Code</th>
                    <th>Agent</th>
                    <th>Discount</th>
                    <th>Minimum Order</th>
                    <th>Validity</th>
                    <th>Usage</th>
                    <th>Per Student</th>
                    <th>Status</th>
                    @if ($canManage)
                        <th>Actions</th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @forelse ($coupons as $coupon)
                    @php
                        $expired = $coupon->expires_at && $coupon->expires_at->isPast();
                        $notStarted = $coupon->starts_at && $coupon->starts_at->isFuture();
                        $editDates = [
                            'starts_at' => $coupon->starts_at?->format('Y-m-d\TH:i'),
                            'expires_at' => $coupon->expires_at?->format('Y-m-d\TH:i'),
                        ];
                    @endphp
                    <tr>
                        <td><span class="fw-bold text-dark">{{ $coupon->code }}</span></td>
                        <td>{{ $coupon->salesAgent->name() ?? '—' }}</td>
                        <td>
                            <span class="fw-bold text-dark">{{ $coupon->valueLabel() }}</span>
                            @if ($coupon->max_discount_amount)
                                <div class="small text-muted">Max Rs {{ number_format((float) $coupon->max_discount_amount, 2) }}</div>
                            @endif
                        </td>
                        <td>
                            @if ($coupon->min_order_amount)
                                Rs {{ number_format((float) $coupon->min_order_amount, 2) }}
                            @else
                                —
                            @endif
                        </td>
                        <td>
                            <div class="small">{{ $coupon->starts_at ? $coupon->starts_at->format('d M Y') : 'Any time' }}</div>
                            <div class="small text-muted">to {{ $coupon->expires_at ? $coupon->expires_at->format('d M Y') : 'No expiry' }}</div>
                        </td>
                        <td>
                            <span class="fw-bold text-dark">{{ $coupon->redeemed_count }}</span>
                            @if ($coupon->usage_limit)
                                <span class="text-muted">/ {{ $coupon->usage_limit }}</span>
                            @endif
                            @if ($coupon->active_reserved_count > 0)
                                <div class="small text-muted">{{ $coupon->active_reserved_count }} in checkout</div>
                            @endif
                        </td>
                        <td>{{ $coupon->per_student_limit }}</td>
                        <td>
                            @if ($expired)
                                <span class="adm-badge" style="background: #FEE2E2; color: #B91C1C;">Expired</span>
                            @elseif (! $coupon->is_active)
                                <span class="adm-badge">Inactive</span>
                            @elseif ($notStarted)
                                <span class="adm-badge adm-badge-warning">Scheduled</span>
                            @else
                                <span class="adm-badge adm-badge-success">Active</span>
                            @endif
                        </td>
                        @if ($canManage)
                        <td>
                            <div class="d-flex gap-1 flex-wrap">
                                <button type="button" class="btn-adm btn-adm-outline edit-coupon-btn"
                                    data-bs-toggle="modal" data-bs-target="#editCouponModal"
                                    data-action="{{ route('admin.sales.coupons.update', $coupon) }}"
                                    data-agent="{{ $coupon->sales_agent_id }}"
                                    data-code="{{ $coupon->code }}"
                                    data-type="{{ $coupon->discount_type }}"
                                    data-value="{{ $coupon->value }}"
                                    data-min="{{ $coupon->min_order_amount }}"
                                    data-max="{{ $coupon->max_discount_amount }}"
                                    data-starts="{{ $editDates['starts_at'] }}"
                                    data-expires="{{ $editDates['expires_at'] }}"
                                    data-usage-limit="{{ $coupon->usage_limit }}"
                                    data-per-student="{{ $coupon->per_student_limit }}"
                                    data-active="{{ $coupon->is_active ? '1' : '0' }}">
                                    <i class="fa-solid fa-pen"></i> Edit
                                </button>
                                <form action="{{ route('admin.sales.coupons.toggle', $coupon) }}" method="POST">
                                    @csrf
                                    <button type="submit" class="btn-adm btn-adm-outline">
                                        {{ $coupon->is_active ? 'Deactivate' : 'Activate' }}
                                    </button>
                                </form>
                            </div>
                        </td>
                        @endif
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ $canManage ? 9 : 8 }}" class="text-center text-muted py-4">No coupons match these filters.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($coupons->hasPages())
        <div class="p-3 border-top">{{ $coupons->links() }}</div>
    @endif
</div>

@if ($canManage)
<div class="modal fade" id="createCouponModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content" style="border-radius: 12px;">
            <form action="{{ route('admin.sales.coupons.store') }}" method="POST">
                @csrf
                <div class="modal-header">
                    <h5 class="modal-title">Add Coupon</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Assigned Agent</label>
                            <select name="sales_agent_id" class="form-select form-select-sm" required>
                                <option value="">Select agent…</option>
                                @foreach ($agents as $agent)
                                    <option value="{{ $agent->id }}" @selected(old('sales_agent_id') == $agent->id)>{{ $agent->name() }} ({{ $agent->is_active ? 'Active' : 'Inactive' }})</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Coupon Code</label>
                            <input type="text" name="code" class="form-control form-control-sm" required maxlength="40"
                                pattern="[A-Za-z0-9_-]+" placeholder="e.g. ALI10" value="{{ old('code') }}">
                            <div class="form-text">Letters, numbers, underscore and dash only. Saved uppercase.</div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Discount Type</label>
                            <select name="discount_type" class="form-select form-select-sm" required>
                                <option value="percentage" @selected(old('discount_type') === 'percentage')>Percentage</option>
                                <option value="fixed" @selected(old('discount_type') === 'fixed')>Fixed amount (PKR)</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Value</label>
                            <input type="number" name="value" class="form-control form-control-sm" required min="0.01" step="0.01" value="{{ old('value') }}">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Minimum Order (PKR) <span class="text-muted">(optional)</span></label>
                            <input type="number" name="min_order_amount" class="form-control form-control-sm" min="0" step="0.01" value="{{ old('min_order_amount') }}">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Max Discount (PKR) <span class="text-muted">(optional, % only)</span></label>
                            <input type="number" name="max_discount_amount" class="form-control form-control-sm" min="0.01" step="0.01" value="{{ old('max_discount_amount') }}">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Starts At <span class="text-muted">(optional)</span></label>
                            <input type="datetime-local" name="starts_at" class="form-control form-control-sm" value="{{ old('starts_at') }}">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Expires At <span class="text-muted">(optional)</span></label>
                            <input type="datetime-local" name="expires_at" class="form-control form-control-sm" value="{{ old('expires_at') }}">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Total Usage Limit <span class="text-muted">(optional)</span></label>
                            <input type="number" name="usage_limit" class="form-control form-control-sm" min="1" step="1" value="{{ old('usage_limit') }}">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Per Student Limit</label>
                            <input type="number" name="per_student_limit" class="form-control form-control-sm" required min="1" max="1000" step="1" value="{{ old('per_student_limit', 1) }}">
                        </div>
                        <div class="col-12">
                            <div class="form-check">
                                <input type="checkbox" name="is_active" value="1" class="form-check-input" id="createCouponActive" checked>
                                <label class="form-check-label small" for="createCouponActive">Active coupon</label>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn-adm btn-adm-outline" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn-adm btn-adm-primary"><i class="fa-solid fa-circle-plus"></i> Create Coupon</button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal fade" id="editCouponModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content" style="border-radius: 12px;">
            <form id="editCouponForm" method="POST" action="">
                @csrf
                @method('PUT')
                <div class="modal-header">
                    <h5 class="modal-title">Edit Coupon</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Assigned Agent</label>
                            <select name="sales_agent_id" id="editCouponAgent" class="form-select form-select-sm" required>
                                @foreach ($agents as $agent)
                                    <option value="{{ $agent->id }}">{{ $agent->name() }} ({{ $agent->is_active ? 'Active' : 'Inactive' }})</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Coupon Code</label>
                            <input type="text" name="code" id="editCouponCode" class="form-control form-control-sm" required maxlength="40" pattern="[A-Za-z0-9_-]+">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Discount Type</label>
                            <select name="discount_type" id="editCouponType" class="form-select form-select-sm" required>
                                <option value="percentage">Percentage</option>
                                <option value="fixed">Fixed amount (PKR)</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Value</label>
                            <input type="number" name="value" id="editCouponValue" class="form-control form-control-sm" required min="0.01" step="0.01">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Minimum Order (PKR)</label>
                            <input type="number" name="min_order_amount" id="editCouponMin" class="form-control form-control-sm" min="0" step="0.01">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Max Discount (PKR)</label>
                            <input type="number" name="max_discount_amount" id="editCouponMax" class="form-control form-control-sm" min="0.01" step="0.01">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Starts At</label>
                            <input type="datetime-local" name="starts_at" id="editCouponStarts" class="form-control form-control-sm">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Expires At</label>
                            <input type="datetime-local" name="expires_at" id="editCouponExpires" class="form-control form-control-sm">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Total Usage Limit</label>
                            <input type="number" name="usage_limit" id="editCouponUsageLimit" class="form-control form-control-sm" min="1" step="1">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Per Student Limit</label>
                            <input type="number" name="per_student_limit" id="editCouponPerStudent" class="form-control form-control-sm" required min="1" max="1000" step="1">
                        </div>
                        <div class="col-12">
                            <div class="form-check">
                                <input type="checkbox" name="is_active" value="1" class="form-check-input" id="editCouponActive">
                                <label class="form-check-label small" for="editCouponActive">Active coupon</label>
                            </div>
                        </div>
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
@if ($canManage)
<script>
    document.querySelectorAll('.edit-coupon-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var d = btn.dataset;
            document.getElementById('editCouponForm').action = d.action;
            document.getElementById('editCouponAgent').value = d.agent || '';
            document.getElementById('editCouponCode').value = d.code || '';
            document.getElementById('editCouponType').value = d.type || 'percentage';
            document.getElementById('editCouponValue').value = d.value || '';
            document.getElementById('editCouponMin').value = d.min || '';
            document.getElementById('editCouponMax').value = d.max || '';
            document.getElementById('editCouponStarts').value = d.starts || '';
            document.getElementById('editCouponExpires').value = d.expires || '';
            document.getElementById('editCouponUsageLimit').value = d.usageLimit || '';
            document.getElementById('editCouponPerStudent').value = d.perStudent || '1';
            document.getElementById('editCouponActive').checked = d.active === '1';
        });
    });
</script>
@endif
@endsection
