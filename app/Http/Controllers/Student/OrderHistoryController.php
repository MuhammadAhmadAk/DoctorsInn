<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class OrderHistoryController extends Controller
{
    public function index(Request $request)
    {
        $orders = Order::query()
            ->where('user_id', Auth::id())
            ->with(['course', 'enrollment', 'coupon'])
            ->latest('created_at')
            ->latest('id')
            ->paginate(10)
            ->withQueryString();

        return view('student.orders.index', compact('orders'));
    }

    public function show(Request $request, string $reference)
    {
        $order = Order::query()
            ->where('reference', $reference)
            ->where('user_id', Auth::id())
            ->with(['course', 'enrollment', 'coupon'])
            ->firstOrFail();

        return view('student.orders.show', compact('order'));
    }
}
