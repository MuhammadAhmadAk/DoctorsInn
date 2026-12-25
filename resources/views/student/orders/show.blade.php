@extends('student.layouts.master')
@section('title', 'Order ' . $order->reference)

@section('extra_css')
<style>
    .order-detail-card {
        padding: 18px 20px;
    }
    .order-detail-ref {
        font-family: Consolas, 'Courier New', monospace;
        font-size: 13px;
        font-weight: 700;
        color: #0F0C1D;
    }
    .order-info-grid {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 14px 22px;
    }
    .order-info-label {
        display: block;
        font-size: 10.5px;
        font-weight: 700;
        letter-spacing: 0.04em;
        text-transform: uppercase;
        color: #8B85A8;
        margin-bottom: 3px;
    }
    .order-info-value {
        display: block;
        font-size: 13px;
        font-weight: 600;
        color: #25252F;
        word-break: break-word;
    }
    .order-info-value.mono {
        font-family: Consolas, 'Courier New', monospace;
        font-size: 12.5px;
    }
    .order-amount-table {
        width: 100%;
        border-collapse: collapse;
    }
    .order-amount-table td {
        padding: 11px 0;
        border-bottom: 1px solid var(--std-border-subtle);
        font-size: 13px;
    }
    .order-amount-table td:first-child { color: #5D616B; }
    .order-amount-table td:last-child {
        text-align: right;
        font-weight: 700;
        color: #25252F;
        white-space: nowrap;
    }
    .order-amount-table tr.total-row td {
        border-bottom: 0;
        padding-top: 14px;
        font-size: 15px;
        font-weight: 800;
        color: #0F0C1D;
    }
    .order-amount-table tr.total-row td:last-child { color: var(--std-primary); }
    .order-course-box {
        display: flex;
        align-items: center;
        gap: 14px;
        padding: 14px;
        border: 1px solid var(--std-border-subtle);
        border-radius: 8px;
        background: #FCFCFF;
    }
    .order-course-thumb {
        width: 54px;
        height: 54px;
        border-radius: 8px;
        object-fit: cover;
        flex-shrink: 0;
    }
    .order-course-icon {
        width: 54px;
        height: 54px;
        border-radius: 8px;
        background: var(--std-primary-light);
        color: var(--std-primary);
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
    }
    .order-detail-actions .btn {
        border-radius: 8px;
        font-size: 13px;
    }
    @media (max-width: 575.98px) {
        .order-info-grid { grid-template-columns: 1fr; }
        .order-detail-card { padding: 15px 16px; }
    }
</style>
@endsection

@section('content')

    @php
        $discountPaisa = (int) ($order->discount_amount ?? 0);
        $isPaid = $order->isPaid();
        $course = $order->course;
        $enrollment = $order->enrollment;
        $couponCode = $order->coupon_code ?: ($order->coupon->code ?? null);
        $paymentMethod = $order->gateway ? ucfirst($order->gateway) : 'Online';
        $paymentReference = $order->gateway_tracker ?: $order->reference;
        $amountCaption = $isPaid
            ? 'Total Paid'
            : ($order->status === \App\Models\Order::STATUS_PENDING ? 'Amount Payable' : 'Order Amount');

        if (! $enrollment) {
            $enrollmentLabel = 'Not enrolled';
            $enrollmentClass = 'badge-status-light';
            $enrollmentNote = 'No enrollment is linked to this order.';
        } elseif ($enrollment->isActive()) {
            $enrollmentLabel = 'Active';
            $enrollmentClass = 'badge-status-success';
            $enrollmentNote = 'You have active access to this course.';
        } elseif ($enrollment->status === \App\Models\Enrollment::STATUS_REVOKED) {
            $enrollmentLabel = 'Revoked';
            $enrollmentClass = 'badge-status-danger';
            $enrollmentNote = 'Course access for this order has been revoked.';
        } else {
            $enrollmentLabel = 'Expired';
            $enrollmentClass = 'badge-status-warning';
            $enrollmentNote = 'Course access for this order has expired.';
        }
    @endphp

    {{-- Page Header --}}
    <div class="d-flex align-items-start justify-content-between mb-4 flex-wrap gap-3">
        <div>
            <a href="{{ route('student.orders') }}" class="text-primary fw-semibold text-decoration-none d-inline-block mb-2" style="font-size: 12.5px;">
                ← Back to Order History
            </a>
            <div class="d-flex align-items-center gap-2 flex-wrap mb-1">
                <h1 class="h5 fw-bold text-dark mb-0" style="letter-spacing: -0.015em;">Order Details</h1>
                <span class="badge-status {{ $order->statusBadgeClass() }}">{{ $order->statusLabel() }}</span>
            </div>
            <p class="text-muted text-xs mb-0">Order <span class="order-detail-ref">{{ $order->reference }}</span></p>
        </div>
    </div>

    <div class="row g-4">

        {{-- Left: Order Info & Course --}}
        <div class="col-lg-7">
            <div class="std-card order-detail-card">
                <div class="std-card-header">
                    <div>
                        <h2 class="h6 fw-bold text-dark mb-0">Order Information</h2>
                        <span class="text-muted" style="font-size: 12px;">Recorded details for this order</span>
                    </div>
                    <img src="{{ asset('student/img/icons/document.png') }}" class="btn-ic" alt="" width="17" height="17" style="width: 17px; height: 17px;">
                </div>

                <div class="order-info-grid">
                    <div>
                        <span class="order-info-label">Order Reference</span>
                        <span class="order-info-value mono">{{ $order->reference }}</span>
                    </div>
                    <div>
                        <span class="order-info-label">Order Status</span>
                        <span class="order-info-value">
                            <span class="badge-status {{ $order->statusBadgeClass() }}">{{ $order->statusLabel() }}</span>
                        </span>
                    </div>
                    <div>
                        <span class="order-info-label">Order Date</span>
                        <span class="order-info-value">{{ $order->created_at ? $order->created_at->format('d M Y, h:i A') : '—' }}</span>
                    </div>
                    <div>
                        <span class="order-info-label">Payment Date</span>
                        <span class="order-info-value">{{ $isPaid && $order->paid_at ? $order->paid_at->format('d M Y, h:i A') : '—' }}</span>
                    </div>
                    <div>
                        <span class="order-info-label">Payment Method</span>
                        <span class="order-info-value">{{ $paymentMethod }}</span>
                    </div>
                    <div>
                        <span class="order-info-label">Payment Reference</span>
                        <span class="order-info-value mono">{{ $paymentReference }}</span>
                    </div>
                    <div>
                        <span class="order-info-label">Coupon Code</span>
                        <span class="order-info-value mono">{{ $couponCode ?: 'Not applied' }}</span>
                    </div>
                    <div>
                        <span class="order-info-label">Associated Enrollment</span>
                        <span class="order-info-value">
                            <span class="badge-status {{ $enrollmentClass }}">{{ $enrollmentLabel }}</span>
                        </span>
                    </div>
                </div>
            </div>

            <div class="std-card order-detail-card">
                <div class="std-card-header">
                    <div>
                        <h2 class="h6 fw-bold text-dark mb-0">Course Information</h2>
                        <span class="text-muted" style="font-size: 12px;">Course linked to this order</span>
                    </div>
                    <img src="{{ asset('student/img/icons/courses.png') }}" class="btn-ic" alt="" width="17" height="17" style="width: 17px; height: 17px;">
                </div>

                <div class="order-course-box">
                    @if (! empty($course?->image))
                        <img src="{{ asset($course->image) }}" alt="{{ $course->title }}" class="order-course-thumb">
                    @else
                        <div class="order-course-icon">
                            <img src="{{ asset('student/img/icons/cap.png') }}" alt="" width="26" height="26" style="display: block; object-fit: contain;">
                        </div>
                    @endif
                    <div>
                        <div class="fw-bold text-dark" style="font-size: 13.5px; line-height: 1.4;">{{ $course?->title ?? 'Course' }}</div>
                        <div class="text-muted d-flex align-items-center gap-2 flex-wrap mt-1" style="font-size: 12px;">
                            @if (! empty($course?->lessons))
                                <span>{{ $course->lessons }} lessons</span>
                            @endif
                            @if (! empty($course?->duration))
                                <span>• {{ $course->duration }}</span>
                            @endif
                            @if (! empty($course?->level))
                                <span>• {{ ucfirst($course->level) }}</span>
                            @endif
                            @if (! empty($course?->instructor))
                                <span>• {{ $course->instructor }}</span>
                            @endif
                        </div>
                        <div class="text-muted mt-1" style="font-size: 12px;">{{ $enrollmentNote }}</div>
                        @if ($enrollment && $enrollment->expires_at)
                            <div class="text-muted mt-1" style="font-size: 12px;">
                                {{ $enrollment->isExpired() ? 'Expired on' : 'Access valid until' }}
                                {{ $enrollment->expires_at->format('d M Y, h:i A') }}
                            </div>
                        @endif
                    </div>
                </div>
            </div>
        </div>

        {{-- Right: Amount Breakdown & Actions --}}
        <div class="col-lg-5">
            <div class="std-card order-detail-card">
                <div class="std-card-header">
                    <div>
                        <h2 class="h6 fw-bold text-dark mb-0">Payment Summary</h2>
                        <span class="text-muted" style="font-size: 12px;">Amounts stored with your order</span>
                    </div>
                    <img src="{{ asset('student/img/icons/award.png') }}" class="btn-ic" alt="" width="17" height="17" style="width: 17px; height: 17px;">
                </div>

                <table class="order-amount-table" role="presentation">
                    <tr>
                        <td>Original Price</td>
                        <td>{{ $order->originalAmountLabel() }}</td>
                    </tr>
                    <tr>
                        <td>
                            Discount
                            @if ($couponCode)
                                <span class="text-muted" style="font-size: 11.5px;">(Coupon: {{ $couponCode }})</span>
                            @endif
                        </td>
                        <td>{{ $discountPaisa > 0 ? '- ' : '' }}{{ $order->discountAmountLabel() }}</td>
                    </tr>
                    <tr class="total-row">
                        <td>{{ $amountCaption }}</td>
                        <td>{{ $order->finalAmountLabel() }}</td>
                    </tr>
                </table>

                @if ($isPaid)
                    <div class="mt-3 p-3 rounded-3" style="background: #ECFDF3; border: 1px solid #C7F0D8; font-size: 12.5px; color: #067647;">
                        Payment confirmed on {{ $order->paid_at ? $order->paid_at->format('d M Y, h:i A') : 'record' }}. Your receipt is available below.
                    </div>
                @elseif ($order->status === \App\Models\Order::STATUS_PENDING)
                    <div class="mt-3 p-3 rounded-3" style="background: #FFFAEB; border: 1px solid #FCE7B2; font-size: 12.5px; color: #93370D;">
                        Payment is pending confirmation. A receipt is issued only after payment is verified.
                    </div>
                @elseif ($order->status === \App\Models\Order::STATUS_FAILED)
                    <div class="mt-3 p-3 rounded-3" style="background: #FEF3F2; border: 1px solid #F7D0CD; font-size: 12.5px; color: #B42318;">
                        This payment was not completed. No receipt is available for failed orders.
                    </div>
                @elseif ($order->status === \App\Models\Order::STATUS_CANCELLED)
                    <div class="mt-3 p-3 rounded-3" style="background: #F8FAFC; border: 1px solid #E2E8F0; font-size: 12.5px; color: #475569;">
                        This order was cancelled. No receipt is available for cancelled orders.
                    </div>
                @endif
            </div>

            <div class="std-card order-detail-card mb-0">
                <div class="std-card-header">
                    <div>
                        <h2 class="h6 fw-bold text-dark mb-0">Actions</h2>
                        <span class="text-muted" style="font-size: 12px;">Available for this order</span>
                    </div>
                </div>

                <div class="d-grid gap-2 order-detail-actions">
                    @if ($isPaid)
                        <a href="{{ route('student.receipt', ['reference' => $order->reference]) }}" target="_blank" rel="noopener" class="btn btn-primary py-2 fw-semibold">
                            View Receipt
                        </a>
                        <a href="{{ route('student.receipt.download', ['reference' => $order->reference]) }}" class="btn btn-outline-primary py-2 fw-semibold">
                            Download Receipt
                        </a>
                    @endif
                    @if ($enrollment && $enrollment->isActive() && $course)
                        <a href="{{ route('student.classroom', $course->slug) }}" class="btn btn-light border py-2 fw-semibold">
                            Open Course
                        </a>
                    @endif
                    <a href="{{ route('student.orders') }}" class="btn btn-light border py-2 fw-semibold">
                        Back to Order History
                    </a>
                </div>
            </div>
        </div>

    </div>

@endsection
