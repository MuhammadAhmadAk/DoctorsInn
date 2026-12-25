@extends('backend.layouts.master')

@section('title', 'Commissions & Payouts')

@section('content')
<div class="page-header sales-page-header">
    <div>
        <h1 class="page-title">Commissions &amp; Payouts</h1>
        <p class="page-subtitle">Review agent commissions, approve or reject them, and record manual payouts.</p>
    </div>
    <div class="page-actions">
        <form action="{{ route('admin.sales.commissions') }}" method="GET" class="d-flex align-items-center gap-2">
            <select name="status" class="form-select form-select-sm" style="min-width: 145px;">
                <option value="">All statuses</option>
                @foreach (\App\Models\Commission::STATUSES as $commissionStatus)
                    <option value="{{ $commissionStatus }}" @selected($statusFilter === $commissionStatus)>{{ ucfirst($commissionStatus) }}</option>
                @endforeach
            </select>
            <select name="agent_id" class="form-select form-select-sm" style="min-width: 150px;">
                <option value="">All agents</option>
                @foreach ($agents as $agent)
                    <option value="{{ $agent->id }}" @selected($agentFilter === $agent->id)>{{ $agent->name() }}</option>
                @endforeach
            </select>
            <button type="submit" class="btn-adm btn-adm-outline"><i class="fa-solid fa-filter"></i></button>
            @if ($statusFilter !== '' || $agentFilter > 0)
                <a href="{{ route('admin.sales.commissions') }}" class="btn-adm btn-adm-outline" title="Clear filters"><i class="fa-solid fa-xmark"></i></a>
            @endif
        </form>
    </div>
</div>

@include('backend.sales._tabs')

<div class="row g-3 mb-4">
    @foreach (['pending' => 'Pending', 'approved' => 'Approved', 'paid' => 'Paid', 'reversed' => 'Reversed'] as $statKey => $statLabel)
        <div class="col-sm-6 col-xl-3">
            <div class="adm-card h-100"><div class="adm-card-body">
                <div class="small text-muted">{{ $statLabel }} Commissions</div>
                <div class="fw-bold text-dark" style="font-size: 20px;">{{ number_format($stats[$statKey] ?? 0) }}</div>
            </div></div>
        </div>
    @endforeach
</div>

<div class="adm-card mb-4">
    <div class="adm-card-header">
        <h2 class="adm-card-title"><i class="fa-solid fa-sack-dollar text-primary"></i> Commission Ledger ({{ number_format($commissions->total()) }})</h2>
        @if ($adjustmentsTotal > 0)
            <span class="adm-badge adm-badge-danger">Post-payout debits: Rs {{ number_format($adjustmentsTotal / 100, 2) }}</span>
        @endif
    </div>
    <div class="table-responsive">
        <table class="adm-table">
            <thead>
                <tr>
                    <th>Agent</th>
                    <th>Order / Payment</th>
                    <th>Coupon</th>
                    <th>Basis</th>
                    <th>Rate</th>
                    <th>Commission</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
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
                            <div class="fw-bold text-dark">{{ $commission->salesAgent->name() ?? '—' }}</div>
                            <div class="small text-muted">{{ $commission->salesAgent->user->email ?? '' }}</div>
                        </td>
                        <td>
                            <div class="fw-bold text-dark">{{ $commission->order->reference ?? '—' }}</div>
                            <div class="small text-muted">{{ $commission->order->course->title ?? '' }}</div>
                            <div class="small text-muted">{{ $commission->payment_reference }}</div>
                        </td>
                        <td>{{ $commission->coupon->code ?? '—' }}</td>
                        <td>Rs {{ number_format($commission->basis_amount / 100, 2) }}</td>
                        <td>{{ rtrim(rtrim(number_format((float) $commission->commission_rate, 2), '0'), '.') }}%</td>
                        <td class="fw-bold text-dark">{{ $commission->amountLabel() }}</td>
                        <td>
                            <span class="adm-badge {{ $statusBadge }} text-capitalize">{{ $commission->status }}</span>
                            @if ($commission->rejection_reason)
                                <div class="small text-muted">Reason: {{ $commission->rejection_reason }}</div>
                            @endif
                            @if ($commission->payout)
                                <div class="small text-muted">Payout #{{ $commission->payout->id }} · {{ $commission->payout->payout_date?->format('d M Y') }}</div>
                            @endif
                            @if ($commission->reversal_reason)
                                <div class="small text-muted">Reversal: {{ $commission->reversal_reason }}</div>
                            @endif
                            @if ($commission->adjustment)
                                <div class="small text-muted">Debit adjustment: {{ $commission->adjustment->amountLabel() }}</div>
                            @endif
                        </td>
                        <td>
                            <div class="d-flex gap-1 flex-wrap">
                                @if ($canApprove && $commission->status === 'pending')
                                    <form action="{{ route('admin.sales.commissions.approve', $commission) }}" method="POST">
                                        @csrf
                                        <button type="submit" class="btn-adm btn-adm-primary">Approve</button>
                                    </form>
                                    <button type="button" class="btn-adm btn-adm-outline reason-btn"
                                        data-bs-toggle="modal" data-bs-target="#reasonModal"
                                        data-action="{{ route('admin.sales.commissions.reject', $commission) }}"
                                        data-title="Reject Commission" data-label="Rejection Reason" data-placeholder="Explain why this commission is rejected">
                                        Reject
                                    </button>
                                @endif
                                @if ($canReverse && in_array($commission->status, ['pending', 'approved', 'paid'], true))
                                    <button type="button" class="btn-adm btn-adm-outline reason-btn"
                                        style="color: #B91C1C; border-color: #FCA5A5;"
                                        data-bs-toggle="modal" data-bs-target="#reasonModal"
                                        data-action="{{ route('admin.sales.commissions.reverse', $commission) }}"
                                        data-title="Reverse Commission" data-label="Reversal Reason" data-placeholder="Explain why this commission is being reversed">
                                        Reverse
                                    </button>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="text-center text-muted py-4">No commissions match these filters.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($commissions->hasPages())
        <div class="p-3 border-top">{{ $commissions->links() }}</div>
    @endif
</div>

@if ($canPayout)
    @forelse ($approvedByAgent as $agentId => $agentCommissions)
        @php
            $payoutAgent = $agents->firstWhere('id', (int) $agentId);
            $approvedTotal = (int) $agentCommissions->sum('commission_amount');
        @endphp
        <div class="adm-card mb-4">
            <div class="adm-card-header">
                <h2 class="adm-card-title">
                    <i class="fa-solid fa-credit-card text-primary"></i>
                    Record Payout — {{ $payoutAgent?->name() ?? ('Agent #' . $agentId) }}
                </h2>
                <span class="adm-badge adm-badge-primary">Approved: Rs {{ number_format($approvedTotal / 100, 2) }}</span>
            </div>
            <div class="adm-card-body">
                <form action="{{ route('admin.sales.payouts.store') }}" method="POST">
                    @csrf
                    <input type="hidden" name="sales_agent_id" value="{{ $agentId }}">
                    <div class="table-responsive mb-3">
                        <table class="adm-table">
                            <thead>
                                <tr>
                                    <th style="width: 36px;"></th>
                                    <th>Order</th>
                                    <th>Coupon</th>
                                    <th>Basis</th>
                                    <th>Rate</th>
                                    <th>Commission</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($agentCommissions as $approved)
                                    <tr>
                                        <td>
                                            <input type="checkbox" class="form-check-input payout-check" value="{{ $approved->id }}"
                                                name="commission_ids[]" data-amount="{{ $approved->commission_amount }}" checked>
                                        </td>
                                        <td>{{ $approved->order->reference ?? '—' }}</td>
                                        <td>{{ $approved->coupon->code ?? '—' }}</td>
                                        <td>Rs {{ number_format($approved->basis_amount / 100, 2) }}</td>
                                        <td>{{ rtrim(rtrim(number_format((float) $approved->commission_rate, 2), '0'), '.') }}%</td>
                                        <td class="fw-bold text-dark">{{ $approved->amountLabel() }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="row g-3 align-items-end">
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold">Payout Date</label>
                            <input type="date" name="payout_date" class="form-control form-control-sm" required value="{{ now()->toDateString() }}">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold">Method</label>
                            <select name="method" class="form-select form-select-sm" required>
                                @foreach ($payoutMethods as $methodKey => $methodLabel)
                                    <option value="{{ $methodKey }}">{{ $methodLabel }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold">Transaction Reference <span class="text-muted">(optional)</span></label>
                            <input type="text" name="transaction_reference" class="form-control form-control-sm" maxlength="120">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold">Selected Total</label>
                            <div class="fw-bold text-dark payout-total" style="font-size: 16px;">Rs {{ number_format($approvedTotal / 100, 2) }}</div>
                        </div>
                        <div class="col-md-9">
                            <label class="form-label small fw-semibold">Notes <span class="text-muted">(optional)</span></label>
                            <input type="text" name="notes" class="form-control form-control-sm" maxlength="500">
                        </div>
                        <div class="col-md-3">
                            <button type="submit" class="btn-adm btn-adm-primary w-100" onclick="return confirm('Record this payout and mark selected commissions as paid?');">
                                <i class="fa-solid fa-check"></i> Record Payout
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    @empty
        <div class="adm-card mb-4">
            <div class="adm-card-body text-center text-muted py-4">
                No approved commissions are awaiting payout.
            </div>
        </div>
    @endforelse
@endif

<div class="adm-card">
    <div class="adm-card-header">
        <h2 class="adm-card-title"><i class="fa-solid fa-clock-rotate-left text-primary"></i> Recent Payout History</h2>
    </div>
    <div class="table-responsive">
        <table class="adm-table">
            <thead>
                <tr>
                    <th>Payout</th>
                    <th>Agent</th>
                    <th>Date</th>
                    <th>Amount</th>
                    <th>Method</th>
                    <th>Reference</th>
                    <th>Commissions</th>
                    <th>Recorded By</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($payouts as $payout)
                    <tr>
                        <td class="fw-bold text-dark">#{{ $payout->id }}</td>
                        <td>{{ $payout->salesAgent->name() ?? '—' }}</td>
                        <td>{{ $payout->payout_date?->format('d M Y') }}</td>
                        <td class="fw-bold text-dark">{{ $payout->amountLabel() }}</td>
                        <td>{{ $payout->methodLabel() }}</td>
                        <td>{{ $payout->transaction_reference ?: '—' }}</td>
                        <td>{{ $payout->commissions_count }}</td>
                        <td>{{ $payout->recorder->name ?? '—' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="text-center text-muted py-4">No payouts recorded yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

@if ($canApprove || $canReverse)
<div class="modal fade" id="reasonModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" style="border-radius: 12px;">
            <form id="reasonForm" method="POST" action="">
                @csrf
                <div class="modal-header">
                    <h5 class="modal-title" id="reasonModalTitle">Reason</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <label class="form-label small fw-semibold" id="reasonModalLabel">Reason</label>
                    <textarea name="reason" id="reasonInput" class="form-control form-control-sm" rows="3" required maxlength="255"></textarea>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn-adm btn-adm-outline" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn-adm btn-adm-primary">Confirm</button>
                </div>
            </form>
        </div>
    </div>
</div>
@endif
@endsection

@section('extra_js')
@if ($canApprove || $canReverse)
<script>
    document.querySelectorAll('.reason-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.getElementById('reasonForm').action = btn.dataset.action;
            document.getElementById('reasonModalTitle').textContent = btn.dataset.title;
            document.getElementById('reasonModalLabel').textContent = btn.dataset.label;
            document.getElementById('reasonInput').placeholder = btn.dataset.placeholder || '';
            document.getElementById('reasonInput').value = '';
        });
    });
</script>
@endif
@if ($canPayout)
<script>
    document.querySelectorAll('.adm-card').forEach(function (card) {
        var checks = card.querySelectorAll('.payout-check');
        var totalEl = card.querySelector('.payout-total');
        if (!checks.length || !totalEl) return;

        function refresh() {
            var total = 0;
            checks.forEach(function (check) {
                if (check.checked) total += parseInt(check.dataset.amount || '0', 10);
            });
            totalEl.textContent = 'Rs ' + (total / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }

        checks.forEach(function (check) {
            check.addEventListener('change', refresh);
        });
    });
</script>
@endif
@endsection
