<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <title>Payment confirmed — {{ $order->reference }}</title>
</head>
@php
    $discountPaisa = (int) ($order->discount_amount ?? 0);
    $paymentMethod = $order->gateway ? ucfirst($order->gateway) : 'Online';
    $paymentReference = $order->gateway_tracker ?: $order->reference;
    $paymentDate = $order->paid_at
        ? $order->paid_at->format('d M Y, h:i A')
        : ($order->created_at ? $order->created_at->format('d M Y, h:i A') : '—');
@endphp
<body style="margin:0;padding:0;background-color:#f6f6f8;-webkit-text-size-adjust:100%;">
    <div style="display:none;max-height:0;overflow:hidden;mso-hide:all;">Your payment for {{ $course->title ?? 'your course' }} is confirmed. Receipt {{ $order->reference }} is ready.</div>
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#f6f6f8;">
        <tr>
            <td align="center" style="padding:40px 16px;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background-color:#ffffff;border:1px solid #ececf1;border-radius:8px;overflow:hidden;">
                    <tr>
                        <td style="height:3px;background-color:#5c32ff;font-size:0;line-height:0;">&nbsp;</td>
                    </tr>
                    <tr>
                        <td align="center" style="padding:34px 40px 0 40px;">
                            <img src="{{ $message->embed(public_path('frontend/img/logo/logo-email.png')) }}" alt="DoctorsInnElite" width="112" style="display:block;width:112px;height:auto;border:0;">
                        </td>
                    </tr>
                    <tr>
                        <td align="center" style="padding:24px 40px 0 40px;">
                            <span style="display:inline-block;padding:5px 11px;border-radius:999px;background-color:#ecfdf3;color:#067647;font-family:'Segoe UI',Arial,Helvetica,sans-serif;font-size:11px;font-weight:700;letter-spacing:0.05em;text-transform:uppercase;">Payment confirmed</span>
                            <h1 style="margin:14px 0 0 0;font-family:'Segoe UI',Arial,Helvetica,sans-serif;font-size:21px;line-height:1.35;color:#15151c;font-weight:700;">Thank you for your payment</h1>
                            <p style="margin:10px 0 0 0;font-family:'Segoe UI',Arial,Helvetica,sans-serif;font-size:14px;line-height:1.65;color:#5c616b;">
                                Hi {{ $user->name ?? 'there' }}, your payment for <strong style="color:#25252f;">{{ $course->title ?? 'your course' }}</strong> has been verified successfully. Your receipt is ready.
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:24px 40px 0 40px;">
                            <div style="background-color:#fafaff;border:1px solid #ededf5;border-radius:8px;padding:18px 20px;">
                                <p style="margin:0 0 4px 0;font-family:'Segoe UI',Arial,Helvetica,sans-serif;font-size:11px;font-weight:700;letter-spacing:0.05em;text-transform:uppercase;color:#8b909a;">Receipt Reference</p>
                                <p style="margin:0;font-family:Consolas,'Courier New',monospace;font-size:16px;font-weight:700;color:#15151c;">{{ $order->reference }}</p>
                                <p style="margin:10px 0 0 0;font-family:'Segoe UI',Arial,Helvetica,sans-serif;font-size:12.5px;line-height:1.6;color:#6b6f7a;">
                                    Course: <strong style="color:#25252f;">{{ $course->title ?? 'Course access' }}</strong><br>
                                    Payment date: {{ $paymentDate }}<br>
                                    Payment method: {{ $paymentMethod }}<br>
                                    Payment reference: {{ $paymentReference }}
                                </p>
                            </div>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:18px 40px 0 40px;">
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0">
                                <tr>
                                    <td style="padding:9px 0;border-bottom:1px solid #f0f0f5;font-family:'Segoe UI',Arial,Helvetica,sans-serif;font-size:13.5px;color:#5d616b;">Original Price</td>
                                    <td align="right" style="padding:9px 0;border-bottom:1px solid #f0f0f5;font-family:'Segoe UI',Arial,Helvetica,sans-serif;font-size:13.5px;font-weight:600;color:#25252f;">{{ $order->originalAmountLabel() }}</td>
                                </tr>
                                <tr>
                                    <td style="padding:9px 0;border-bottom:1px solid #f0f0f5;font-family:'Segoe UI',Arial,Helvetica,sans-serif;font-size:13.5px;color:#5d616b;">
                                        Discount
                                        @if (! empty($order->coupon_code))
                                            <span style="font-size:12px;color:#8b909a;">({{ $order->coupon_code }})</span>
                                        @endif
                                    </td>
                                    <td align="right" style="padding:9px 0;border-bottom:1px solid #f0f0f5;font-family:'Segoe UI',Arial,Helvetica,sans-serif;font-size:13.5px;font-weight:600;color:#067647;">{{ $discountPaisa > 0 ? '- ' : '' }}{{ $order->discountAmountLabel() }}</td>
                                </tr>
                                <tr>
                                    <td style="padding:12px 0 0 0;font-family:'Segoe UI',Arial,Helvetica,sans-serif;font-size:15px;font-weight:700;color:#15151c;">Total Paid</td>
                                    <td align="right" style="padding:12px 0 0 0;font-family:'Segoe UI',Arial,Helvetica,sans-serif;font-size:16px;font-weight:700;color:#5c32ff;">{{ $order->finalAmountLabel() }}</td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                    <tr>
                        <td align="center" style="padding:26px 40px 0 40px;">
                            <a href="{{ $receiptUrl }}" style="display:inline-block;padding:12px 24px;border-radius:8px;background-color:#5c32ff;color:#ffffff;font-family:'Segoe UI',Arial,Helvetica,sans-serif;font-size:13.5px;font-weight:700;text-decoration:none;">View Your Receipt</a>
                            <p style="margin:12px 0 0 0;font-family:'Segoe UI',Arial,Helvetica,sans-serif;font-size:12px;line-height:1.6;color:#8b909a;">
                                Or <a href="{{ $downloadUrl }}" style="color:#5c32ff;text-decoration:none;">download the receipt</a>. Sign in with your registered student account to access it securely.
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:26px 40px 0 40px;">
                            <div style="border-top:1px solid #f1f1f4;font-size:0;line-height:0;">&nbsp;</div>
                        </td>
                    </tr>
                    <tr>
                        <td align="center" style="padding:18px 40px 30px 40px;">
                            <p style="margin:0;font-family:'Segoe UI',Arial,Helvetica,sans-serif;font-size:12px;line-height:1.7;color:#9aa0aa;">
                                <strong style="color:#5c616b;">DoctorsInnElite</strong> — Your companion to Success<br>
                                <a href="{{ config('app.url') }}" style="color:#5c32ff;text-decoration:none;">{{ preg_replace('#^https?://#', '', config('app.url')) }}</a>
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
