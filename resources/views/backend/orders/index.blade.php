@extends('backend.layouts.master')

@section('title', 'Orders')

@section('content')
<div class="page-header">
    <div>
        <h1 class="page-title">Orders</h1>
        <p class="page-subtitle">Central read-only order ledger across all courses, payment gateways and enrollment sources.</p>
    </div>
</div>

@foreach (['success' => '#10B981', 'error' => '#EF4444', 'warning' => '#F59E0B'] as $key => $color)
    @if (session($key))
        <div class="alert d-flex align-items-center gap-2 py-2 px-3 mb-3 border-0 rounded-3 text-white" style="background: {{ $color }}; font-size: 12.5px;">
            <i class="fa-solid fa-circle-info"></i>
            <span>{{ session($key) }}</span>
        </div>
    @endif
@endforeach

<div class="row g-3 mb-4">
    @php
        $cards = [
            ['label' => 'Total Orders', 'value' => number_format($summary['total']), 'icon' => 'fa-receipt', 'color' => 'info'],
            ['label' => 'Paid', 'value' => number_format($summary['paid']), 'icon' => 'fa-circle-check', 'color' => 'success'],
            ['label' => 'Pending', 'value' => number_format($summary['pending']), 'icon' => 'fa-hourglass-half', 'color' => 'warning'],
            ['label' => 'Failed / Cancelled', 'value' => number_format($summary['failed'] + $summary['cancelled']), 'icon' => 'fa-circle-xmark', 'color' => 'info'],
            ['label' => 'Paid Total', 'value' => 'Rs ' . number_format($summary['paid_total'] / 100), 'icon' => 'fa-sack-dollar', 'color' => 'success'],
        ];
    @endphp
    @foreach ($cards as $card)
        <div class="col-6 col-xl">
            <div class="adm-card h-100">
                <div class="adm-card-body d-flex align-items-center gap-3">
                    <div class="stat-icon {{ $card['color'] }}" style="width: 44px; height: 44px; font-size: 18px;"><i class="fa-solid {{ $card['icon'] }}"></i></div>
                    <div>
                        <div class="fw-bold text-dark" style="font-size: 20px;">{{ $card['value'] }}</div>
                        <div class="small text-muted">{{ $card['label'] }}</div>
                    </div>
                </div>
            </div>
        </div>
    @endforeach
</div>

<div class="adm-card mb-4">
    <div class="adm-card-body">
        <form method="GET" action="{{ route('admin.orders') }}" class="row g-2 align-items-end">
            <div class="col-md-4 col-lg-3">
                <label class="form-label small fw-semibold mb-1" for="search">Search</label>
                <input type="text" id="search" name="search" value="{{ $search }}" class="form-control form-control-sm" placeholder="Reference, tracker, student, email, coupon…">
            </div>
            <div class="col-6 col-md-3 col-lg-2">
                <label class="form-label small fw-semibold mb-1" for="status">Payment status</label>
                <select id="status" name="status" class="form-select form-select-sm">
                    <option value="">All statuses</option>
                    @foreach (['paid' => 'Paid', 'pending' => 'Pending', 'failed' => 'Failed', 'cancelled' => 'Cancelled'] as $value => $label)
                        <option value="{{ $value }}" @selected($status === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-6 col-md-3 col-lg-2">
                <label class="form-label small fw-semibold mb-1" for="course_id">Course</label>
                <select id="course_id" name="course_id" class="form-select form-select-sm">
                    <option value="">All courses</option>
                    @foreach ($courses as $course)
                        <option value="{{ $course->id }}" @selected((int) $courseId === (int) $course->id)>{{ Str::limit($course->title, 38) }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-6 col-md-3 col-lg-2">
                <label class="form-label small fw-semibold mb-1" for="gateway">Payment method</label>
                <select id="gateway" name="gateway" class="form-select form-select-sm">
                    <option value="">All methods</option>
                    @foreach ($gateways as $gw)
                        <option value="{{ $gw }}" @selected($gateway === $gw)>{{ ucfirst($gw) }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-6 col-md-3 col-lg-1">
                <label class="form-label small fw-semibold mb-1" for="date_from">From</label>
                <input type="date" id="date_from" name="date_from" value="{{ $dateFrom }}" class="form-control form-control-sm">
            </div>
            <div class="col-6 col-md-3 col-lg-1">
                <label class="form-label small fw-semibold mb-1" for="date_to">To</label>
                <input type="date" id="date_to" name="date_to" value="{{ $dateTo }}" class="form-control form-control-sm">
            </div>
            <div class="col-md-3 col-lg-1 d-flex gap-1">
                <button type="submit" class="btn-adm btn-adm-primary btn-sm" title="Apply filters"><i class="fa-solid fa-filter"></i></button>
                @if ($search !== '' || $status !== '' || $courseId > 0 || $gateway !== '' || $dateFrom !== '' || $dateTo !== '')
                    <a href="{{ route('admin.orders') }}" class="btn-adm btn-adm-outline btn-sm" title="Clear filters"><i class="fa-solid fa-xmark"></i></a>
                @endif
            </div>
        </form>
    </div>
</div>

<div class="adm-card">
    <div class="adm-card-header">
        <h2 class="adm-card-title"><i class="fa-solid fa-receipt text-primary"></i> Order Ledger ({{ number_format($orders->total()) }})</h2>
        <span class="adm-badge adm-badge-success">Read-only</span>
    </div>
    <div class="table-responsive">
        <table class="adm-table">
            <thead>
                <tr>
                    <th>Reference</th>
                    <th>Student</th>
                    <th>Course</th>
                    <th>Final Amount</th>
                    <th>Method</th>
                    <th>Status</th>
                    <th>Created</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($orders as $order)
                    <tr>
                        <td><span class="fw-bold text-dark" style="font-family: Consolas, monospace; font-size: 12px;">{{ $order->reference }}</span></td>
                        <td>
                            <div class="fw-semibold text-dark">{{ $order->user?->name ?? $order->payer_name ?? '—' }}</div>
                            <div class="small text-muted">{{ $order->user?->email ?? $order->payer_email ?? '—' }}</div>
                        </td>
                        <td>{{ $order->course?->title ?? '—' }}</td>
                        <td><span class="fw-bold text-dark">{{ $order->finalAmountLabel() }}</span></td>
                        <td>{{ $order->gateway ? ucfirst($order->gateway) : '—' }}</td>
                        <td><span class="adm-badge {{ $order->isPaid() ? 'adm-badge-success' : ($order->status === 'pending' ? 'adm-badge-warning' : 'adm-badge-danger') }}">{{ $order->statusLabel() }}</span></td>
                        <td>{{ $order->created_at?->format('d M Y, H:i') }}</td>
                        <td>
                            <div class="d-flex gap-1">
                                <a href="{{ route('admin.orders.show', $order->reference) }}" class="btn-adm btn-adm-outline btn-sm" title="View order"><i class="fa-solid fa-eye"></i></a>
                                @if ($order->isPaid())
                                    <a href="{{ route('admin.orders.receipt', $order->reference) }}" class="btn-adm btn-adm-outline btn-sm" title="Receipt" target="_blank"><i class="fa-solid fa-receipt"></i></a>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="text-center py-4 text-muted">No orders match the current filters.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="adm-card-body">
        {{ $orders->links() }}
    </div>
</div>
@endsection
