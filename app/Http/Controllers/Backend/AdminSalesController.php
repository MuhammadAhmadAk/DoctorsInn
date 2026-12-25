<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\Commission;
use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\Order;
use App\Models\SalesAgent;
use App\Models\SalesPayout;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\CommissionService;
use App\Services\CouponService;
use App\Services\PermissionService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminSalesController extends Controller
{
    public function __construct(
        protected PermissionService $rbac,
        protected CouponService $coupons,
        protected CommissionService $commissions,
        protected AuditLogger $audit
    ) {
    }

    protected function actor(): User
    {
        $actor = $this->rbac->actingAdmin();
        abort_unless($actor, 403);

        return $actor;
    }

    protected function can(string $permission): bool
    {
        $actor = $this->rbac->actingAdmin();

        return $actor && $this->rbac->can($actor, $permission);
    }

    public function index(Request $request)
    {
        if (! $this->can('sales_agents.view')) {
            if ($this->can('coupons.view')) {
                return redirect()->route('admin.sales.coupons');
            }
            if ($this->can('sales_reports.view')) {
                return redirect()->route('admin.sales.reports');
            }
            if ($this->can('commissions.view')) {
                return redirect()->route('admin.sales.commissions');
            }

            abort(403);
        }

        $search = trim((string) $request->query('search', ''));
        $status = in_array($request->query('status'), ['active', 'inactive'], true)
            ? $request->query('status')
            : '';

        $query = SalesAgent::query()
            ->with('user')
            ->withCount([
                'coupons',
                'coupons as active_coupons_count' => fn ($q) => $q->where('is_active', true),
                'orders as paid_sales_count' => fn ($q) => $q->where('status', Order::STATUS_PAID),
                'commissions as pending_commissions_count' => fn ($q) => $q->where('status', Commission::STATUS_PENDING),
            ])
            ->withSum(['orders as paid_revenue' => fn ($q) => $q->where('status', Order::STATUS_PAID)], 'amount')
            ->withSum(['commissions as pending_commission_total' => fn ($q) => $q->where('status', Commission::STATUS_PENDING)], 'commission_amount')
            ->withSum(['commissions as paid_commission_total' => fn ($q) => $q->where('status', Commission::STATUS_PAID)], 'commission_amount');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->whereHas('user', function ($u) use ($search) {
                    $u->where('name', 'like', '%' . $search . '%')
                        ->orWhere('email', 'like', '%' . $search . '%')
                        ->orWhere('phone', 'like', '%' . $search . '%');
                });
            });
        }

        if ($status === 'active') {
            $query->where('is_active', true);
        } elseif ($status === 'inactive') {
            $query->where('is_active', false);
        }

        $agents = $query->latest()->paginate(15)->withQueryString();

        return view('backend.sales.agents', [
            'agents' => $agents,
            'search' => $search,
            'status' => $status,
            'canCreate' => $this->can('sales_agents.create'),
            'canEdit' => $this->can('sales_agents.edit'),
            'canActivate' => $this->can('sales_agents.activate'),
        ]);
    }

    public function showAgent(SalesAgent $agent)
    {
        $agent->load('user', 'creator');
        abort_unless($agent->user, 404);

        $coupons = $agent->coupons()
            ->withCount([
                'usages as redeemed_count' => fn ($q) => $q->where('status', CouponUsage::STATUS_REDEEMED),
                'usages as reserved_count' => fn ($q) => $q->where('status', CouponUsage::STATUS_RESERVED),
            ])
            ->latest()
            ->get();

        $orders = Order::query()
            ->where('sales_agent_id', $agent->id)
            ->where('status', Order::STATUS_PAID)
            ->with(['course', 'coupon'])
            ->latest('paid_at')
            ->limit(50)
            ->get();

        $commissions = Commission::query()
            ->where('sales_agent_id', $agent->id)
            ->with(['coupon', 'order.course', 'payout'])
            ->latest()
            ->limit(100)
            ->get();

        $payouts = $agent->payouts()->with('recorder')->latest('payout_date')->orderByDesc('id')->get();

        $orderTotals = Order::query()
            ->where('sales_agent_id', $agent->id)
            ->where('status', Order::STATUS_PAID)
            ->selectRaw('COUNT(*) as orders_count, COALESCE(SUM(amount), 0) as revenue, COALESCE(SUM(discount_amount), 0) as discount_total')
            ->first();

        $commissionTotals = [];
        foreach (Commission::STATUSES as $status) {
            $commissionTotals[$status] = 0;
        }
        $commissionRows = Commission::query()
            ->where('sales_agent_id', $agent->id)
            ->selectRaw('status, COALESCE(SUM(commission_amount), 0) as total')
            ->groupBy('status')
            ->get();
        foreach ($commissionRows as $row) {
            if (array_key_exists($row->status, $commissionTotals)) {
                $commissionTotals[$row->status] = (int) $row->total;
            }
        }

        $stats = [
            'paid_sales' => (int) ($orderTotals->orders_count ?? 0),
            'revenue' => (int) ($orderTotals->revenue ?? 0),
            'discount' => (int) ($orderTotals->discount_total ?? 0),
            'pending_commission' => $commissionTotals[Commission::STATUS_PENDING],
            'approved_commission' => $commissionTotals[Commission::STATUS_APPROVED],
            'paid_commission' => $commissionTotals[Commission::STATUS_PAID],
        ];

        return view('backend.sales.agent-show', [
            'agent' => $agent,
            'coupons' => $coupons,
            'orders' => $orders,
            'commissions' => $commissions,
            'payouts' => $payouts,
            'stats' => $stats,
        ]);
    }

    public function storeAgent(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'email' => 'required|email|max:190|unique:users,email',
            'phone' => 'nullable|string|max:30',
            'password' => 'required|string|min:8',
            'commission_rate' => 'required|numeric|min:0|max:100',
            'is_active' => 'nullable|boolean',
        ]);

        $actor = $this->actor();
        $isActive = $request->has('is_active') ? $request->boolean('is_active') : true;

        $agent = DB::transaction(function () use ($data, $actor, $isActive) {
            $user = User::create([
                'name' => trim($data['name']),
                'email' => strtolower(trim($data['email'])),
                'phone' => $data['phone'] ?? null,
                'role' => 'sales_agent',
                'password' => Hash::make($data['password']),
                'permissions' => [],
                'permission_denies' => [],
                'data_scope' => null,
                'is_active' => $isActive,
                'email_verified_at' => now(),
            ]);

            $agent = SalesAgent::create([
                'user_id' => $user->id,
                'commission_rate' => $data['commission_rate'],
                'is_active' => $isActive,
                'created_by' => $actor->id,
            ]);
            $agent->setRelation('user', $user);

            $this->audit->record('sales_agent.created', $agent, [], $this->agentAuditSnapshot($user, $agent), [
                'user_id' => $user->id,
            ]);

            return $agent;
        });

        return back()->with('success', 'Sales agent ' . $agent->name() . ' created successfully.');
    }

    public function updateAgent(Request $request, SalesAgent $agent)
    {
        $agent->loadMissing('user');
        $user = $agent->user;
        abort_unless($user, 404);

        $data = $request->validate([
            'name' => 'required|string|max:120',
            'email' => ['required', 'email', 'max:190', Rule::unique('users', 'email')->ignore($user->id)],
            'phone' => 'nullable|string|max:30',
            'password' => 'nullable|string|min:8',
            'commission_rate' => 'required|numeric|min:0|max:100',
            'is_active' => 'nullable|boolean',
        ]);

        $isActive = $request->has('is_active') ? $request->boolean('is_active') : (bool) $agent->is_active;
        $before = $this->agentAuditSnapshot($user, $agent);

        DB::transaction(function () use ($agent, $user, $data, $isActive, $before) {
            $updates = [
                'name' => trim($data['name']),
                'email' => strtolower(trim($data['email'])),
                'phone' => $data['phone'] ?? null,
                'is_active' => $isActive,
                'role' => 'sales_agent',
                'permissions' => [],
                'permission_denies' => [],
            ];

            $credentialsChanged = ! empty($data['password']);
            if ($credentialsChanged) {
                $updates['password'] = Hash::make($data['password']);
            }

            $user->update($updates);

            $agent->update([
                'commission_rate' => $data['commission_rate'],
                'is_active' => $isActive,
            ]);
            $agent->setRelation('user', $user);

            $this->audit->record('sales_agent.updated', $agent, $before, $this->agentAuditSnapshot($user, $agent), [
                'user_id' => $user->id,
                'credentials_changed' => $credentialsChanged,
            ]);
        });

        return back()->with('success', 'Sales agent profile updated.');
    }

    public function toggleAgent(SalesAgent $agent)
    {
        $agent->loadMissing('user');
        $user = $agent->user;
        abort_unless($user, 404);

        $active = ! $agent->is_active;
        $before = $this->agentAuditSnapshot($user, $agent);

        DB::transaction(function () use ($agent, $user, $active, $before) {
            $agent->update(['is_active' => $active]);
            $user->update(['is_active' => $active]);
            $agent->setRelation('user', $user);

            $this->audit->record(
                $active ? 'sales_agent.activated' : 'sales_agent.deactivated',
                $agent,
                $before,
                $this->agentAuditSnapshot($user, $agent),
                ['user_id' => $user->id]
            );
        });

        return back()->with('success', $agent->name() . ' is now ' . ($active ? 'active' : 'inactive') . '.');
    }

    public function coupons(Request $request)
    {
        $search = trim((string) $request->query('search', ''));
        $agentFilter = (int) $request->query('agent_id', 0);
        $status = in_array($request->query('status'), ['active', 'inactive', 'expired', 'running'], true)
            ? $request->query('status')
            : '';

        $query = Coupon::query()
            ->with('salesAgent.user')
            ->withCount([
                'usages as redeemed_count' => fn ($q) => $q->where('status', CouponUsage::STATUS_REDEEMED),
                'usages as active_reserved_count' => fn ($q) => $q->where('status', CouponUsage::STATUS_RESERVED)
                    ->where('created_at', '>=', now()->subHours(CouponService::RESERVATION_TTL_HOURS)),
            ]);

        if ($search !== '') {
            $query->where('code', 'like', '%' . strtoupper($search) . '%');
        }

        if ($agentFilter > 0) {
            $query->where('sales_agent_id', $agentFilter);
        }

        if ($status === 'active') {
            $query->where('is_active', true);
        } elseif ($status === 'inactive') {
            $query->where('is_active', false);
        } elseif ($status === 'expired') {
            $query->whereNotNull('expires_at')->where('expires_at', '<=', now());
        } elseif ($status === 'running') {
            $query->where('is_active', true)
                ->where(function ($q) {
                    $q->whereNull('starts_at')->orWhere('starts_at', '<=', now());
                })
                ->where(function ($q) {
                    $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
                });
        }

        $coupons = $query->latest()->paginate(15)->withQueryString();
        $agents = SalesAgent::query()->with('user')->orderBy('id')->get();

        return view('backend.sales.coupons', [
            'coupons' => $coupons,
            'agents' => $agents,
            'search' => $search,
            'agentFilter' => $agentFilter,
            'status' => $status,
            'canManage' => $this->can('coupons.manage'),
        ]);
    }

    protected function validateCouponRequest(Request $request, ?Coupon $coupon = null): array
    {
        $request->merge(['code' => $this->coupons->normalizeCode($request->input('code'))]);

        $data = $request->validate([
            'sales_agent_id' => 'required|integer|exists:sales_agents,id',
            'code' => [
                'required', 'string', 'max:40', 'regex:/^[A-Z0-9_-]+$/',
                Rule::unique('coupons', 'code')->ignore($coupon?->id),
            ],
            'discount_type' => ['required', Rule::in([Coupon::TYPE_PERCENTAGE, Coupon::TYPE_FIXED])],
            'value' => 'required|numeric|min:0.01|max:99999999.99',
            'min_order_amount' => 'nullable|numeric|min:0|max:99999999.99',
            'max_discount_amount' => 'nullable|numeric|min:0.01|max:99999999.99',
            'starts_at' => 'nullable|date',
            'expires_at' => 'nullable|date',
            'usage_limit' => 'nullable|integer|min:1|max:1000000',
            'per_student_limit' => 'required|integer|min:1|max:1000',
            'is_active' => 'nullable|boolean',
        ]);

        if (! empty($data['starts_at']) && ! empty($data['expires_at'])
            && Carbon::parse($data['expires_at'])->lessThan(Carbon::parse($data['starts_at']))) {
            throw ValidationException::withMessages([
                'expires_at' => 'The expiry date must be after or equal to the start date.',
            ]);
        }

        if ($data['discount_type'] === Coupon::TYPE_PERCENTAGE && (float) $data['value'] > 100) {
            throw ValidationException::withMessages([
                'value' => 'A percentage discount cannot be greater than 100%.',
            ]);
        }

        return $data;
    }

    public function storeCoupon(Request $request)
    {
        $data = $this->validateCouponRequest($request);
        $actor = $this->actor();
        $isActive = $request->has('is_active') ? $request->boolean('is_active') : true;

        DB::transaction(function () use ($data, $actor, $isActive) {
            $coupon = Coupon::create([
                'sales_agent_id' => $data['sales_agent_id'],
                'code' => $data['code'],
                'discount_type' => $data['discount_type'],
                'value' => $data['value'],
                'min_order_amount' => $data['min_order_amount'] ?? null,
                'max_discount_amount' => $data['max_discount_amount'] ?? null,
                'starts_at' => $data['starts_at'] ?? null,
                'expires_at' => $data['expires_at'] ?? null,
                'usage_limit' => $data['usage_limit'] ?? null,
                'per_student_limit' => $data['per_student_limit'],
                'is_active' => $isActive,
                'created_by' => $actor->id,
            ]);

            $this->audit->record('coupon.created', $coupon, [], $this->couponAuditSnapshot($coupon), [
                'sales_agent_id' => (int) $coupon->sales_agent_id,
            ]);
        });

        return back()->with('success', 'Coupon ' . $data['code'] . ' created.');
    }

    public function updateCoupon(Request $request, Coupon $coupon)
    {
        $data = $this->validateCouponRequest($request, $coupon);
        $beforeCode = $coupon->code;
        $before = $this->couponAuditSnapshot($coupon);
        $isActive = $request->has('is_active') ? $request->boolean('is_active') : (bool) $coupon->is_active;

        DB::transaction(function () use ($coupon, $data, $isActive, $before, $beforeCode) {
            $coupon->update([
                'sales_agent_id' => $data['sales_agent_id'],
                'code' => $data['code'],
                'discount_type' => $data['discount_type'],
                'value' => $data['value'],
                'min_order_amount' => $data['min_order_amount'] ?? null,
                'max_discount_amount' => $data['max_discount_amount'] ?? null,
                'starts_at' => $data['starts_at'] ?? null,
                'expires_at' => $data['expires_at'] ?? null,
                'usage_limit' => $data['usage_limit'] ?? null,
                'per_student_limit' => $data['per_student_limit'],
                'is_active' => $isActive,
            ]);

            $this->audit->record('coupon.updated', $coupon, $before, $this->couponAuditSnapshot($coupon), [
                'sales_agent_id' => (int) $coupon->sales_agent_id,
                'code_changed' => $beforeCode !== $coupon->code,
            ]);
        });

        return back()->with('success', 'Coupon ' . $coupon->code . ' updated.');
    }

    public function toggleCoupon(Coupon $coupon)
    {
        $active = ! $coupon->is_active;
        $before = $this->couponAuditSnapshot($coupon);

        DB::transaction(function () use ($coupon, $active, $before) {
            $coupon->update(['is_active' => $active]);

            $this->audit->record(
                $active ? 'coupon.activated' : 'coupon.deactivated',
                $coupon,
                $before,
                $this->couponAuditSnapshot($coupon),
                ['sales_agent_id' => (int) $coupon->sales_agent_id]
            );
        });

        return back()->with('success', 'Coupon ' . $coupon->code . ' is now ' . ($coupon->is_active ? 'active' : 'inactive') . '.');
    }

    public function reports(Request $request)
    {
        $dateFrom = $this->validDate($request->query('date_from'));
        $dateTo = $this->validDate($request->query('date_to'));
        $agentId = (int) $request->query('agent_id', 0);
        $couponId = (int) $request->query('coupon_id', 0);

        $paidBase = Order::query()->where('status', Order::STATUS_PAID);

        if ($dateFrom) {
            $paidBase->where('paid_at', '>=', Carbon::parse($dateFrom)->startOfDay());
        }
        if ($dateTo) {
            $paidBase->where('paid_at', '<=', Carbon::parse($dateTo)->endOfDay());
        }
        if ($agentId > 0) {
            $paidBase->where('sales_agent_id', $agentId);
        }
        if ($couponId > 0) {
            $paidBase->where('coupon_id', $couponId);
        }

        $totalsRow = (clone $paidBase)
            ->selectRaw('COUNT(*) as orders_count, COALESCE(SUM(amount), 0) as revenue, COALESCE(SUM(discount_amount), 0) as discount_total')
            ->first();

        $totals = [
            'orders' => (int) ($totalsRow->orders_count ?? 0),
            'revenue' => (int) ($totalsRow->revenue ?? 0),
            'discount' => (int) ($totalsRow->discount_total ?? 0),
        ];

        $agents = SalesAgent::query()->with('user')->get()->keyBy('id');
        $coupons = Coupon::query()->with('salesAgent.user')->get()->keyBy('id');

        $agentRows = (clone $paidBase)
            ->whereNotNull('sales_agent_id')
            ->selectRaw('sales_agent_id, COUNT(*) as orders_count, COALESCE(SUM(amount), 0) as revenue, COALESCE(SUM(discount_amount), 0) as discount_total')
            ->groupBy('sales_agent_id')
            ->orderByDesc('revenue')
            ->get();

        $couponRows = (clone $paidBase)
            ->whereNotNull('coupon_id')
            ->selectRaw('coupon_id, MAX(coupon_code) as order_coupon_code, COUNT(*) as orders_count, COALESCE(SUM(original_amount), 0) as original_total, COALESCE(SUM(discount_amount), 0) as discount_total, COALESCE(SUM(amount), 0) as revenue')
            ->groupBy('coupon_id')
            ->orderByDesc('orders_count')
            ->get();

        $commissionQuery = Commission::query()
            ->whereHas('order', function ($q) use ($dateFrom, $dateTo) {
                $q->where('status', Order::STATUS_PAID);
                if ($dateFrom) {
                    $q->where('paid_at', '>=', Carbon::parse($dateFrom)->startOfDay());
                }
                if ($dateTo) {
                    $q->where('paid_at', '<=', Carbon::parse($dateTo)->endOfDay());
                }
            });

        if ($agentId > 0) {
            $commissionQuery->where('sales_agent_id', $agentId);
        }
        if ($couponId > 0) {
            $commissionQuery->where('coupon_id', $couponId);
        }

        $commissionTotals = [];
        foreach (Commission::STATUSES as $status) {
            $commissionTotals[$status] = ['count' => 0, 'amount' => 0];
        }

        $commissionRows = $commissionQuery
            ->selectRaw('status, COUNT(*) as count, COALESCE(SUM(commission_amount), 0) as total')
            ->groupBy('status')
            ->get();

        foreach ($commissionRows as $row) {
            if (isset($commissionTotals[$row->status])) {
                $commissionTotals[$row->status] = [
                    'count' => (int) $row->count,
                    'amount' => (int) $row->total,
                ];
            }
        }

        return view('backend.sales.reports', [
            'totals' => $totals,
            'agentRows' => $agentRows,
            'couponRows' => $couponRows,
            'agents' => $agents,
            'coupons' => $coupons,
            'commissionTotals' => $commissionTotals,
            'dateFrom' => $dateFrom,
            'dateTo' => $dateTo,
            'agentId' => $agentId,
            'couponId' => $couponId,
        ]);
    }

    public function commissions(Request $request)
    {
        $statusFilter = in_array($request->query('status'), Commission::STATUSES, true)
            ? $request->query('status')
            : '';
        $agentFilter = (int) $request->query('agent_id', 0);

        $query = Commission::query()
            ->with(['salesAgent.user', 'coupon', 'order.course', 'user', 'payout', 'reviewer']);

        if ($statusFilter !== '') {
            $query->where('status', $statusFilter);
        }
        if ($agentFilter > 0) {
            $query->where('sales_agent_id', $agentFilter);
        }

        $commissions = $query->latest()->paginate(20)->withQueryString();

        $approvedQuery = Commission::query()
            ->where('status', Commission::STATUS_APPROVED)
            ->with(['salesAgent.user', 'coupon', 'order.course']);

        if ($agentFilter > 0) {
            $approvedQuery->where('sales_agent_id', $agentFilter);
        }

        $approvedByAgent = $approvedQuery
            ->orderBy('sales_agent_id')
            ->orderBy('id')
            ->get()
            ->groupBy('sales_agent_id');

        $payoutQuery = SalesPayout::query()
            ->with(['salesAgent.user', 'recorder'])
            ->withCount('commissions');
        if ($agentFilter > 0) {
            $payoutQuery->where('sales_agent_id', $agentFilter);
        }
        $payouts = $payoutQuery->latest('payout_date')->orderByDesc('id')->limit(25)->get();

        $agents = SalesAgent::query()->with('user')->orderBy('id')->get();

        $stats = [
            'pending' => Commission::where('status', Commission::STATUS_PENDING)->count(),
            'approved' => Commission::where('status', Commission::STATUS_APPROVED)->count(),
            'rejected' => Commission::where('status', Commission::STATUS_REJECTED)->count(),
            'paid' => Commission::where('status', Commission::STATUS_PAID)->count(),
        ];

        return view('backend.sales.commissions', [
            'commissions' => $commissions,
            'approvedByAgent' => $approvedByAgent,
            'payouts' => $payouts,
            'agents' => $agents,
            'stats' => $stats,
            'statusFilter' => $statusFilter,
            'agentFilter' => $agentFilter,
            'payoutMethods' => SalesPayout::METHODS,
            'canApprove' => $this->can('commissions.approve'),
            'canPayout' => $this->can('commissions.payout'),
        ]);
    }

    public function approveCommission(Commission $commission)
    {
        DB::transaction(function () use ($commission) {
            $locked = Commission::query()->lockForUpdate()->findOrFail($commission->id);
            $before = ['status' => $locked->status];
            $updated = $this->commissions->approve($locked, $this->actor());

            $this->audit->record('commission.approved', $updated, $before, [
                'status' => $updated->status,
            ], [
                'order_id' => $updated->order_id,
                'sales_agent_id' => $updated->sales_agent_id,
            ]);
        });

        return back()->with('success', 'Commission approved.');
    }

    public function rejectCommission(Request $request, Commission $commission)
    {
        $data = $request->validate([
            'reason' => 'required|string|max:255',
        ]);

        DB::transaction(function () use ($commission, $data) {
            $locked = Commission::query()->lockForUpdate()->findOrFail($commission->id);
            $before = ['status' => $locked->status];
            $updated = $this->commissions->reject($locked, $this->actor(), $data['reason']);

            $this->audit->record('commission.rejected', $updated, $before, [
                'status' => $updated->status,
                'rejection_reason' => $updated->rejection_reason,
            ], [
                'order_id' => $updated->order_id,
                'sales_agent_id' => $updated->sales_agent_id,
            ]);
        });

        return back()->with('success', 'Commission rejected.');
    }

    public function storePayout(Request $request)
    {
        $data = $request->validate([
            'sales_agent_id' => 'required|integer|exists:sales_agents,id',
            'commission_ids' => 'required|array|min:1',
            'commission_ids.*' => 'integer|exists:commissions,id',
            'payout_date' => 'required|date',
            'method' => ['required', Rule::in(array_keys(SalesPayout::METHODS))],
            'transaction_reference' => 'nullable|string|max:120',
            'notes' => 'nullable|string|max:500',
        ]);

        $agent = SalesAgent::findOrFail($data['sales_agent_id']);

        $payout = DB::transaction(function () use ($agent, $data) {
            $payout = $this->commissions->recordPayout(
                $agent,
                $data['commission_ids'],
                $data['payout_date'],
                $data['method'],
                $data['transaction_reference'] ?? null,
                $data['notes'] ?? null,
                $this->actor()
            );

            $this->audit->record('payout.recorded', $payout, [], [
                'sales_agent_id' => $agent->id,
                'amount' => (int) $payout->amount,
                'method' => $payout->method,
                'payout_date' => $payout->payout_date?->toDateString(),
                'commission_ids' => array_values($data['commission_ids']),
            ]);

            return $payout;
        });

        return back()->with('success', 'Payout of ' . $payout->amountLabel() . ' recorded for ' . $agent->name() . '.');
    }

    protected function agentAuditSnapshot(User $user, SalesAgent $agent): array
    {
        return [
            'user_id' => (int) $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'role' => $user->role,
            'account_active' => (bool) $user->is_active,
            'is_active' => (bool) $agent->is_active,
            'commission_rate' => (string) $agent->commission_rate,
            'created_by' => $agent->created_by !== null ? (int) $agent->created_by : null,
        ];
    }

    protected function couponAuditSnapshot(Coupon $coupon): array
    {
        return [
            'sales_agent_id' => (int) $coupon->sales_agent_id,
            'code' => '[REDACTED]',
            'discount_type' => $coupon->discount_type,
            'value' => $coupon->value !== null ? (string) $coupon->value : null,
            'min_order_amount' => $coupon->min_order_amount !== null ? (string) $coupon->min_order_amount : null,
            'max_discount_amount' => $coupon->max_discount_amount !== null ? (string) $coupon->max_discount_amount : null,
            'starts_at' => $coupon->starts_at?->toDateTimeString(),
            'expires_at' => $coupon->expires_at?->toDateTimeString(),
            'usage_limit' => $coupon->usage_limit !== null ? (int) $coupon->usage_limit : null,
            'per_student_limit' => (int) $coupon->per_student_limit,
            'is_active' => (bool) $coupon->is_active,
            'created_by' => $coupon->created_by !== null ? (int) $coupon->created_by : null,
        ];
    }

    protected function validDate(mixed $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable $e) {
            return null;
        }
    }
}
