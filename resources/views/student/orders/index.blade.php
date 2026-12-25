@extends('student.layouts.master')
@section('title', 'My Orders & Payment History')

@section('extra_css')
<style>
    .order-history-card {
        padding: 16px 18px;
        margin-bottom: 0;
        transition: border-color 0.15s ease, box-shadow 0.15s ease;
    }
    .order-history-card:hover {
        border-color: var(--std-primary-border);
    }
    .order-card-top {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 16px;
        flex-wrap: wrap;
    }
    .order-ref {
        font-family: Consolas, 'Courier New', monospace;
        font-size: 12.5px;
        font-weight: 700;
        color: #0F0C1D;
    }
    .order-meta-grid {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 10px 18px;
        margin-top: 14px;
        padding-top: 12px;
        border-top: 1px solid var(--std-border-subtle);
    }
    .order-meta-label {
        display: block;
        font-size: 10.5px;
        font-weight: 700;
        letter-spacing: 0.04em;
        text-transform: uppercase;
        color: #8B85A8;
        margin-bottom: 3px;
    }
    .order-meta-value {
        display: block;
        font-size: 12.5px;
        font-weight: 600;
        color: #25252F;
        word-break: break-word;
    }
    .order-meta-value.mono {
        font-family: Consolas, 'Courier New', monospace;
        font-size: 12px;
    }
    .order-card-actions {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px;
        margin-top: 14px;
        padding-top: 12px;
        border-top: 1px solid var(--std-border-subtle);
    }
    .order-card-actions .btn {
        border-radius: 8px;
        font-size: 12.5px;
    }
    @media (max-width: 767.98px) {
        .order-history-card { padding: 14px; }
        .order-card-top { flex-direction: column; gap: 10px; }
        .order-card-top .text-md-end { text-align: left !important; }
        .order-meta-grid { grid-template-columns: 1fr 1fr; }
    }
    @media (max-width: 420px) {
        .order-meta-grid { grid-template-columns: 1fr; }
    }
</style>
@endsection

@section('content')

    {{-- Page Header --}}
    <div class="d-flex align-items-center justify-content-between mb-4 flex-wrap gap-3">
        <div>
            <h1 class="h5 fw-bold text-dark mb-1" style="letter-spacing: -0.015em;">My Orders</h1>
            <p class="text-muted text-xs mb-0">Course purchases, payment status, and receipts linked to your account.</p>
        </div>
        <div class="d-flex align-items-center gap-2">
            <span class="badge-status badge-status-primary">
                <img src="{{ asset('student/img/icons/document.png') }}" class="pill-ic" alt="" width="14" height="14"> Order History
            </span>
        </div>
    </div>

    @if ($orders->isEmpty())
        <div class="std-card text-center py-5 px-4">
            <div class="mx-auto mb-3 d-flex align-items-center justify-content-center" style="width: 56px; height: 56px; border-radius: 14px; background: var(--std-primary-light);">
                <img src="{{ asset('student/img/icons/document.png') }}" alt="" width="26" height="26" style="display: block; object-fit: contain;">
            </div>
            <h2 class="h6 fw-bold text-dark mb-1">No orders yet</h2>
            <p class="text-muted mx-auto mb-3" style="font-size: 13px; max-width: 380px;">
                When you enroll in a course, your order details, payment status, and receipt will appear here.
            </p>
            <a href="{{ route('course') }}" class="btn btn-sm btn-primary px-3 py-2 fw-semibold" style="border-radius: 8px;">
                Browse Courses
            </a>
        </div>
    @else
        <div class="d-flex flex-column gap-3 mb-3">
            @foreach ($orders as $order)
                @php
                    $discountPaisa = (int) ($order->discount_amount ?? 0);
                    $isPaid = $order->isPaid();
                    $paymentMethod = $order->gateway ? ucfirst($order->gateway) : 'Online';
                    $paymentReference = $order->gateway_tracker ?: $order->reference;
                    $couponCode = $order->coupon_code ?: ($order->coupon->code ?? null);
                    $amountCaption = $isPaid
                        ? 'Amount Paid'
                        : ($order->status === \App\Models\Order::STATUS_PENDING ? 'Amount Payable' : 'Order Amount');
                @endphp
                <div class="std-card order-history-card">
                    <div class="order-card-top">
                        <div>
                            <div class="d-flex align-items-center gap-2 flex-wrap mb-1">
                                <span class="order-ref">{{ $order->reference }}</span>
                                <span class="badge-status {{ $order->statusBadgeClass() }}">{{ $order->statusLabel() }}</span>
                            </div>
                            <h2 class="h6 fw-bold text-dark mb-1">{{ $order->course?->title ?? 'Course' }}</h2>
                            <div class="text-muted" style="font-size: 12px;">
                                Order Date: {{ $order->created_at ? $order->created_at->format('d M Y, h:i A') : '—' }}
                            </div>
                        </div>
                        <div class="text-md-end">
                            <div class="order-meta-label">{{ $amountCaption }}</div>
                            <div class="fw-bold text-dark" style="font-size: 17px; letter-spacing: -0.01em;">{{ $order->finalAmountLabel() }}</div>
                            @if ($discountPaisa > 0)
                                <div class="text-muted" style="font-size: 11.5px;">
                                    Original {{ $order->originalAmountLabel() }} · Discount {{ $order->discountAmountLabel() }}
                                </div>
                            @else
                                <div class="text-muted" style="font-size: 11.5px;">Original {{ $order->originalAmountLabel() }}</div>
                            @endif
                        </div>
                    </div>

                    <div class="order-meta-grid">
                        <div>
                            <span class="order-meta-label">Payment Method</span>
                            <span class="order-meta-value">{{ $paymentMethod }}</span>
                        </div>
                        <div>
                            <span class="order-meta-label">Payment Reference</span>
                            <span class="order-meta-value mono">{{ $paymentReference }}</span>
                        </div>
                        <div>
                            <span class="order-meta-label">Coupon</span>
                            <span class="order-meta-value mono">{{ $couponCode ?: '—' }}</span>
                        </div>
                    </div>

                    <div class="order-card-actions">
                        <a href="{{ route('student.orders.show', ['reference' => $order->reference]) }}" class="btn btn-sm btn-outline-primary px-3 fw-semibold">
                            View Details
                        </a>
                        @if ($isPaid)
                            <a href="{{ route('student.receipt', ['reference' => $order->reference]) }}" target="_blank" rel="noopener" class="btn btn-sm btn-primary px-3 fw-semibold">
                                View Receipt
                            </a>
                            <a href="{{ route('student.receipt.download', ['reference' => $order->reference]) }}" class="btn btn-sm btn-light border px-3 fw-semibold">
                                Download Receipt
                            </a>
                        @elseif ($order->status === \App\Models\Order::STATUS_PENDING)
                            <span class="text-muted" style="font-size: 12px;">Payment is pending confirmation. Your receipt will be available once payment is verified.</span>
                        @elseif ($order->status === \App\Models\Order::STATUS_FAILED)
                            <span class="text-muted" style="font-size: 12px;">This payment was not completed. No receipt is available for failed orders.</span>
                        @elseif ($order->status === \App\Models\Order::STATUS_CANCELLED)
                            <span class="text-muted" style="font-size: 12px;">This order was cancelled. No receipt is available.</span>
                        @endif
                    </div>
                </div>
            @endforeach
        </div>

        <div class="d-flex justify-content-center">
            {{ $orders->links('pagination::bootstrap-5') }}
        </div>
    @endif

@endsection
