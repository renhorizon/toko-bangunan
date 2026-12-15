<?php

namespace App\Enums;

enum OrderStatus: string
{
    case AwaitingPayment = 'awaiting_payment';
    case AwaitingConfirmation = 'awaiting_confirmation';
    case Processing = 'processing';
    case Shipped = 'shipped';
    case ReadyForPickup = 'ready_for_pickup';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::AwaitingPayment => 'Menunggu Pembayaran',
            self::AwaitingConfirmation => 'Menunggu Konfirmasi',
            self::Processing => 'Diproses',
            self::Shipped => 'Dikirim',
            self::ReadyForPickup => 'Siap Diambil',
            self::Completed => 'Selesai',
            self::Cancelled => 'Dibatalkan',
        };
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::AwaitingPayment => 'Belum Bayar',
            self::AwaitingConfirmation => 'Konfirmasi',
            default => $this->label(),
        };
    }

    public function badgeTone(): string
    {
        return match ($this) {
            self::AwaitingPayment => 'pending',
            self::AwaitingConfirmation => 'review',
            self::Processing, self::Shipped, self::ReadyForPickup => 'progress',
            self::Completed => 'done',
            self::Cancelled => 'cancel',
        };
    }

    public function badgeIcon(): ?string
    {
        return match ($this) {
            self::Shipped => 'truck',
            self::ReadyForPickup => 'bag',
            default => null,
        };
    }

    public static function progressSteps(string $fulfillmentMethod): array
    {
        $handover = $fulfillmentMethod === 'pickup' ? self::ReadyForPickup : self::Shipped;

        return [self::AwaitingPayment, self::AwaitingConfirmation, self::Processing, $handover, self::Completed];
    }

    public function canTransitionTo(self $next, string $fulfillmentMethod): bool
    {
        return in_array($next, $this->nextStatuses($fulfillmentMethod), true);
    }

    private function nextStatuses(string $fulfillmentMethod): array
    {
        return match ($this) {
            self::AwaitingPayment => [self::AwaitingConfirmation, self::Processing, self::Cancelled],
            self::AwaitingConfirmation => [self::Processing, self::AwaitingPayment, self::Cancelled],
            self::Processing => [$fulfillmentMethod === 'pickup' ? self::ReadyForPickup : self::Shipped, self::Cancelled],
            self::Shipped => [self::Completed],
            self::ReadyForPickup => [self::Completed, self::Cancelled],
            self::Completed, self::Cancelled => [],
        };
    }
}
