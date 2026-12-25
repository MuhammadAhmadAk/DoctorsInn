<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Payment Receipt — {{ $order->reference }} | DoctorsInnElite</title>
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 0;
            background: #f2f2f7;
            color: #15151c;
            font-family: 'Segoe UI', Arial, Helvetica, sans-serif;
            -webkit-font-smoothing: antialiased;
        }
        .receipt-shell { max-width: 740px; margin: 32px auto; padding: 0 16px 32px; }
        .receipt-card {
            background: #ffffff;
            border: 1px solid #e7e7ef;
            border-radius: 8px;
            overflow: hidden;
            box-shadow: 0 14px 38px rgba(21, 21, 28, 0.08);
        }
        .receipt-accent { height: 4px; background: #5c32ff; }
        .receipt-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 18px;
            padding: 26px 32px 22px;
            border-bottom: 1px solid #f0f0f5;
        }
        .brand { display: flex; align-items: center; gap: 12px; }
        .brand img { display: block; width: 126px; height: auto; }
        .brand-sub { margin-top: 5px; font-size: 11.5px; color: #8b909a; letter-spacing: 0.02em; }
        .paid-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 7px 12px;
            border-radius: 999px;
            background: #ecfdf3;
            color: #067647;
            font-size: 12px;
            font-weight: 700;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            white-space: nowrap;
        }
        .receipt-body { padding: 28px 32px 30px; }
        .eyebrow {
            margin: 0 0 6px;
            font-size: 11.5px;
            font-weight: 700;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            color: #5c32ff;
        }
        h1 { margin: 0; font-size: 24px; line-height: 1.25; letter-spacing: -0.02em; }
        .receipt-ref {
            margin: 10px 0 0;
            font-size: 13px;
            color: #6b6f7a;
        }
        .receipt-ref strong { color: #15151c; font-family: Consolas, 'Courier New', monospace; font-size: 13px; }
        .meta-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 14px 24px;
            margin-top: 24px;
            padding: 18px 20px;
            background: #fafaff;
            border: 1px solid #ededf5;
            border-radius: 8px;
        }
        .meta-label {
            margin: 0 0 4px;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 0.05em;
            text-transform: uppercase;
            color: #8b909a;
        }
        .meta-value { margin: 0; font-size: 13.5px; line-height: 1.5; font-weight: 600; color: #25252f; word-break: break-word; }
        .meta-value span { display: block; margin-top: 2px; font-size: 12.5px; font-weight: 400; color: #6b6f7a; }
        .course-box {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            margin-top: 18px;
            padding: 16px 20px;
            border: 1px solid #e7e7ef;
            border-radius: 8px;
        }
        .course-label { margin: 0 0 4px; font-size: 11px; font-weight: 700; letter-spacing: 0.05em; text-transform: uppercase; color: #8b909a; }
        .course-title { margin: 0; font-size: 15px; font-weight: 700; line-height: 1.4; color: #15151c; }
        .course-meta { margin: 4px 0 0; font-size: 12.5px; color: #6b6f7a; }
        .amount-table { width: 100%; margin-top: 22px; border-collapse: collapse; }
        .amount-table td { padding: 13px 0; border-bottom: 1px solid #f0f0f5; font-size: 13.5px; }
        .amount-table td:first-child { color: #5d616b; }
        .amount-table td:last-child { text-align: right; font-weight: 600; color: #25252f; white-space: nowrap; }
        .amount-table tr.discount-row td:last-child { color: #067647; }
        .amount-table tr.total-row td {
            padding-top: 16px;
            border-bottom: 0;
            font-size: 16px;
            font-weight: 800;
            color: #15151c;
        }
        .amount-table tr.total-row td:last-child { color: #5c32ff; }
        .coupon-note { margin-top: 6px; font-size: 12px; color: #8b909a; }
        .payment-details {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 16px 24px;
            margin-top: 24px;
            padding-top: 20px;
            border-top: 1px solid #ededf2;
        }
        .actions {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 10px;
            padding: 20px 32px;
            background: #fbfbff;
            border-top: 1px solid #ededf2;
        }
        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 10px 16px;
            border-radius: 8px;
            border: 1px solid #d9d9e4;
            background: #ffffff;
            color: #25252f;
            font-size: 13px;
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
        }
        .btn-primary { border-color: #5c32ff; background: #5c32ff; color: #ffffff; }
        .receipt-footer { padding: 18px 32px 24px; font-size: 12px; line-height: 1.65; color: #9095a0; text-align: center; }
        .receipt-footer strong { color: #5d616b; }
        .receipt-footer a { color: #5c32ff; text-decoration: none; }
        @media (max-width: 600px) {
            .receipt-header, .receipt-body, .actions { padding-left: 20px; padding-right: 20px; }
            .receipt-header { align-items: flex-start; flex-direction: column; }
            .meta-grid, .payment-details { grid-template-columns: 1fr; }
            .receipt-footer { padding-left: 20px; padding-right: 20px; }
        }
        @media print {
            body { background: #ffffff; }
            .receipt-shell { max-width: none; margin: 0; padding: 0; }
            .receipt-card { border: 0; border-radius: 0; box-shadow: none; }
            .actions { display: none; }
        }
    </style>
</head>
@php
    $logoPath = public_path('frontend/img/logo/logo-email.png');
    $logoData = is_file($logoPath) ? 'data:image/png;base64,' . base64_encode(file_get_contents($logoPath)) : null;
    $discountPaisa = (int) ($order->discount_amount ?? 0);
    $paymentMethod = $order->gateway ? ucfirst($order->gateway) : 'Online';
    $paymentReference = $order->gateway_tracker ?: $order->reference;
    $paymentDate = $order->paid_at
        ? $order->paid_at->format('d M Y, h:i A')
        : ($order->created_at ? $order->created_at->format('d M Y, h:i A') : '—');
@endphp
<body>
    <div class="receipt-shell">
        <div class="receipt-card">
            <div class="receipt-accent"></div>

            <div class="receipt-header">
                <div class="brand">
                    <div>
                        @if ($logoData)
                            <img src="{{ $logoData }}" alt="DoctorsInnElite">
                        @else
                            <strong style="font-size: 20px; color: #15151c;">DoctorsInnElite</strong>
                        @endif
                        <div class="brand-sub">Medical Entrance Preparation</div>
                    </div>
                </div>
                <span class="paid-badge">Paid</span>
            </div>

            <div class="receipt-body">
                <p class="eyebrow">Payment Receipt</p>
                <h1>Thank you for your payment</h1>
                <p class="receipt-ref">Receipt Reference: <strong>{{ $order->reference }}</strong></p>

                <div class="meta-grid">
                    <div>
                        <p class="meta-label">Billed To</p>
                        <p class="meta-value">
                            {{ $student->name ?? 'Student' }}
                            <span>{{ $student->email ?? '—' }}</span>
                        </p>
                    </div>
                    <div>
                        <p class="meta-label">Payment Date</p>
                        <p class="meta-value">{{ $paymentDate }}</p>
                    </div>
                    <div>
                        <p class="meta-label">Payment Method</p>
                        <p class="meta-value">{{ $paymentMethod }}</p>
                    </div>
                    <div>
                        <p class="meta-label">Payment Reference</p>
                        <p class="meta-value" style="font-family: Consolas, 'Courier New', monospace; font-size: 12.5px;">{{ $paymentReference }}</p>
                    </div>
                </div>

                <div class="course-box">
                    <div>
                        <p class="course-label">Course</p>
                        <p class="course-title">{{ $course->title ?? 'Course access' }}</p>
                        @if (! empty($course->lessons))
                            <p class="course-meta">{{ $course->lessons }} lessons</p>
                        @endif
                    </div>
                </div>

                <table class="amount-table" role="presentation">
                    <tr>
                        <td>Original Price</td>
                        <td>{{ $order->originalAmountLabel() }}</td>
                    </tr>
                    <tr class="discount-row">
                        <td>
                            Discount
                            @if (! empty($order->coupon_code))
                                <span class="coupon-note">(Coupon: {{ $order->coupon_code }})</span>
                            @endif
                        </td>
                        <td>{{ $discountPaisa > 0 ? '- ' : '' }}{{ $order->discountAmountLabel() }}</td>
                    </tr>
                    <tr class="total-row">
                        <td>Total Paid</td>
                        <td>{{ $order->finalAmountLabel() }}</td>
                    </tr>
                </table>

                <div class="payment-details">
                    <div>
                        <p class="meta-label">Order Reference</p>
                        <p class="meta-value" style="font-family: Consolas, 'Courier New', monospace; font-size: 12.5px;">{{ $order->reference }}</p>
                    </div>
                    <div>
                        <p class="meta-label">Payment Status</p>
                        <p class="meta-value">Paid</p>
                    </div>
                </div>
            </div>

            @if (! $downloadMode)
                <div class="actions">
                    <button type="button" class="btn btn-primary" onclick="window.print()">Print / Save as PDF</button>
                    <a href="{{ $adminMode ? route('admin.enrollments.receipt.download', ['reference' => $order->reference]) : route('student.receipt.download', ['reference' => $order->reference]) }}" class="btn">Download Receipt</a>
                    <a href="{{ $adminMode ? route('admin.enrollments') : route('student.dashboard') }}" class="btn">Back</a>
                </div>
            @endif

            <div class="receipt-footer">
                This is a computer-generated receipt for a verified payment recorded by DoctorsInnElite.<br>
                <strong>DoctorsInnElite</strong> — Your companion to Success<br>
                <a href="{{ config('app.url') }}">{{ preg_replace('#^https?://#', '', config('app.url')) }}</a>
            </div>
        </div>
    </div>
</body>
</html>
