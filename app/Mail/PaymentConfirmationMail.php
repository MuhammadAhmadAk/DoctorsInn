<?php

namespace App\Mail;

use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class PaymentConfirmationMail extends Mailable
{
    use Queueable, SerializesModels;

    public string $receiptUrl;
    public string $downloadUrl;

    public function __construct(public Order $order)
    {
        $this->order->loadMissing(['user', 'course']);
        $this->receiptUrl = route('student.receipt', ['reference' => $this->order->reference]);
        $this->downloadUrl = route('student.receipt.download', ['reference' => $this->order->reference]);
    }

    public function build()
    {
        $data = [
            'order' => $this->order,
            'user' => $this->order->user,
            'course' => $this->order->course,
            'receiptUrl' => $this->receiptUrl,
            'downloadUrl' => $this->downloadUrl,
        ];

        return $this->subject('Payment confirmed — ' . $this->order->reference . ' | DoctorsInnElite')
            ->view('emails.payment-confirmation', $data)
            ->text('emails.payment-confirmation-text', $data);
    }
}
