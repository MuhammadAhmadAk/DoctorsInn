<?php

namespace App\Services;

use App\Mail\PaymentConfirmationMail;
use App\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

class PaymentConfirmationMailer
{
    public const META_KEY = 'payment_confirmation_email';

    public function prepare(Order $order): void
    {
        $meta = is_array($order->meta) ? $order->meta : [];

        if (! isset($meta[self::META_KEY])) {
            $meta[self::META_KEY] = [
                'status' => 'pending',
                'queued_at' => now()->toIso8601String(),
            ];
            $order->meta = $meta;
        }
    }

    public function sendForOrder(Order $order): bool
    {
        $orderId = (int) $order->id;

        $claimed = DB::transaction(function () use ($orderId) {
            $locked = Order::query()->lockForUpdate()->find($orderId);

            if (! $locked || ! $locked->isPaid()) {
                return false;
            }

            $meta = is_array($locked->meta) ? $locked->meta : [];
            $state = $meta[self::META_KEY] ?? null;

            if (! is_array($state) || ($state['status'] ?? null) !== 'pending') {
                return false;
            }

            $state['status'] = 'sending';
            $state['started_at'] = now()->toIso8601String();
            $meta[self::META_KEY] = $state;
            $locked->meta = $meta;
            $locked->save();

            return true;
        });

        if (! $claimed) {
            return false;
        }

        return $this->deliver($orderId);
    }

    /**
     * Explicitly retry a previously failed confirmation email for a paid order.
     * Never claims sent, sending, pending, or unpaid orders, so successful
     * confirmations cannot be duplicated by repeated retries.
     */
    public function retryFailed(Order $order): string
    {
        $orderId = (int) $order->id;

        $claimed = DB::transaction(function () use ($orderId) {
            $locked = Order::query()->lockForUpdate()->find($orderId);

            if (! $locked || ! $locked->isPaid()) {
                return false;
            }

            $meta = is_array($locked->meta) ? $locked->meta : [];
            $state = $meta[self::META_KEY] ?? null;

            if (! is_array($state) || ($state['status'] ?? null) !== 'failed') {
                return false;
            }

            $state['status'] = 'sending';
            $state['started_at'] = now()->toIso8601String();
            $state['retried_at'] = now()->toIso8601String();
            $state['retry_count'] = (int) ($state['retry_count'] ?? 0) + 1;
            $meta[self::META_KEY] = $state;
            $locked->meta = $meta;
            $locked->save();

            return true;
        });

        if (! $claimed) {
            return 'not_eligible';
        }

        return $this->deliver($orderId) ? 'sent' : 'failed';
    }

    protected function deliver(int $orderId): bool
    {
        $order = Order::query()->with(['user', 'course'])->find($orderId);

        if ($order && $order->user && $order->user->isDeletedAccount()) {
            $this->record($orderId, [
                'status' => 'skipped',
                'skipped_at' => now()->toIso8601String(),
                'reason' => 'Student account deleted',
            ]);

            return false;
        }

        if (! $order || ! $order->user || empty($order->user->email)) {
            $this->record($orderId, [
                'status' => 'failed',
                'failed_at' => now()->toIso8601String(),
                'error_class' => 'MissingRecipient',
            ]);

            Log::warning('Payment confirmation email skipped: missing student email', [
                'order' => $order?->reference,
            ]);

            return false;
        }

        try {
            Mail::to($order->user->email, $order->user->name ?: null)
                ->send(new PaymentConfirmationMail($order));

            $this->record($orderId, [
                'status' => 'sent',
                'sent_at' => now()->toIso8601String(),
            ]);

            return true;
        } catch (Throwable $e) {
            $this->record($orderId, [
                'status' => 'failed',
                'failed_at' => now()->toIso8601String(),
                'error_class' => get_class($e),
            ]);

            Log::warning('Payment confirmation email could not be sent', [
                'order' => $order->reference,
                'error_class' => get_class($e),
                'error' => Str::limit($this->redact((string) $e->getMessage()), 250),
            ]);

            return false;
        }
    }

    protected function record(int $orderId, array $patch): void
    {
        DB::transaction(function () use ($orderId, $patch) {
            $locked = Order::query()->lockForUpdate()->find($orderId);

            if (! $locked) {
                return;
            }

            $meta = is_array($locked->meta) ? $locked->meta : [];
            $current = $meta[self::META_KEY] ?? [];
            $meta[self::META_KEY] = array_merge(is_array($current) ? $current : [], $patch);
            $locked->meta = $meta;
            $locked->save();
        });
    }

    protected function redact(string $message): string
    {
        $password = (string) config('mail.mailers.smtp.password');
        $username = (string) config('mail.mailers.smtp.username');

        $secrets = array_filter([
            $password,
            str_replace(' ', '', $password),
            $username,
        ]);

        foreach ($secrets as $secret) {
            $message = str_replace($secret, '[REDACTED]', $message);
        }

        return preg_replace('/\s+/', ' ', $message) ?: '';
    }
}
