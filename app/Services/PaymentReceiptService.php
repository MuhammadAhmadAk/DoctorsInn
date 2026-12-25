<?php

namespace App\Services;

use App\Models\Order;

class PaymentReceiptService
{
    public function view(Order $order, bool $adminMode = false)
    {
        $order->loadMissing(['user', 'course']);

        return response()->view('receipts.payment', $this->payload($order, $adminMode), 200, [
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    public function download(Order $order, bool $adminMode = false)
    {
        $order->loadMissing(['user', 'course']);

        $html = view('receipts.payment', $this->payload($order, $adminMode, true))->render();
        $reference = preg_replace('/[^A-Za-z0-9._-]/', '-', (string) $order->reference) ?: (string) $order->id;
        $filename = 'DoctorsInnElite-Receipt-' . $reference . '.html';

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    protected function payload(Order $order, bool $adminMode, bool $downloadMode = false): array
    {
        return [
            'order' => $order,
            'student' => $order->user,
            'course' => $order->course,
            'adminMode' => $adminMode,
            'downloadMode' => $downloadMode,
        ];
    }
}
