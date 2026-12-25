@extends('backend.layouts.master')

@section('title', 'Sales Agent Profile')

@section('content')
<div class="page-header sales-page-header">
    <div>
        <h1 class="page-title">{{ $agent->name() }}</h1>
        <p class="page-subtitle">{{ $agent->user->email }} · {{ $agent->is_active ? 'Active' : 'Inactive' }} · {{ rtrim(rtrim(number_format((float) $agent->commission_rate, 2), '0'), '.') }}% commission</p>
    </div>
    <div class="page-actions">
        <a href="{{ route('admin.sales.index') }}" class="btn-adm btn-adm-outline"><i class="fa-solid fa-arrow-left"></i> Back to Agents</a>
    </div>
</div>

@include('backend.sales._tabs')

<div class="row g-3 mb-4">
    <div class="col-sm-6 col-xl-3">
        <div class="adm-card h-100"><div class="adm-card-body">
            <div class="small text-muted">Paid Sales</div>
            <div class="fw-bold text-dark" style="font-size: 20px;">{{ $stats['paid_sales'] }}</div>
            <div class="small text-muted">Revenue: Rs {{ number_format($stats['revenue'] / 100, 2) }}</div>
        </div></div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="adm-card h-100"><div class="adm-card-body">
            <div class="small text-muted">Pending Commission</div>
            <div class="fw-bold text-dark" style="font-size: 20px;">Rs {{ number_format($stats['pending_commission'] / 100, 2) }}</div>
            <div class="small text-muted">Approved: Rs {{ number_format($stats['approved_commission'] / 100, 2) }}</div>
        </div></div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="adm-card h-100"><div class="adm-card-body">
            <div class="small text-muted">Available Balance</div>
            <div class="fw-bold text-dark" style="font-size: 20px;">Rs {{ number_format($stats['available_balance'] / 100, 2) }}</div>
            <div class="small text-muted">Approved: Rs {{ number_format($stats['approved_commission'] / 100, 2) }}</div>
            @if ($stats['post_payout_adjustments'] > 0)
                <div class="small text-muted">Post-payout debits: Rs {{ number_format($stats['post_payout_adjustments'] / 100, 2) }}</div>
            @endif
        </div></div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="adm-card h-100"><div class="adm-card-body">
            <div class="small text-muted">Paid Commission</div>
            <div class="fw-bold text-dark" style="font-size: 20px;">Rs {{ number_format($stats['paid_commission'] / 100, 2) }}</div>
            <div class="small text-muted">Reversed: Rs {{ number_format($stats['reversed_commission'] / 100, 2) }}</div>
        </div></div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="adm-card h-100"><div class="adm-card-body">
            <div class="small text-muted">Total Discount Given</div>
            <div class="fw-bold text-dark" style="font-size: 20px;">Rs {{ number_format($stats['discount'] / 100, 2) }}</div>
            <div class="small text-muted">{{ $coupons->count() }} coupon(s) assigned</div>
        </div></div>
    </div>
</div>

<div class="row g-4">
    <div class="col-xl-6">
        <div class="adm-card h-100">
            <div class="adm-card-header">
                <h2 class="adm-card-title"><i class="fa-solid fa-receipt text-primary"></i> Assigned Coupons ({{ $coupons->count() }})</h2>
            </div>
            <div class="table-responsive">
                <table class="adm-table">
                    <thead><tr><th>Code</th><th>Discount</th><th>Used</th><th>Status</th></tr></thead>
                    <tbody>
                        @forelse ($coupons as $coupon)
                            <tr>
                                <td><span class="fw-bold text-dark">{{ $coupon->code }}</span></td>
                                <td>{{ $coupon->valueLabel() }}</td>
                                <td>{{ $coupon->redeemed_count }}@if ($coupon->usage_limit) / {{ $coupon->usage_limit }}@endif</td>
                                <td>
                                    @php $expired = $coupon->expires_at && $coupon->expires_at->isPast(); @endphp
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
                            <tr><td colspan="4" class="text-center text-muted py-3">No coupons assigned yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-xl-6">
        <div class="adm-card h-100">
            <div class="adm-card-header">
                <h2 class="adm-card-title"><i class="fa-solid fa-file-invoice-dollar text-primary"></i> Paid Sales (Latest 50)</h2>
            </div>
            <div class="table-responsive">
                <table class="adm-table">
                    <thead><tr><th>Order</th><th>Course</th><th>Coupon</th><th>Paid</th><th>Discount</th></tr></thead>
                    <tbody>
                        @forelse ($orders as $order)
                            <tr>
                                <td>
                                    <div class="fw-bold text-dark">{{ $order->reference }}</div>
                                    <div class="small text-muted">{{ $order->paid_at?->format('d M Y') }}</div>
                                </td>
                                <td>{{ $order->course->title ?? 'Deleted course' }}</td>
                                <td>{{ $order->coupon_code ?: '—' }}</td>
                                <td>Rs {{ number_format($order->amount / 100, 2) }}</td>
                                <td>Rs {{ number_format($order->discount_amount / 100, 2) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="text-center text-muted py-3">No paid sales yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-xl-7">
        <div class="adm-card h-100">
            <div class="adm-card-header">
                <h2 class="adm-card-title"><i class="fa-solid fa-sack-dollar text-primary"></i> Commission Ledger</h2>
            </div>
            <div class="table-responsive">
                <table class="adm-table">
                    <thead><tr><th>Order</th><th>Basis</th><th>Rate</th><th>Commission</th><th>Status</th><th>Payout</th></tr></thead>
                    <tbody>
                        @forelse ($commissions as $commission)
                            <tr>
                                <td>
                                    <div class="fw-bold text-dark">{{ $commission->order->reference ?? '—' }}</div>
                                    <div class="small text-muted">{{ $commission->payment_reference }}</div>
                                </td>
                                <td>Rs {{ number_format($commission->basis_amount / 100, 2) }}</td>
                                <td>{{ rtrim(rtrim(number_format((float) $commission->commission_rate, 2), '0'), '.') }}%</td>
                                <td class="fw-bold text-dark">{{ $commission->amountLabel() }}</td>
                                <td>
                                    <span class="adm-badge adm-badge-primary text-capitalize">{{ $commission->status }}</span>
                                    @if ($commission->adjustment)
                                        <div class="small text-muted">Debit: {{ $commission->adjustment->amountLabel() }}</div>
                                    @endif
                                </td>
                                <td>{{ $commission->payout ? '#' . $commission->payout->id . ' · ' . $commission->payout->payout_date?->format('d M Y') : '—' }}</td>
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
                <h2 class="adm-card-title"><i class="fa-solid fa-credit-card text-primary"></i> Payout History</h2>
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
