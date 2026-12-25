<?php

namespace App\Http\Controllers;

use App\Models\Commission;
use App\Models\CouponUsage;
use App\Models\Order;
use App\Models\SalesAgent;
use App\Models\SalesPayout;
use App\Services\CouponService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AgentDashboardController extends Controller
{
    public function index(Request $request)
    {
        $user = Auth::user();
        $agent = SalesAgent::query()
            ->where('user_id', $user->id)
            ->with('user')
            ->firstOrFail();

        $coupons = $agent->coupons()
            ->withCount([
                'usages as redeemed_count' => fn ($q) => $q->where('status', CouponUsage::STATUS_REDEEMED),
                'usages as reserved_count' => fn ($q) => $q->where('status', CouponUsage::STATUS_RESERVED)
                    ->where('created_at', '>=', now()->subHours(CouponService::RESERVATION_TTL_HOURS)),
            ])
            ->latest()
            ->get();

        $orders = Order::query()
            ->where('sales_agent_id', $agent->id)
            ->where('status', Order::STATUS_PAID)
            ->with('course:id,title,slug')
            ->latest('paid_at')
            ->get();

        $commissions = Commission::query()
            ->where('sales_agent_id', $agent->id)
            ->with(['coupon:id,code', 'order:id,reference,amount,paid_at,course_id', 'order.course:id,title,slug'])
            ->latest()
            ->get();

        $payouts = SalesPayout::query()
            ->where('sales_agent_id', $agent->id)
            ->latest('payout_date')
            ->orderByDesc('id')
            ->get();

        $orderStats = Order::query()
            ->where('sales_agent_id', $agent->id)
            ->where('status', Order::STATUS_PAID)
            ->selectRaw('COUNT(*) as orders_count, COALESCE(SUM(amount), 0) as revenue, COALESCE(SUM(discount_amount), 0) as discount_total')
            ->first();

        $commissionTotals = [];
        foreach (Commission::STATUSES as $status) {
            $commissionTotals[$status] = ['count' => 0, 'amount' => 0];
        }

        $rows = Commission::query()
            ->where('sales_agent_id', $agent->id)
            ->selectRaw('status, COUNT(*) as count, COALESCE(SUM(commission_amount), 0) as total')
            ->groupBy('status')
            ->get();

        foreach ($rows as $row) {
            if (isset($commissionTotals[$row->status])) {
                $commissionTotals[$row->status] = [
                    'count' => (int) $row->count,
                    'amount' => (int) $row->total,
                ];
            }
        }

        $adjustmentTotal = $agent->adjustmentsTotal();
        $availableBalance = ($commissionTotals['approved']['amount'] ?? 0) - $adjustmentTotal;

        return view('agent.dashboard', [
            'agent' => $agent,
            'coupons' => $coupons,
            'orders' => $orders,
            'commissions' => $commissions,
            'payouts' => $payouts,
            'orderStats' => [
                'orders_count' => (int) ($orderStats->orders_count ?? 0),
                'revenue' => (int) ($orderStats->revenue ?? 0),
                'discount_total' => (int) ($orderStats->discount_total ?? 0),
            ],
            'commissionTotals' => $commissionTotals,
            'adjustmentTotal' => $adjustmentTotal,
            'availableBalance' => $availableBalance,
        ]);
    }
}
