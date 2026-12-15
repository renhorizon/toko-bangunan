<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['order_id', 'method', 'gateway', 'gateway_order_id', 'gateway_transaction_id', 'gateway_status', 'snap_token', 'redirect_url', 'amount', 'paid_at', 'proof_path', 'proof_hash', 'sender_name', 'status', 'owner_note', 'verified_by', 'verified_at'])]
class Payment extends Model
{
    protected function casts(): array
    {
        return [
            'status' => PaymentStatus::class,
            'amount' => 'integer',
            'paid_at' => 'datetime',
            'verified_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function isGateway(): bool
    {
        return $this->method === 'gateway';
    }

    public function isManual(): bool
    {
        return $this->method !== 'gateway';
    }

    public function methodLabel(): string
    {
        return $this->isGateway() ? 'Midtrans' : 'Transfer manual';
    }
}
