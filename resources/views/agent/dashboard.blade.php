@extends('agent.layout')

@section('title', 'Sales Agent Dashboard')

@section('content')
<div class="page-header">
    <div>
        <h1 class="page-title">My Sales Dashboard</h1>
        <p class="page-subtitle">Your profile, assigned coupons, sales and commission earnings.</p>
    </div>
</div>

<div class="row g-3 mb-4">
    <div class="col-sm-6 col-xl-3">
        <div class="adm-card h-100"><div class="adm-card-body">
            <div class="small text-muted">My Profile</div>
            <div class="fw-bold text-dark" style="font-size: 15px;">{{ $agent->user->name }}</div>
            <div class="small text-muted">{{ $agent->user->email }}</div>
            @if ($agent->user->phone)
                <div class="small text-muted">{{ $agent->user->phone }}</div>
            @endif
            <div class="small text-muted mt-1">Commission rate: {{ rtrim(rtrim(number_format((float) $agent->commission_rate, 2), '0'), '.') }}% · {{ $agent->is_active ? 'Active' : 'Inactive' }}</div>
        </div></div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="adm-card h-100"><div class="adm-card-body">
            <div class="small text-muted">Successful Sales</div>
            <div class="fw-bold text-dark" style="font-size: 20px;">{{ $orderStats['orders_count'] }}</div>
            <div class="small text-muted">Collected: Rs {{ number_format($orderStats['revenue'] / 100, 2) }}</div>
        </div></div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="adm-card h-100"><div class="adm-card-body">
            <div class="small text-muted">Available Balance</div>
            <div class="fw-bold text-dark" style="font-size: 20px;">Rs {{ number_format($availableBalance / 100, 2) }}</div>
            <div class="small text-muted">Approved: Rs {{ number_format(($commissionTotals['approved']['amount'] ?? 0) / 100, 2) }} · Pending: Rs {{ number_format(($commissionTotals['pending']['amount'] ?? 0) / 100, 2) }}</div>
            @if ($adjustmentTotal > 0)
                <div class="small text-muted">Post-payout debits: Rs {{ number_format($adjustmentTotal / 100, 2) }}</div>
            @endif
        </div></div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="adm-card h-100"><div class="adm-card-body">
            <div class="small text-muted">Paid Commission</div>
            <div class="fw-bold text-dark" style="font-size: 20px;">Rs {{ number_format(($commissionTotals['paid']['amount'] ?? 0) / 100, 2) }}</div>
            <div class="small text-muted">Reversed: Rs {{ number_format(($commissionTotals['reversed']['amount'] ?? 0) / 100, 2) }}</div>
            @if ($adjustmentTotal > 0)
                <div class="small text-muted">Recoverable debits: Rs {{ number_format($adjustmentTotal / 100, 2) }}</div>
            @endif
        </div></div>
    </div>
</div>

<div class="row g-4">
    <div class="col-xl-6">
        <div class="adm-card h-100">
            <div class="adm-card-header">
                <h2 class="adm-card-title"><i class="fa-solid fa-receipt text-primary"></i> My Coupons ({{ $coupons->count() }})</h2>
            </div>
            <div class="table-responsive">
                <table class="adm-table">
                    <thead><tr><th>Code</th><th>Discount</th><th>Validity</th><th>Usage</th><th>Status</th></tr></thead>
                    <tbody>
                        @forelse ($coupons as $coupon)
                            @php $expired = $coupon->expires_at && $coupon->expires_at->isPast(); @endphp
                            <tr>
                                <td><span class="fw-bold text-dark">{{ $coupon->code }}</span></td>
                                <td>{{ $coupon->valueLabel() }}</td>
                                <td>
                                    <div class="small">{{ $coupon->starts_at ? $coupon->starts_at->format('d M Y') : 'Any time' }}</div>
                                    <div class="small text-muted">to {{ $coupon->expires_at ? $coupon->expires_at->format('d M Y') : 'No expiry' }}</div>
                                </td>
                                <td>{{ $coupon->redeemed_count }}@if ($coupon->usage_limit) / {{ $coupon->usage_limit }}@endif</td>
                                <td>
                                    @if ($expired)
                                        <span class="adm-badge" style="background: #FEE2E2; color: #B91C1C;">Expired</span>
                                    @elseif ($coupon->is_active)
                                        <span class="adm-badge adm-badge-success">Active</span>
                                    @else
                                        <span class="adm-badge">Inactive</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="text-center text-muted py-3">No coupons assigned to you yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-xl-6">
        <div class="adm-card h-100">
            <div class="adm-card-header">
                <h2 class="adm-card-title"><i class="fa-solid fa-file-invoice-dollar text-primary"></i> My Attributed Sales ({{ $orders->count() }})</h2>
            </div>
            <div class="table-responsive">
                <table class="adm-table">
                    <thead><tr><th>Order</th><th>Course</th><th>Paid</th><th>Discount</th><th>Coupon</th></tr></thead>
                    <tbody>
                        @forelse ($orders as $order)
                            <tr>
                                <td>
                                    <div class="fw-bold text-dark">{{ $order->reference }}</div>
                                    <div class="small text-muted">{{ $order->paid_at?->format('d M Y') }}</div>
                                </td>
                                <td>{{ $order->course->title ?? 'Deleted course' }}</td>
                                <td class="fw-bold text-dark">Rs {{ number_format($order->amount / 100, 2) }}</td>
                                <td>Rs {{ number_format($order->discount_amount / 100, 2) }}</td>
                                <td>{{ $order->coupon_code ?: '—' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="text-center text-muted py-3">No attributed paid sales yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-xl-7">
        <div class="adm-card h-100">
            <div class="adm-card-header">
                <h2 class="adm-card-title"><i class="fa-solid fa-sack-dollar text-primary"></i> My Commissions ({{ $commissions->count() }})</h2>
            </div>
            <div class="table-responsive">
                <table class="adm-table">
                    <thead><tr><th>Order</th><th>Coupon</th><th>Basis</th><th>Rate</th><th>Commission</th><th>Status</th></tr></thead>
                    <tbody>
                        @forelse ($commissions as $commission)
                            @php
                                $statusBadge = [
                                    'pending' => 'adm-badge-warning',
                                    'approved' => 'adm-badge-primary',
                                    'rejected' => 'adm-badge-danger',
                                    'paid' => 'adm-badge-success',
                                    'reversed' => 'adm-badge-danger',
                                ][$commission->status] ?? 'adm-badge-primary';
                            @endphp
                            <tr>
                                <td>
                                    <div class="fw-bold text-dark">{{ $commission->order->reference ?? '—' }}</div>
                                    <div class="small text-muted">{{ $commission->order->course->title ?? '' }}</div>
                                </td>
                                <td>{{ $commission->coupon->code ?? '—' }}</td>
                                <td>Rs {{ number_format($commission->basis_amount / 100, 2) }}</td>
                                <td>{{ rtrim(rtrim(number_format((float) $commission->commission_rate, 2), '0'), '.') }}%</td>
                                <td class="fw-bold text-dark">{{ $commission->amountLabel() }}</td>
                                <td>
                                    <span class="adm-badge {{ $statusBadge }} text-capitalize">{{ $commission->status }}</span>
                                    @if ($commission->rejection_reason)
                                        <div class="small text-muted">{{ $commission->rejection_reason }}</div>
                                    @endif
                                    @if ($commission->reversal_reason)
                                        <div class="small text-muted">{{ $commission->reversal_reason }}</div>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="text-center text-muted py-3">No commissions yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-xl-5">
        <div class="adm-card h-100">
            <div class="adm-card-header">
                <h2 class="adm-card-title"><i class="fa-solid fa-credit-card text-primary"></i> My Payouts ({{ $payouts->count() }})</h2>
            </div>
            <div class="table-responsive">
                <table class="adm-table">
                    <thead><tr><th>Date</th><th>Amount</th><th>Method</th><th>Reference</th></tr></thead>
                    <tbody>
                        @forelse ($payouts as $payout)
                            <tr>
                                <td>{{ $payout->payout_date?->format('d M Y') }}</td>
                                <td class="fw-bold text-dark">{{ $payout->amountLabel() }}</td>
                                <td>{{ $payout->methodLabel() }}</td>
                                <td>{{ $payout->transaction_reference ?: '—' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="text-center text-muted py-3">No payouts recorded yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
@endsection
