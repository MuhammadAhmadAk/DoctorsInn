DoctorsInnElite — Payment Confirmed

Hi {{ $user->name ?? 'there' }},

Your payment for {{ $course->title ?? 'your course' }} has been verified successfully.

Receipt Reference: {{ $order->reference }}
Course: {{ $course->title ?? 'Course access' }}
Original Price: {{ $order->originalAmountLabel() }}
Discount{{ ! empty($order->coupon_code) ? ' (' . $order->coupon_code . ')' : '' }}: -{{ $order->discountAmountLabel() }}
Total Paid: {{ $order->finalAmountLabel() }}
Payment Date: {{ $order->paid_at ? $order->paid_at->format('d M Y, h:i A') : '—' }}
Payment Method: {{ $order->gateway ? ucfirst($order->gateway) : 'Online' }}
Payment Reference: {{ $order->gateway_tracker ?: $order->reference }}

View your receipt:
{{ $receiptUrl }}

Download your receipt:
{{ $downloadUrl }}

Sign in with your registered student account to access the receipt securely.

DoctorsInnElite — Your companion to Success
{{ config('app.url') }}
