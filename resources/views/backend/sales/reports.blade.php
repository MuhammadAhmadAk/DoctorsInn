@extends('backend.layouts.master')

@section('title', 'Sales Reports')

@section('content')
<div class="page-header sales-page-header">
    <div>
        <h1 class="page-title">Sales Reports</h1>
        <p class="page-subtitle">Agent-wise sales, coupon usage, discounts and commission totals from confirmed paid orders only.</p>
    </div>
    <div class="page-actions">
        <form action="{{ route('admin.sales.reports') }}" method="GET" class="d-flex align-items-center gap-2">
            <input type="date" name="date_from" value="{{ $dateFrom }}" class="form-control form-control-sm" style="width: 145px;">
            <input type="date" name="date_to" value="{{ $dateTo }}" class="form-control form-control-sm" style="width: 145px;">
            <select name="agent_id" class="form-select form-select-sm" style="min-width: 145px;">
                <option value="">All agents</option>
                @foreach ($agents as $agent)
                    <option value="{{ $agent->id }}" @selected($agentId === $agent->id)>{{ $agent->name() }}</option>
                @endforeach
            </select>
            <select name="coupon_id" class="form-select form-select-sm" style="min-width: 150px;">
                <option value="">All coupons</option>
                @foreach ($coupons as $coupon)
                    <option value="{{ $coupon->id }}" @selected($couponId === $coupon->id)>{{ $coupon->code }}</option>
                @endforeach
            </select>
            <button type="submit" class="btn-adm btn-adm-primary"><i class="fa-solid fa-filter"></i> Apply</button>
            @if ($dateFrom || $dateTo || $agentId > 0 || $couponId > 0)
                <a href="{{ route('admin.sales.reports') }}" class="btn-adm btn-adm-outline" title="Clear filters"><i class="fa-solid fa-xmark"></i></a>
            @endif
        </form>
    </div>
</div>

@include('backend.sales._tabs')

<div class="row g-3 mb-4">
    <div class="col-sm-6 col-xl-3">
        <div class="adm-card h-100"><div class="adm-card-body">
            <div class="small text-muted">Successful Paid Orders</div>
            <div class="fw-bold text-dark" style="font-size: 20px;">{{ number_format($totals['orders']) }}</div>
        </div></div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="adm-card h-100"><div class="adm-card-body">
            <div class="small text-muted">Total Discounts</div>
            <div class="fw-bold text-dark" style="font-size: 20px;">Rs {{ number_format($totals['discount'] / 100, 2) }}</div>
        </div></div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="adm-card h-100"><div class="adm-card-body">
            <div class="small text-muted">Actual Collected Revenue</div>
            <div class="fw-bold text-dark" style="font-size: 20px;">Rs {{ number_format($totals['revenue'] / 100, 2) }}</div>
        </div></div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="adm-card h-100"><div class="adm-card-body">
            <div class="small text-muted">Paid Commissions</div>
            <div class="fw-bold text-dark" style="font-size: 20px;">Rs {{ number_format(($commissionTotals['paid']['amount'] ?? 0) / 100, 2) }}</div>
            <div class="small text-muted">{{ $commissionTotals['paid']['count'] ?? 0 }} commission(s)</div>
        </div></div>
    </div>
</div>

<div class="row g-3 mb-4">
    @foreach (['pending' => 'Pending Commissions', 'approved' => 'Approved Commissions', 'paid' => 'Paid Commissions', 'reversed' => 'Reversed Commissions'] as $statusKey => $statusLabel)
        <div class="col-sm-6 col-xl-3">
            <div class="adm-card h-100"><div class="adm-card-body">
                <div class="small text-muted">{{ $statusLabel }}</div>
                <div class="fw-bold text-dark" style="font-size: 18px;">Rs {{ number_format(($commissionTotals[$statusKey]['amount'] ?? 0) / 100, 2) }}</div>
                <div class="small text-muted">{{ $commissionTotals[$statusKey]['count'] ?? 0 }} record(s)</div>
            </div></div>
        </div>
    @endforeach
    <div class="col-sm-6 col-xl-3">
        <div class="adm-card h-100"><div class="adm-card-body">
            <div class="small text-muted">Post-payout Debits</div>
            <div class="fw-bold text-dark" style="font-size: 18px;">Rs {{ number_format($postPayoutAdjustments / 100, 2) }}</div>
            <div class="small text-muted">Reversals after payout, kept separate from payout history</div>
        </div></div>
    </div>
</div>

<div class="row g-4">
    <div class="col-xl-6">
        <div class="adm-card h-100">
            <div class="adm-card-header">
                <h2 class="adm-card-title"><i class="fa-solid fa-user-tie text-primary"></i> Agent-wise Sales</h2>
            </div>
            <div class="table-responsive">
                <table class="adm-table">
                    <thead>
                        <tr>
                            <th>Agent</th>
                            <th>Orders</th>
                            <th>Discounts</th>
                            <th>Collected Revenue</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($agentRows as $row)
                            @php $rowAgent = $agents[$row->sales_agent_id] ?? null; @endphp
                            <tr>
                                <td>
                                    @if ($rowAgent)
                                        <a href="{{ route('admin.sales.agents.show', $rowAgent) }}" class="fw-bold text-dark text-decoration-none">{{ $rowAgent->name() }}</a>
                                    @else
                                        <span class="fw-bold text-dark">Agent #{{ $row->sales_agent_id }}</span>
                                    @endif
                                </td>
                                <td>{{ $row->orders_count }}</td>
                                <td>Rs {{ number_format(((int) $row->discount_total) / 100, 2) }}</td>
                                <td class="fw-bold text-dark">Rs {{ number_format(((int) $row->revenue) / 100, 2) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="text-center text-muted py-3">No attributed paid sales in this range.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-xl-6">
        <div class="adm-card h-100">
            <div class="adm-card-header">
                <h2 class="adm-card-title"><i class="fa-solid fa-receipt text-primary"></i> Coupon-wise Usage</h2>
            </div>
            <div class="table-responsive">
                <table class="adm-table">
                    <thead>
                        <tr>
                            <th>Coupon</th>
                            <th>Orders</th>
                            <th>Original</th>
                            <th>Discount</th>
                            <th>Collected</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($couponRows as $row)
                            @php $rowCoupon = $coupons[$row->coupon_id] ?? null; @endphp
                            <tr>
                                <td>
                                    <span class="fw-bold text-dark">{{ $rowCoupon->code ?? $row->order_coupon_code ?? ('#' . $row->coupon_id) }}</span>
                                    @if ($rowCoupon && $rowCoupon->salesAgent)
                                        <div class="small text-muted">{{ $rowCoupon->salesAgent->name() }}</div>
                                    @endif
                                </td>
                                <td>{{ $row->orders_count }}</td>
                                <td>Rs {{ number_format(((int) $row->original_total) / 100, 2) }}</td>
                                <td>Rs {{ number_format(((int) $row->discount_total) / 100, 2) }}</td>
                                <td class="fw-bold text-dark">Rs {{ number_format(((int) $row->revenue) / 100, 2) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="text-center text-muted py-3">No coupon redemptions in this range.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
@endsection
