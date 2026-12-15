<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PaymentGatewayTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    private int $orderSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.midtrans.server_key' => 'SB-Mid-server-test',
            'services.midtrans.client_key' => 'SB-Mid-client-test',
            'services.midtrans.is_production' => false,
        ]);
    }

    public function test_buyer_can_create_snap_transaction_and_is_redirected(): void
    {
        Http::fake([
            'app.sandbox.midtrans.com/*' => Http::response([
                'token' => 'snap-token-test',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v4/redirection/snap-token-test',
            ]),
        ]);
        $order = $this->makeOrder();
        $this->loginBuyer();

        $this->post('/pesanan/'.$order->order_number.'/bayar/midtrans')
            ->assertRedirect('https://app.sandbox.midtrans.com/snap/v4/redirection/snap-token-test');

        $payment = Payment::firstOrFail();
        $this->assertSame('gateway', $payment->method);
        $this->assertSame('midtrans', $payment->gateway);
        $this->assertSame(8000, $payment->amount);
        $this->assertSame('snap-token-test', $payment->snap_token);
        $this->assertStringStartsWith($order->order_number.'-', $payment->gateway_order_id);
        $this->assertSame(OrderStatus::AwaitingPayment, $order->fresh()->status);

        Http::assertSent(fn ($request): bool => $request->url() === 'https://app.sandbox.midtrans.com/snap/v1/transactions'
            && $request['transaction_details']['gross_amount'] === 8000
            && $request['transaction_details']['order_id'] === $payment->gateway_order_id);
    }

    public function test_gateway_option_disabled_when_not_configured(): void
    {
        config(['services.midtrans.server_key' => null]);
        $order = $this->makeOrder();
        $this->loginBuyer();

        $this->get('/pesanan/'.$order->order_number.'/bayar')
            ->assertOk()
            ->assertSee('Pembayaran otomatis belum aktif');

        $this->post('/pesanan/'.$order->order_number.'/bayar/midtrans')
            ->assertRedirect('/pesanan/'.$order->order_number.'/bayar')
            ->assertSessionHas('error');

        $this->assertSame(0, Payment::count());
    }

    public function test_settlement_webhook_confirms_payment_and_moves_order_to_processing(): void
    {
        $order = $this->makeOrder();
        $payment = $this->makeGatewayPayment($order);

        $this->postJson('/midtrans/notifikasi', $this->notification($payment, 'settlement'))
            ->assertOk();

        $payment->refresh();
        $this->assertSame(PaymentStatus::Confirmed, $payment->status);
        $this->assertNotNull($payment->paid_at);
        $this->assertNotNull($payment->verified_at);
        $this->assertNull($payment->verified_by);
        $this->assertSame(OrderStatus::Processing, $order->fresh()->status);
    }

    public function test_duplicate_settlement_webhook_is_idempotent(): void
    {
        $order = $this->makeOrder();
        $payment = $this->makeGatewayPayment($order);
        $payload = $this->notification($payment, 'settlement');

        $this->postJson('/midtrans/notifikasi', $payload)->assertOk();
        $logsAfterFirst = $order->statusLogs()->count();

        $this->postJson('/midtrans/notifikasi', $payload)->assertOk();

        $this->assertSame($logsAfterFirst, $order->statusLogs()->count());
        $this->assertSame(OrderStatus::Processing, $order->fresh()->status);
        $this->assertSame(1, Payment::count());
    }

    public function test_webhook_with_invalid_signature_is_rejected(): void
    {
        $order = $this->makeOrder();
        $payment = $this->makeGatewayPayment($order);
        $payload = $this->notification($payment, 'settlement');
        $payload['signature_key'] = str_repeat('0', 128);

        $this->postJson('/midtrans/notifikasi', $payload)->assertForbidden();

        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertSame(OrderStatus::AwaitingPayment, $order->fresh()->status);
    }

    public function test_webhook_with_amount_mismatch_is_rejected(): void
    {
        $order = $this->makeOrder();
        $payment = $this->makeGatewayPayment($order);
        $payload = $this->notification($payment, 'settlement', '1000.00');

        $this->postJson('/midtrans/notifikasi', $payload)->assertUnprocessable();

        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertSame(OrderStatus::AwaitingPayment, $order->fresh()->status);
    }

    public function test_expire_webhook_rejects_gateway_payment_and_buyer_can_retry(): void
    {
        $order = $this->makeOrder();
        $payment = $this->makeGatewayPayment($order);

        $this->postJson('/midtrans/notifikasi', $this->notification($payment, 'expire'))
            ->assertOk();

        $payment->refresh();
        $this->assertSame(PaymentStatus::Rejected, $payment->status);
        $this->assertSame('Pembayaran Midtrans kedaluwarsa.', $payment->owner_note);
        $this->assertSame(OrderStatus::AwaitingPayment, $order->fresh()->status);
    }

    public function test_pending_webhook_keeps_order_awaiting_payment(): void
    {
        $order = $this->makeOrder();
        $payment = $this->makeGatewayPayment($order);

        $this->postJson('/midtrans/notifikasi', $this->notification($payment, 'pending'))
            ->assertOk();

        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertSame('pending', $payment->fresh()->gateway_status);
        $this->assertSame(OrderStatus::AwaitingPayment, $order->fresh()->status);
    }

    public function test_manual_proof_upload_still_works_and_cancels_pending_gateway(): void
    {
        Storage::fake('local');
        $order = $this->makeOrder();
        $gatewayPayment = $this->makeGatewayPayment($order);
        $this->loginBuyer();

        $this->post('/pesanan/'.$order->order_number.'/bayar', [
            'sender_name' => 'Rina Kusuma',
            'proof' => UploadedFile::fake()->image('bukti.png'),
        ])->assertRedirect('/akun/pesanan/'.$order->order_number);

        $this->assertSame(PaymentStatus::Rejected, $gatewayPayment->fresh()->status);
        $manual = Payment::where('method', 'manual')->firstOrFail();
        $this->assertSame(PaymentStatus::Pending, $manual->status);
        $this->assertSame(OrderStatus::AwaitingConfirmation, $order->fresh()->status);
    }

    public function test_finish_url_does_not_mark_order_paid(): void
    {
        $order = $this->makeOrder();
        $this->makeGatewayPayment($order);
        $this->loginBuyer();

        $this->get('/pesanan/'.$order->order_number.'/bayar/selesai')
            ->assertRedirect('/akun/pesanan/'.$order->order_number);

        $this->assertSame(OrderStatus::AwaitingPayment, $order->fresh()->status);
        $this->assertSame(PaymentStatus::Pending, Payment::firstOrFail()->status);
    }

    private function notification(Payment $payment, string $transactionStatus, string $grossAmount = '8000.00'): array
    {
        $statusCode = $transactionStatus === 'pending' ? '201' : '200';

        return [
            'order_id' => $payment->gateway_order_id,
            'status_code' => $statusCode,
            'gross_amount' => $grossAmount,
            'transaction_status' => $transactionStatus,
            'transaction_id' => 'transaksi-test-1',
            'payment_type' => 'qris',
            'signature_key' => hash('sha512', $payment->gateway_order_id.$statusCode.$grossAmount.config('services.midtrans.server_key')),
        ];
    }

    private function makeGatewayPayment(Order $order): Payment
    {
        return Payment::create([
            'order_id' => $order->id,
            'method' => 'gateway',
            'gateway' => 'midtrans',
            'gateway_order_id' => $order->order_number.'-TEST1234',
            'gateway_status' => 'pending',
            'snap_token' => 'snap-token-test',
            'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v4/redirection/snap-token-test',
            'amount' => 8000,
            'status' => PaymentStatus::Pending,
        ]);
    }

    private function makeOrder(): Order
    {
        $variant = ProductVariant::firstOrFail();
        $this->orderSequence++;

        $order = Order::create([
            'order_number' => 'TB-'.now()->format('Ymd').'-'.str_pad((string) $this->orderSequence, 4, '0', STR_PAD_LEFT),
            'user_id' => $this->buyer()->id,
            'fulfillment_method' => 'pickup',
            'recipient_name' => 'Rina Kusuma',
            'recipient_phone' => '081388214402',
            'shipping_address' => null,
            'shipping_latitude' => null,
            'shipping_longitude' => null,
            'shipping_distance_km' => null,
            'shipping_fee' => 0,
            'note' => null,
            'payment_due_at' => now()->addDay(),
            'pickup_date' => now()->addDay()->toDateString(),
            'estimated_arrival' => null,
        ]);
        $order->items()->create([
            'product_variant_id' => $variant->id,
            'product_name' => $variant->product->name,
            'variant_label' => $variant->label() ?: null,
            'unit_name' => $variant->unit->name,
            'price' => 8000,
            'quantity' => 1,
        ]);
        $order->statusLogs()->create([
            'status' => OrderStatus::AwaitingPayment,
            'changed_by' => null,
            'note' => null,
        ]);

        return $order->fresh();
    }

    private function loginBuyer(): void
    {
        $this->post('/login', ['email' => 'user@mail.com', 'password' => 'user-test-123'])
            ->assertRedirect('/produk');
    }

    private function buyer(): User
    {
        return User::where('email', 'user@mail.com')->firstOrFail();
    }
}
