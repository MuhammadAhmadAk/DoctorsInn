@extends('backend.layouts.master')

@section('title', 'Order ' . $order->reference)

@section('content')
<div class="page-header">
    <div>
        <h1 class="page-title">Order Detail</h1>
        <p class="page-subtitle" style="font-family: Consolas, monospace; font-size: 12.5px;">{{ $order->reference }}</p>
    </div>
    <div class="page-actions d-flex flex-wrap gap-2">
        @if ($order->isPaid())
            <a href="{{ route('admin.orders.receipt', $order->reference) }}" target="_blank" class="btn-adm btn-adm-primary"><i class="fa-solid fa-receipt"></i> View Receipt</a>
            <a href="{{ route('admin.orders.receipt.download', $order->reference) }}" class="btn-adm btn-adm-outline"><i class="fa-solid fa-download"></i> Download Receipt</a>
            @if (($confirmationEmail['status'] ?? null) === 'failed')
                <form action="{{ route('admin.orders.retry-confirmation-email', $order->reference) }}" method="POST" class="d-inline">
                    @csrf
                    <button type="submit" class="btn-adm btn-adm-primary"><i class="fa-solid fa-paper-plane"></i> Retry Confirmation Email</button>
                </form>
            @endif
        @endif
        <a href="{{ route('admin.orders') }}" class="btn-adm btn-adm-outline"><i class="fa-solid fa-arrow-left"></i> Back to Orders</a>
    </div>
</div>

@if (session('error'))
    <div class="alert alert-danger py-2 px-3 mb-3 rounded-3" style="font-size: 12.5px;">{{ session('error') }}</div>
@endif

<div class="row g-4">
    <div class="col-lg-7">
        <div class="adm-card mb-4">
            <div class="adm-card-header">
                <h2 class="adm-card-title"><i class="fa-solid fa-receipt text-primary"></i> Payment Summary</h2>
                <span class="adm-badge {{ $order->isPaid() ? 'adm-badge-success' : ($order->status === 'pending' ? 'adm-badge-warning' : 'adm-badge-danger') }}">{{ $order->statusLabel() }}</span>
            </div>
            <div class="adm-card-body">
                <div class="row g-3 small">
                    <div class="col-md-6">
                        <span class="text-muted d-block">Original Amount</span>
                        <strong>{{ $order->originalAmountLabel() }}</strong>
                    </div>
                    <div class="col-md-6">
                        <span class="text-muted d-block">Discount</span>
                        <strong>{{ $order->discountAmountLabel() }}</strong>
                    </div>
                    <div class="col-md-6">
                        <span class="text-muted d-block">Final Payable</span>
                        <strong>{{ $order->finalAmountLabel() }}</strong>
                    </div>
                    <div class="col-md-6">
                        <span class="text-muted d-block">Currency</span>
                        <strong>{{ $order->currency ?: 'PKR' }}</strong>
                    </div>
                    <div class="col-md-6">
                        <span class="text-muted d-block">Payment Method</span>
                        <strong>{{ $order->gateway ? ucfirst($order->gateway) : '—' }}</strong>
                    </div>
                    <div class="col-md-6">
                        <span class="text-muted d-block">Gateway State</span>
                        <strong>{{ $order->gateway_state ?: '—' }}</strong>
                    </div>
                    <div class="col-md-6">
                        <span class="text-muted d-block">Gateway / Transaction Reference</span>
                        <strong style="word-break: break-all;">{{ $order->gateway_tracker ?: '—' }}</strong>
                    </div>
                    <div class="col-md-6">
                        <span class="text-muted d-block">Paid At</span>
                        <strong>{{ $order->paid_at?->format('d M Y, H:i') ?? '—' }}</strong>
                    </div>
                    <div class="col-md-6">
                        <span class="text-muted d-block">Confirmation Email</span>
                        @php($emailStatus = $confirmationEmail['status'] ?? null)
                        <strong>
                            @if ($emailStatus === 'sent')
                                Sent
                            @elseif ($emailStatus === 'failed')
                                Failed
                            @elseif ($emailStatus === 'sending')
                                Sending
                            @elseif ($emailStatus === 'pending')
                                Pending
                            @elseif ($emailStatus === 'skipped')
                                Skipped
                            @else
                                —
                            @endif
                        </strong>
                        @if (!empty($confirmationEmail['retry_count']))
                            <div class="text-muted">Retries: {{ (int) $confirmationEmail['retry_count'] }}</div>
                        @endif
                    </div>
                    <div class="col-md-6">
                        <span class="text-muted d-block">Created At</span>
                        <strong>{{ $order->created_at?->format('d M Y, H:i') ?? '—' }}</strong>
                    </div>
                    @if ($order->failure_reason)
                        <div class="col-12">
                            <span class="text-muted d-block">Failure Reason</span>
                            <strong>{{ $order->failure_reason }}</strong>
                        </div>
                    @endif
                </div>
            </div>
        </div>

        <div class="adm-card">
            <div class="adm-card-header">
                <h2 class="adm-card-title"><i class="fa-solid fa-user-graduate text-primary"></i> Student &amp; Enrollment</h2>
            </div>
            <div class="adm-card-body">
                <div class="row g-3 small">
                    <div class="col-md-6">
                        <span class="text-muted d-block">Student</span>
                        <strong>{{ $order->user?->name ?? $order->payer_name ?? '—' }}</strong>
                        <div class="text-muted">{{ $order->user?->email ?? $order->payer_email ?? '' }}</div>
                        @if ($order->payer_phone || $order->user?->phone)
                            <div class="text-muted">{{ $order->payer_phone ?: $order->user?->phone }}</div>
                        @endif
                    </div>
                    <div class="col-md-6">
                        <span class="text-muted d-block">Course</span>
                        <strong>{{ $order->course?->title ?? '—' }}</strong>
                        @if ($order->course?->slug)
                            <div class="text-muted">{{ $order->course->slug }}</div>
                        @endif
                    </div>
                    <div class="col-md-6">
                        <span class="text-muted d-block">Associated Enrollment</span>
                        @if ($order->enrollment)
                            <strong>{{ $order->enrollment->statusLabel() }}</strong>
                            <div class="text-muted">
                                Enrolled {{ $order->enrollment->enrolled_at?->format('d M Y') ?? '—' }}
                                @if ($order->enrollment->expires_at)
                                    • Expires {{ $order->enrollment->expires_at->format('d M Y') }}
                                @endif
                            </div>
                        @else
                            <span class="text-muted">No linked enrollment</span>
                        @endif
                    </div>
                    @if ($order->user && $canViewStudent)
                        <div class="col-md-6">
                            <span class="text-muted d-block">Student Profile</span>
                            <a href="{{ route('admin.students.show', $order->user) }}" class="btn-adm btn-adm-outline btn-sm mt-1"><i class="fa-solid fa-user"></i> Open Student</a>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="adm-card mb-4">
            <div class="adm-card-header">
                <h2 class="adm-card-title"><i class="fa-solid fa-file-lines text-primary"></i> Coupon &amp; Attribution</h2>
            </div>
            <div class="adm-card-body small">
                @if ($order->coupon_code || $order->coupon)
                    <div class="mb-2"><span class="text-muted d-block">Coupon Code</span><strong>{{ $order->coupon_code ?: $order->coupon?->code }}</strong></div>
                    @if ($order->coupon)
                        <div class="mb-2"><span class="text-muted d-block">Coupon Type / Value</span><strong>{{ $order->coupon->typeLabel() }} — {{ $order->coupon->valueLabel() }}</strong></div>
                    @endif
                    @if ($order->couponUsage)
                        <div class="mb-2"><span class="text-muted d-block">Coupon Usage Status</span><strong>{{ ucfirst($order->couponUsage->status) }}</strong></div>
                    @endif
                @else
                    <div class="text-muted mb-2">No coupon was applied to this order.</div>
                @endif

                @if ($order->salesAgent)
                    <div class="mb-2"><span class="text-muted d-block">Sales Agent</span><strong>{{ $order->salesAgent->name() }}</strong></div>
                    <div class="mb-2"><span class="text-muted d-block">Agent Commission Rate</span><strong>{{ rtrim(rtrim(number_format((float) $order->salesAgent->commission_rate, 2), '0'), '.') }}%</strong></div>
                @else
                    <div class="text-muted mb-2">No sales agent attribution.</div>
                @endif
            </div>
        </div>

        @if ($order->commission && $canViewCommission)
            <div class="adm-card">
                <div class="adm-card-header">
                    <h2 class="adm-card-title"><i class="fa-solid fa-file-invoice-dollar text-primary"></i> Commission</h2>
                </div>
                <div class="adm-card-body small">
                    <div class="mb-2"><span class="text-muted d-block">Commission Status</span><strong>{{ ucfirst($order->commission->status) }}</strong></div>
                    <div class="mb-2"><span class="text-muted d-block">Basis Amount</span><strong>{{ $order->commission->basisLabel() }}</strong></div>
                    <div class="mb-2"><span class="text-muted d-block">Commission Amount</span><strong>{{ $order->commission->amountLabel() }}</strong></div>
                    <div class="mb-2"><span class="text-muted d-block">Commission Rate</span><strong>{{ rtrim(rtrim(number_format((float) $order->commission->commission_rate, 2), '0'), '.') }}%</strong></div>
                    @if ($order->commission->paid_at)
                        <div class="mb-2"><span class="text-muted d-block">Paid At</span><strong>{{ $order->commission->paid_at->format('d M Y, H:i') }}</strong></div>
                    @endif
                    @if ($order->commission->rejection_reason)
                        <div class="mb-2"><span class="text-muted d-block">Rejection Reason</span><strong>{{ $order->commission->rejection_reason }}</strong></div>
                    @endif
                </div>
            </div>
        @endif
    </div>
</div>
@endsection
