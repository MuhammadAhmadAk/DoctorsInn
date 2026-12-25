<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\PaymentReceiptService;
use Illuminate\Support\Facades\Auth;

class PaymentReceiptController extends Controller
{
    public function __construct(protected PaymentReceiptService $receipts)
    {
    }

    public function student(string $reference)
    {
        return $this->receipts->view($this->studentOrder($reference));
    }

    public function studentDownload(string $reference)
    {
        return $this->receipts->download($this->studentOrder($reference));
    }

    protected function studentOrder(string $reference): Order
    {
        $order = Order::query()
            ->where('reference', $reference)
            ->where('user_id', Auth::id())
            ->firstOrFail();

        abort_unless($order->isPaid(), 404);

        return $order;
    }
}
