<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class MidtransService
{
    public function __construct(
        private OrderService $orderService,
        private OrderStatusService $statusService,
    ) {}

    public function isConfigured(): bool
    {
        return filled(config('services.midtrans.server_key'));
    }

    public function createSnapPayment(Order $order): array
    {
        if (! $this->isConfigured()) {
            return ['error' => 'Pembayaran otomatis belum aktif. Silakan transfer manual dan unggah buktinya.'];
        }

        return Cache::lock('midtrans-create-'.$order->id, 30)->block(10, function () use ($order): array {
            $prepared = $this->statusService->withLockedOrder($order->id, function (Order $order): array {
                if ($this->orderService->expireIfOverdue($order)) {
                    return ['error' => 'Batas waktu pembayaran sudah lewat, pesanan dibatalkan otomatis.'];
                }

                if ($order->status !== OrderStatus::AwaitingPayment) {
                    return ['error' => 'Pesanan ini sudah tidak menunggu pembayaran.'];
                }

                $pending = $order->payments()
                    ->where('method', 'gateway')
                    ->where('status', PaymentStatus::Pending)
                    ->latest('id')
                    ->lockForUpdate()
                    ->first();

                if ($pending !== null && filled($pending->redirect_url)) {
                    return ['redirect_url' => $pending->redirect_url];
                }

                if ($pending !== null) {
                    $this->rejectGatewayPayment($pending, 'Transaksi Midtrans sebelumnya tidak selesai dibuat.');
                }

                $order->loadMissing('items', 'user');

                $payment = $order->payments()->create([
                    'method' => 'gateway',
                    'gateway' => 'midtrans',
                    'gateway_order_id' => $order->order_number.'-'.Str::upper(Str::random(8)),
                    'gateway_status' => 'pending',
                    'amount' => $order->total,
                    'status' => PaymentStatus::Pending,
                ]);

                return ['payment_id' => $payment->id];
            });

            if (isset($prepared['error']) || isset($prepared['redirect_url'])) {
                return $prepared;
            }

            $payment = Payment::with('order.user')->findOrFail($prepared['payment_id']);

            return $this->requestSnapToken($payment);
        });
    }

    public function handleNotification(array $payload): array
    {
        $gatewayOrderId = (string) ($payload['order_id'] ?? '');
        $statusCode = (string) ($payload['status_code'] ?? '');
        $grossAmount = (string) ($payload['gross_amount'] ?? '');
        $signature = (string) ($payload['signature_key'] ?? '');
        $transactionStatus = (string) ($payload['transaction_status'] ?? '');

        if ($gatewayOrderId === '' || $statusCode === '' || $grossAmount === '' || $signature === '' || $transactionStatus === '') {
            return ['status' => 422, 'message' => 'Notifikasi tidak lengkap.'];
        }

        if (! $this->isConfigured()) {
            return ['status' => 503, 'message' => 'Pembayaran otomatis belum aktif.'];
        }

        $expected = hash('sha512', $gatewayOrderId.$statusCode.$grossAmount.config('services.midtrans.server_key'));

        if (! hash_equals($expected, $signature)) {
            Log::warning('Notifikasi Midtrans ditolak karena tanda tangan tidak cocok.', [
                'gateway_order_id' => $gatewayOrderId,
            ]);

            return ['status' => 403, 'message' => 'Tanda tangan tidak cocok.'];
        }

        $payment = Payment::query()
            ->where('method', 'gateway')
            ->where('gateway_order_id', $gatewayOrderId)
            ->first();

        if ($payment === null) {
            return ['status' => 404, 'message' => 'Transaksi tidak ditemukan.'];
        }

        return $this->statusService->withLockedOrder($payment->order_id, function (Order $order) use ($payment, $payload, $grossAmount, $transactionStatus): array {
            $payment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $order->loadMissing('items');

            if ((int) round((float) $grossAmount) !== $order->total || (int) $payment->amount !== $order->total) {
                Log::warning('Notifikasi Midtrans ditolak karena jumlah tidak sama dengan total pesanan.', [
                    'gateway_order_id' => $payment->gateway_order_id,
                    'order_number' => $order->order_number,
                ]);

                return ['status' => 422, 'message' => 'Jumlah pembayaran tidak sama dengan total pesanan.'];
            }

            $fraudStatus = (string) ($payload['fraud_status'] ?? '');
            $isPaid = $transactionStatus === 'settlement'
                || ($transactionStatus === 'capture' && $fraudStatus !== 'deny' && $fraudStatus !== 'challenge');
            $isFailed = in_array($transactionStatus, ['deny', 'cancel', 'expire', 'failure'], true)
                || ($transactionStatus === 'capture' && $fraudStatus === 'deny');

            if ($payment->status === PaymentStatus::Confirmed && $isPaid) {
                return ['status' => 200, 'message' => 'Pembayaran sudah tercatat.'];
            }

            if ($isPaid) {
                return $this->confirmGatewayPayment($order, $payment, $payload, $transactionStatus);
            }

            if ($isFailed) {
                if ($payment->status === PaymentStatus::Pending) {
                    $this->rejectGatewayPayment($payment, $this->failureNote($transactionStatus), $transactionStatus, $payload);
                }

                return ['status' => 200, 'message' => 'Pembayaran tidak berhasil, pembeli bisa mencoba lagi.'];
            }

            if ($payment->status === PaymentStatus::Pending) {
                $payment->update([
                    'gateway_status' => $transactionStatus,
                    'gateway_transaction_id' => $payload['transaction_id'] ?? $payment->gateway_transaction_id,
                ]);
            }

            return ['status' => 200, 'message' => 'Notifikasi diterima.'];
        });
    }

    private function requestSnapToken(Payment $payment): array
    {
        $order = $payment->order;
        $baseUrl = config('services.midtrans.is_production')
            ? 'https://app.midtrans.com'
            : 'https://app.sandbox.midtrans.com';

        try {
            $response = Http::withBasicAuth((string) config('services.midtrans.server_key'), '')
                ->acceptJson()
                ->timeout(15)
                ->post($baseUrl.'/snap/v1/transactions', [
                    'transaction_details' => [
                        'order_id' => $payment->gateway_order_id,
                        'gross_amount' => (int) $payment->amount,
                    ],
                    'customer_details' => [
                        'first_name' => $order->recipient_name,
                        'email' => $order->user?->email,
                        'phone' => $order->recipient_phone,
                    ],
                    'callbacks' => [
                        'finish' => route('orders.payment.finish', $order->order_number),
                    ],
                ]);
        } catch (Throwable) {
            $this->rejectGatewayPayment($payment, 'Gagal menghubungi Midtrans.');

            return ['error' => 'Gagal menghubungi Midtrans. Coba lagi atau transfer manual.'];
        }

        $token = $response->json('token');
        $redirectUrl = $response->json('redirect_url');

        if (! $response->successful() || blank($token) || blank($redirectUrl)) {
            Log::warning('Pembuatan transaksi Midtrans gagal.', [
                'gateway_order_id' => $payment->gateway_order_id,
                'http_status' => $response->status(),
            ]);
            $this->rejectGatewayPayment($payment, 'Gagal membuat transaksi Midtrans.');

            return ['error' => 'Gagal membuat transaksi Midtrans. Coba lagi atau transfer manual.'];
        }

        $payment->update([
            'snap_token' => $token,
            'redirect_url' => $redirectUrl,
        ]);

        return ['redirect_url' => $redirectUrl];
    }

    private function confirmGatewayPayment(Order $order, Payment $payment, array $payload, string $transactionStatus): array
    {
        $otherActive = $order->payments()
            ->whereKeyNot($payment->id)
            ->whereIn('status', [PaymentStatus::Pending, PaymentStatus::Confirmed])
            ->lockForUpdate()
            ->exists();

        if ($otherActive) {
            $payment->update([
                'status' => PaymentStatus::Rejected,
                'gateway_status' => $transactionStatus,
                'gateway_transaction_id' => $payload['transaction_id'] ?? $payment->gateway_transaction_id,
                'paid_at' => now(),
                'owner_note' => 'Dana Midtrans diterima, tetapi pesanan sudah dibayar dengan cara lain. Perlu pengembalian dana ke pembeli.',
                'verified_by' => null,
                'verified_at' => now(),
            ]);

            return ['status' => 200, 'message' => 'Pembayaran tercatat, perlu pemeriksaan toko.'];
        }

        $payment->update([
            'status' => PaymentStatus::Confirmed,
            'gateway_status' => $transactionStatus,
            'gateway_transaction_id' => $payload['transaction_id'] ?? $payment->gateway_transaction_id,
            'paid_at' => now(),
            'owner_note' => null,
            'verified_by' => null,
            'verified_at' => now(),
        ]);

        if ($order->status === OrderStatus::AwaitingPayment || $order->status === OrderStatus::AwaitingConfirmation) {
            $this->statusService->transition($order, OrderStatus::Processing, null, 'Pembayaran Midtrans terkonfirmasi otomatis.');
        } elseif ($order->status === OrderStatus::Cancelled) {
            $payment->update([
                'owner_note' => 'Dana Midtrans diterima setelah pesanan dibatalkan. Perlu pengembalian dana ke pembeli.',
            ]);
        }

        return ['status' => 200, 'message' => 'Pembayaran terkonfirmasi.'];
    }

    private function rejectGatewayPayment(Payment $payment, string $note, ?string $gatewayStatus = null, array $payload = []): void
    {
        $payment->update([
            'status' => PaymentStatus::Rejected,
            'gateway_status' => $gatewayStatus ?? $payment->gateway_status,
            'gateway_transaction_id' => $payload['transaction_id'] ?? $payment->gateway_transaction_id,
            'owner_note' => $note,
            'verified_by' => null,
            'verified_at' => now(),
        ]);
    }

    private function failureNote(string $transactionStatus): string
    {
        return match ($transactionStatus) {
            'expire' => 'Pembayaran Midtrans kedaluwarsa.',
            'cancel' => 'Pembayaran Midtrans dibatalkan.',
            'deny' => 'Pembayaran Midtrans ditolak.',
            default => 'Pembayaran Midtrans gagal.',
        };
    }
}
