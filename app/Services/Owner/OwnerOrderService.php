<?php

namespace App\Services\Owner;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Exceptions\OwnerActionException;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\User;
use App\Services\OrderStatusService;
use App\Services\PaymentService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class OwnerOrderService
{
    public function __construct(
        private OrderStatusService $statusService,
        private PaymentService $paymentService,
    ) {}

    public function list(array $filters): array
    {
        $orders = $this->baseQuery($filters)
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query->whereHas('latestStatus', fn (Builder $statusQuery) => $statusQuery->where('status', $status)))
            ->when(($filters['sort'] ?? 'created_at') === 'total',
                fn (Builder $query) => $query->orderByRaw('(items_total + orders.shipping_fee) '.($filters['dir'] ?? 'desc')),
                fn (Builder $query) => $query->orderBy('orders.created_at', $filters['dir'] ?? 'desc'))
            ->orderByDesc('orders.id')
            ->paginate(15)
            ->withQueryString();

        $orders->through(fn (Order $order): array => [
            'number' => $order->order_number,
            'buyer' => $order->user?->name ?? 'Pembeli dihapus',
            'recipient_name' => $order->recipient_name,
            'created_at' => $order->created_at->toIso8601String(),
            'fulfillment' => $order->fulfillment_method,
            'status' => $order->status->value,
            'total' => (int) $order->items_total + $order->shipping_fee,
            'pickup_date' => $order->pickup_date?->toDateString(),
            'overdue' => $order->status === OrderStatus::ReadyForPickup && $order->pickup_date !== null && $order->pickup_date->isBefore(CarbonImmutable::today()),
        ]);

        return ['orders' => $orders, 'statusCounts' => $this->statusCounts($filters)];
    }

    public function detail(string $number): array
    {
        $order = Order::query()
            ->where('order_number', $number)
            ->with([
                'user',
                'latestStatus',
                'items.productVariant.product.images' => fn ($query) => $query->orderBy('sort_order'),
                'payments' => fn ($query) => $query->latest('id'),
                'statusLogs',
            ])
            ->firstOrFail();

        $detail = OwnerPresenter::orderDetail($order);
        if ($detail['proof'] !== null && $detail['proof']['method'] === 'manual') {
            $detail['proof']['duplicate_of'] = $this->duplicateProofOrders($order);
            $detail['proof']['file_missing'] = ! Storage::disk('local')->exists((string) $order->payments->first()?->proof_path);
        }

        return $detail;
    }

    private function duplicateProofOrders(Order $order): array
    {
        $payment = $order->payments->first();
        if ($payment === null) {
            return [];
        }

        $hash = $this->paymentService->hashFor($payment);
        if ($hash === null) {
            return [];
        }

        return Payment::query()
            ->where('proof_hash', $hash)
            ->whereKeyNot($payment->id)
            ->whereIn('status', [PaymentStatus::Pending, PaymentStatus::Confirmed])
            ->with('order:id,order_number')
            ->get()
            ->map(fn (Payment $other): ?string => $other->order?->order_number)
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    public function confirmPayment(User $owner, string $number): void
    {
        $this->locked($number, function (Order $order) use ($owner): void {
            $payment = $this->pendingPayment($order);
            if ($order->status !== OrderStatus::AwaitingConfirmation || $payment === null) {
                throw new OwnerActionException('Pembayaran tidak bisa dikonfirmasi untuk status pesanan ini.');
            }

            $payment->update([
                'status' => PaymentStatus::Confirmed,
                'owner_note' => null,
                'verified_by' => $owner->id,
                'verified_at' => now(),
            ]);
            $this->statusService->transition($order, OrderStatus::Processing, $owner->id);
        });
    }

    public function rejectPayment(User $owner, string $number, string $reason): void
    {
        $this->locked($number, function (Order $order) use ($owner, $reason): void {
            $payment = $this->pendingPayment($order);
            if ($order->status !== OrderStatus::AwaitingConfirmation || $payment === null) {
                throw new OwnerActionException('Bukti transfer tidak bisa ditolak untuk status pesanan ini.');
            }

            $payment->update([
                'status' => PaymentStatus::Rejected,
                'owner_note' => $reason,
                'verified_by' => $owner->id,
                'verified_at' => now(),
            ]);
            $this->statusService->transition($order, OrderStatus::AwaitingPayment, $owner->id, 'Bukti transfer ditolak: '.$reason);
        });
    }

    public function ship(User $owner, string $number, string $estimatedArrival): void
    {
        $this->locked($number, function (Order $order) use ($owner, $estimatedArrival): void {
            if ($order->isPickup() || $order->status !== OrderStatus::Processing) {
                throw new OwnerActionException('Pesanan tidak bisa dikirim untuk status ini.');
            }
            if (! OwnerPresenter::isOpenDate($estimatedArrival)) {
                throw new OwnerActionException('Tanggal itu toko tutup. Pilih tanggal lain.');
            }

            $order->update(['estimated_arrival' => $estimatedArrival]);
            $label = CarbonImmutable::parse($estimatedArrival)->translatedFormat('D, j M');
            $this->statusService->transition($order, OrderStatus::Shipped, $owner->id, 'Estimasi tiba '.$label.'.');
        });
    }

    public function markReady(User $owner, string $number): void
    {
        $this->locked($number, function (Order $order) use ($owner): void {
            if (! $order->isPickup() || $order->status !== OrderStatus::Processing) {
                throw new OwnerActionException('Pesanan tidak bisa ditandai siap diambil untuk status ini.');
            }

            $this->statusService->transition($order, OrderStatus::ReadyForPickup, $owner->id);
        });
    }

    public function complete(User $owner, string $number): void
    {
        $this->locked($number, function (Order $order) use ($owner): void {
            if (! in_array($order->status, [OrderStatus::Shipped, OrderStatus::ReadyForPickup], true)) {
                throw new OwnerActionException('Pesanan belum bisa ditandai selesai.');
            }

            $this->statusService->transition($order, OrderStatus::Completed, $owner->id);
        });
    }

    public function cancel(User $owner, string $number, string $reason): void
    {
        $this->locked($number, function (Order $order) use ($owner, $reason): void {
            $cancellable = [OrderStatus::AwaitingPayment, OrderStatus::AwaitingConfirmation, OrderStatus::Processing, OrderStatus::ReadyForPickup];
            if (! in_array($order->status, $cancellable, true)) {
                throw new OwnerActionException('Pesanan tidak bisa dibatalkan untuk status ini.');
            }

            $payment = $this->pendingPayment($order);
            if ($payment !== null) {
                $payment->update([
                    'status' => PaymentStatus::Rejected,
                    'owner_note' => $reason,
                    'verified_by' => $owner->id,
                    'verified_at' => now(),
                ]);
            }

            $this->statusService->transition($order, OrderStatus::Cancelled, $owner->id, $reason);

            foreach ($order->items()->selectRaw('product_variant_id, sum(quantity) as quantity')->groupBy('product_variant_id')->get() as $item) {
                $order->stockMovements()->create([
                    'product_variant_id' => $item->product_variant_id,
                    'type' => 'cancellation',
                    'quantity' => (int) $item->quantity,
                    'note' => $reason,
                ]);
            }
        });
    }

    public function changePickupDate(User $owner, string $number, string $pickupDate): string
    {
        return $this->locked($number, function (Order $order) use ($pickupDate): string {
            $editable = [OrderStatus::AwaitingPayment, OrderStatus::AwaitingConfirmation, OrderStatus::Processing, OrderStatus::ReadyForPickup];
            if (! $order->isPickup() || ! in_array($order->status, $editable, true)) {
                throw new OwnerActionException('Tanggal ambil tidak bisa diubah untuk pesanan ini.');
            }
            if (! OwnerPresenter::isOpenDate($pickupDate)) {
                throw new OwnerActionException('Tanggal itu toko tutup. Pilih tanggal lain.');
            }

            $order->update(['pickup_date' => $pickupDate]);

            return CarbonImmutable::parse($pickupDate)->translatedFormat('D, j M');
        });
    }

    public function proofFile(string $number): array
    {
        $order = Order::where('order_number', $number)->firstOrFail();
        $payment = $order->payments()->latest('id')->first();
        abort_if($payment === null, 404);

        $path = $payment->proof_path;
        abort_unless(is_string($path) && preg_match('#^payment_proofs/[A-Za-z0-9]{40}\.(jpg|jpeg|png|webp)$#', $path) === 1, 404);

        $disk = Storage::disk('local');
        $root = realpath($disk->path('payment_proofs'));
        $file = realpath($disk->path($path));
        abort_if($root === false || $file === false || ! str_starts_with($file, $root.DIRECTORY_SEPARATOR) || ! is_file($file), 404);

        $mime = mime_content_type($file);
        abort_unless(in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true), 404);

        return ['path' => $file, 'mime' => $mime, 'name' => 'bukti-'.$order->order_number.'.'.pathinfo($file, PATHINFO_EXTENSION)];
    }

    private function baseQuery(array $filters): Builder
    {
        return Order::query()
            ->select('orders.*')
            ->selectSub(
                OrderItem::query()->selectRaw('coalesce(sum(price * quantity), 0)')->whereColumn('order_items.order_id', 'orders.id'),
                'items_total',
            )
            ->with(['user', 'latestStatus'])
            ->when($filters['q'] ?? null, function (Builder $query, string $search): void {
                $like = OwnerPresenter::like($search);
                $query->where(function (Builder $query) use ($like): void {
                    $query->whereRaw("orders.order_number like ? escape '!'", [$like])
                        ->orWhereRaw("orders.recipient_name like ? escape '!'", [$like])
                        ->orWhereRaw("orders.recipient_phone like ? escape '!'", [$like])
                        ->orWhereHas('user', fn (Builder $user) => $user
                            ->whereRaw("name like ? escape '!'", [$like])
                            ->orWhereRaw("email like ? escape '!'", [$like])
                            ->orWhereRaw("phone like ? escape '!'", [$like]));
                });
            })
            ->when($filters['method'] ?? null, fn (Builder $query, string $method) => $query->where('orders.fulfillment_method', $method))
            ->when($filters['from'] ?? null, fn (Builder $query, string $from) => $query->where('orders.created_at', '>=', CarbonImmutable::parse($from)->startOfDay()))
            ->when($filters['to'] ?? null, fn (Builder $query, string $to) => $query->where('orders.created_at', '<=', CarbonImmutable::parse($to)->endOfDay()));
    }

    private function statusCounts(array $filters): array
    {
        $ids = $this->baseQuery($filters)->pluck('orders.id');

        $counts = DB::table('order_status_logs')
            ->whereIn('order_id', $ids)
            ->whereIn('id', DB::table('order_status_logs')->selectRaw('max(id)')->groupBy('order_id'))
            ->groupBy('status')
            ->selectRaw('status, count(*) as total')
            ->pluck('total', 'status');

        return collect(OrderStatus::cases())
            ->mapWithKeys(fn (OrderStatus $status) => [$status->value => (int) ($counts[$status->value] ?? 0)])
            ->all() + ['all' => $ids->count()];
    }

    private function locked(string $number, callable $callback): mixed
    {
        $orderId = Order::where('order_number', $number)->value('id');
        abort_if($orderId === null, 404);

        return $this->statusService->withLockedOrder((int) $orderId, $callback);
    }

    private function pendingPayment(Order $order): ?Payment
    {
        return $order->payments()
            ->where('method', 'manual')
            ->where('status', PaymentStatus::Pending)
            ->latest('id')
            ->lockForUpdate()
            ->first();
    }
}
