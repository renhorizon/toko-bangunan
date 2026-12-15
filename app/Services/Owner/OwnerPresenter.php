<?php

namespace App\Services\Owner;

use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\StoreSale;
use App\Models\StoreSetting;
use Carbon\CarbonImmutable;

class OwnerPresenter
{
    public static function like(string $search): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($search)).'%';
    }

    public static function likeWords(string $search): array
    {
        $words = preg_split('/\s+/', trim($search), 6, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_map(fn (string $word): string => self::like($word), $words);
    }

    public static function webImage(?string $url): ?string
    {
        return $url === null || preg_match('/\.(jpe?g|png|webp|avif)$/i', $url) ? $url : $url.'.webp';
    }

    public static function variantName(ProductVariant $variant): string
    {
        $productName = $variant->product->name;
        $brand = $variant->brandName();

        return implode(' ', array_filter([
            $productName,
            $brand !== null && str_contains($productName, $brand) ? null : $brand,
            $variant->variant_name,
        ]));
    }

    public static function movementLabel(string $type): string
    {
        return match ($type) {
            'stock_in' => 'Barang masuk',
            'adjustment' => 'Koreksi',
            'order' => 'Terjual online',
            'store_sale' => 'Terjual di toko',
            'cancellation' => 'Batal',
            default => $type,
        };
    }

    public static function openDates(int $count): array
    {
        $closedDays = array_map('intval', array_filter(explode(',', StoreSetting::values()['closed_days'] ?? ''), 'strlen'));
        $dates = [];

        for ($date = CarbonImmutable::today(); count($dates) < $count; $date = $date->addDay()) {
            if (! in_array($date->dayOfWeek, $closedDays, true)) {
                $dates[] = ['key' => $date->toDateString(), 'label' => $date->translatedFormat('D, j M')];
            }
        }

        return $dates;
    }

    public static function isOpenDate(string $date): bool
    {
        $closedDays = array_map('intval', array_filter(explode(',', StoreSetting::values()['closed_days'] ?? ''), 'strlen'));

        return ! in_array(CarbonImmutable::parse($date)->dayOfWeek, $closedDays, true);
    }

    public static function orderDetail(Order $order): array
    {
        $payment = $order->payments->first();
        $cancelLog = $order->statusLogs->firstWhere('status.value', 'cancelled');

        return [
            'number' => $order->order_number,
            'buyer' => $order->user?->name ?? 'Pembeli dihapus',
            'buyer_email' => $order->user?->email,
            'buyer_phone' => $order->user?->phone ?? $order->recipient_phone,
            'fulfillment' => $order->fulfillment_method,
            'status' => $order->status->value,
            'created_at' => $order->created_at->toIso8601String(),
            'payment_due_at' => $order->payment_due_at->toIso8601String(),
            'items' => $order->items->map(fn ($item): array => [
                'variant_id' => $item->product_variant_id,
                'name' => trim($item->product_name.' '.($item->variant_label ?? '')),
                'image' => self::webImage($item->productVariant?->product?->images->first()?->url),
                'unit' => $item->unit_name,
                'price' => $item->price,
                'quantity' => $item->quantity,
                'subtotal' => $item->subtotal,
            ])->all(),
            'subtotal' => $order->subtotal,
            'shipping_fee' => $order->shipping_fee,
            'total' => $order->total,
            'recipient_name' => $order->recipient_name,
            'recipient_phone' => $order->recipient_phone,
            'pickup_date' => $order->pickup_date?->toDateString(),
            'address' => $order->shipping_address,
            'latitude' => $order->shipping_latitude === null ? null : (float) $order->shipping_latitude,
            'longitude' => $order->shipping_longitude === null ? null : (float) $order->shipping_longitude,
            'distance_km' => $order->shipping_distance_km === null ? null : (float) $order->shipping_distance_km,
            'estimated_arrival' => $order->estimated_arrival?->toDateString(),
            'note' => $order->note,
            'cancel_reason' => $cancelLog?->note,
            'proof' => $payment === null ? null : [
                'uploaded_at' => $payment->created_at->toIso8601String(),
                'method' => $payment->method ?? 'manual',
                'method_label' => $payment->methodLabel(),
                'gateway_status' => $payment->gateway_status,
                'gateway_order_id' => $payment->gateway_order_id,
                'paid_at' => $payment->paid_at?->toIso8601String(),
                'amount' => $payment->amount ?? $order->total,
                'sender_name' => $payment->sender_name,
                'status' => $payment->status->value,
                'status_label' => $payment->status->label(),
                'owner_note' => $payment->owner_note,
                'verified_at' => $payment->verified_at?->toIso8601String(),
                'file_missing' => false,
                'duplicate_of' => [],
            ],
            'logs' => $order->statusLogs->sortBy('id')->values()->map(fn ($log): array => [
                'status' => $log->status->value,
                'at' => $log->created_at->toIso8601String(),
                'note' => $log->note,
            ])->all(),
        ];
    }

    public static function saleDetail(StoreSale $sale): array
    {
        return [
            'number' => $sale->sale_number,
            'created_at' => $sale->created_at->toIso8601String(),
            'items' => $sale->items->map(fn ($item): array => [
                'variant_id' => $item->product_variant_id,
                'name' => trim($item->product_name.' '.($item->variant_label ?? '')),
                'image' => self::webImage($item->productVariant?->product?->images->first()?->url),
                'unit' => $item->unit_name,
                'price' => $item->price,
                'quantity' => $item->quantity,
                'subtotal' => $item->price * $item->quantity,
            ])->all(),
            'total' => $sale->items->sum(fn ($item): int => $item->price * $item->quantity),
            'method' => $sale->payment_method,
            'buyer_name' => $sale->customer_name,
            'buyer_phone' => $sale->customer_phone,
            'note' => $sale->note,
            'cashier' => $sale->creator?->name ?? '-',
            'cancelled' => $sale->cancelled_at !== null,
            'cancelled_at' => $sale->cancelled_at?->toIso8601String(),
            'cancel_reason' => $sale->cancel_reason,
        ];
    }
}
