<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Order;
use App\Services\AuditLogger;
use App\Services\PaymentConfirmationMailer;
use App\Services\PaymentReceiptService;
use App\Services\PermissionService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class AdminOrderController extends Controller
{
    public function __construct(
        protected PermissionService $rbac,
        protected PaymentReceiptService $receipts,
        protected AuditLogger $audit
    ) {
    }

    public function index(Request $request)
    {
        $actor = $this->rbac->actingAdmin();
        $base = $this->scopedOrders($actor);

        $search = trim((string) $request->query('search', ''));
        $status = (string) $request->query('status', '');
        $courseId = (int) $request->query('course_id', 0);
        $gateway = trim((string) $request->query('gateway', ''));
        $dateFrom = trim((string) $request->query('date_from', ''));
        $dateTo = trim((string) $request->query('date_to', ''));

        $query = (clone $base)->with(['user', 'course', 'enrollment', 'coupon', 'salesAgent.user']);

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('reference', 'like', '%' . $search . '%')
                    ->orWhere('gateway_tracker', 'like', '%' . $search . '%')
                    ->orWhere('payer_email', 'like', '%' . $search . '%')
                    ->orWhere('payer_name', 'like', '%' . $search . '%')
                    ->orWhere('coupon_code', 'like', '%' . $search . '%')
                    ->orWhereHas('user', function ($u) use ($search) {
                        $u->where('name', 'like', '%' . $search . '%')
                            ->orWhere('email', 'like', '%' . $search . '%');
                    })
                    ->orWhereHas('course', function ($c) use ($search) {
                        $c->where('title', 'like', '%' . $search . '%');
                    });
            });
        }

        if (in_array($status, [
            Order::STATUS_PENDING, Order::STATUS_PAID, Order::STATUS_FAILED, Order::STATUS_CANCELLED,
        ], true)) {
            $query->where('status', $status);
        } else {
            $status = '';
        }

        if ($courseId > 0) {
            $query->where('course_id', $courseId);
        }

        if ($gateway !== '') {
            $query->where('gateway', $gateway);
        }

        if ($dateFrom !== '' && strtotime($dateFrom) !== false) {
            $query->whereDate('created_at', '>=', Carbon::parse($dateFrom)->toDateString());
        } else {
            $dateFrom = '';
        }

        if ($dateTo !== '' && strtotime($dateTo) !== false) {
            $query->whereDate('created_at', '<=', Carbon::parse($dateTo)->toDateString());
        } else {
            $dateTo = '';
        }

        $orders = $query->latest('created_at')->latest('id')->paginate(15)->withQueryString();

        $summary = [
            'total' => (clone $base)->count(),
            'paid' => (clone $base)->where('status', Order::STATUS_PAID)->count(),
            'pending' => (clone $base)->where('status', Order::STATUS_PENDING)->count(),
            'failed' => (clone $base)->where('status', Order::STATUS_FAILED)->count(),
            'cancelled' => (clone $base)->where('status', Order::STATUS_CANCELLED)->count(),
            'paid_total' => (int) (clone $base)->where('status', Order::STATUS_PAID)->sum('amount'),
        ];

        $coursesQuery = Course::query()->orderBy('title');
        if ($actor && ! $this->rbac->hasFullDataScope($actor)) {
            $this->rbac->scopeQuery($coursesQuery, $actor);
        }
        $courses = $coursesQuery->get(['id', 'title']);

        $gateways = (clone $base)->whereNotNull('gateway')->where('gateway', '!=', '')
            ->distinct()->orderBy('gateway')->pluck('gateway')->all();

        return view('backend.orders.index', compact(
            'orders',
            'summary',
            'courses',
            'gateways',
            'search',
            'status',
            'courseId',
            'gateway',
            'dateFrom',
            'dateTo'
        ));
    }

    public function show(string $reference)
    {
        $order = $this->findOrder($reference);
        $actor = $this->rbac->actingAdmin();

        $order->load([
            'user', 'course', 'enrollment.order', 'coupon',
            'salesAgent.user', 'couponUsage', 'commission',
        ]);

        $meta = is_array($order->meta) ? $order->meta : [];
        $confirmationEmail = $meta[PaymentConfirmationMailer::META_KEY] ?? [];

        return view('backend.orders.show', [
            'order' => $order,
            'confirmationEmail' => is_array($confirmationEmail) ? $confirmationEmail : [],
            'canViewCommission' => $actor && $this->rbac->can($actor, 'commissions.view'),
            'canViewStudent' => $actor && $this->rbac->can($actor, 'students.view'),
        ]);
    }

    public function retryConfirmationEmail(string $reference)
    {
        $order = $this->findOrder($reference, true);
        $before = is_array($order->meta) ? ($order->meta[PaymentConfirmationMailer::META_KEY] ?? []) : [];

        $outcome = app(PaymentConfirmationMailer::class)->retryFailed($order);
        $order->refresh();
        $after = is_array($order->meta) ? ($order->meta[PaymentConfirmationMailer::META_KEY] ?? []) : [];

        $this->audit->record(
            'order.confirmation_email_retried',
            $order,
            [
                'email_status' => is_array($before) ? ($before['status'] ?? null) : null,
                'retry_count' => is_array($before) ? ($before['retry_count'] ?? 0) : 0,
            ],
            [
                'email_status' => is_array($after) ? ($after['status'] ?? null) : null,
                'retry_count' => is_array($after) ? ($after['retry_count'] ?? 0) : 0,
                'outcome' => $outcome,
            ],
            ['reference' => $order->reference]
        );

        if ($outcome === 'sent') {
            return back()->with('success', 'Payment confirmation email was sent to ' . ($order->user?->email ?? $order->payer_email ?? 'the student') . '.');
        }

        if ($outcome === 'failed') {
            return back()->with('error', 'Payment confirmation email could not be sent. The paid order and student access are unchanged; you can retry later.');
        }

        return back()->with('error', 'Only paid orders with a failed confirmation email can be retried.');
    }

    public function receipt(string $reference)
    {
        $order = $this->findOrder($reference, true);
        $response = $this->receipts->view($order, true);
        $this->audit->record('order.receipt_viewed', $order, [], [], [
            'reference' => $order->reference,
        ]);

        return $response;
    }

    public function downloadReceipt(string $reference)
    {
        $order = $this->findOrder($reference, true);
        $response = $this->receipts->download($order, true);
        $this->audit->record('order.receipt_downloaded', $order, [], [], [
            'reference' => $order->reference,
        ]);

        return $response;
    }

    protected function scopedOrders($actor)
    {
        $query = Order::query();

        if (! $actor) {
            return $query->whereRaw('1 = 0');
        }

        if (! $this->rbac->hasFullDataScope($actor)) {
            $query->whereHas('course', function ($courseQuery) use ($actor) {
                $this->rbac->scopeQuery($courseQuery, $actor);
            });
        }

        return $query;
    }

    protected function findOrder(string $reference, bool $paidOnly = false): Order
    {
        $actor = $this->rbac->actingAdmin();
        $query = $this->scopedOrders($actor)->where('reference', $reference);

        if ($paidOnly) {
            $query->where('status', Order::STATUS_PAID);
        }

        $order = $query->firstOrFail();

        return $order;
    }
}
