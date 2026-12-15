@use('App\Enums\PaymentStatus')

@php
    $windowMs = max(1, (int) $order->created_at->diffInMilliseconds($order->payment_due_at));
    $latestPayment = $order->payments->first();
    $rejectedNote = $latestPayment?->isManual() && $latestPayment->status === PaymentStatus::Rejected ? $latestPayment->owner_note : null;
    $pendingGateway = $latestPayment?->isGateway() && $latestPayment->status === PaymentStatus::Pending ? $latestPayment : null;
@endphp

<x-layouts.store :title="'Pembayaran '.$order->order_number">
    <x-layouts.page>
        <x-layouts.page-header title="Pembayaran">
            <x-slot:meta>
                <p class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
                    <span class="font-medium text-ink tabular-nums">{{ $order->order_number }}</span>
                    <x-order.status-badge :status="$order->status" short />
                </p>
            </x-slot:meta>
            <x-button.link :href="route('account.orders.show', $order->order_number)" trailingIcon="arrow-up-right">Detail pesanan</x-button.link>
        </x-layouts.page-header>

        <x-checkout.steps :current="3" class="mb-8" />

        @if ($rejectedNote)
            <x-feedback.notice class="mb-6">
                <p class="font-semibold">Bukti sebelumnya ditolak</p>
                <p class="mt-1">Alasan: {{ $rejectedNote }}</p>
            </x-feedback.notice>
        @endif

        <x-card.panel class="mb-6">
            <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h2 class="heading-card">Bayar otomatis</h2>
                    <p class="mt-1 text-sm text-ink-muted">Bayar lewat Midtrans dengan QRIS, e-wallet, virtual account, atau kartu. Status pesanan berubah otomatis setelah pembayaran terkonfirmasi.</p>
                    @if ($pendingGateway)
                        <p class="mt-2 text-sm font-medium text-ink">Transaksi Midtrans Anda masih menunggu pembayaran.</p>
                    @endif
                </div>
                @if ($gatewayConfigured)
                    <form action="{{ route('orders.payment.gateway', $order->order_number) }}" method="POST" data-prevent-double>
                        @csrf
                        <x-button type="submit" size="lg" data-loading-text="Membuka Midtrans..." class="w-full sm:w-auto">{{ $pendingGateway ? 'Lanjutkan pembayaran' : 'Bayar dengan Midtrans' }}</x-button>
                    </form>
                @else
                    <p class="shrink-0 rounded-2xl bg-surface px-4 py-3 text-sm font-medium text-ink-muted">Pembayaran otomatis belum aktif. Silakan transfer manual di bawah.</p>
                @endif
            </div>
        </x-card.panel>

        <div class="grid grid-cols-1 lg:grid-cols-12 gap-6 lg:gap-8">
            <x-card.panel class="lg:col-span-5">
                <h2 class="heading-card">Transfer</h2>

                <div class="mt-6 flex items-end justify-between gap-3">
                    <div class="min-w-0">
                        <p class="text-sm text-ink-muted">Total</p>
                        <p class="mt-1 font-display text-3xl sm:text-4xl font-semibold text-ink tabular-nums">@rupiah($order->total)</p>
                    </div>
                    <x-button.copy :text="$order->total" label="Salin total" />
                </div>

                <div class="mt-6">
                    <div class="flex items-baseline justify-between gap-3 text-sm">
                        <p class="text-ink-muted tabular-nums">Batas {{ $order->payment_due_at->translatedFormat('j M, H.i') }} WIB</p>
                        <p class="font-medium text-accent tabular-nums">
                            <span class="sr-only">Sisa waktu</span>
                            <span data-countdown-iso="{{ $order->payment_due_at->toIso8601String() }}">--:--:--</span>
                        </p>
                    </div>
                    <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-surface" aria-hidden="true">
                        <div
                            data-countdown-progress="{{ $order->payment_due_at->toIso8601String() }}"
                            data-window-ms="{{ $windowMs }}"
                            class="h-full w-full rounded-full bg-accent"
                        ></div>
                    </div>
                </div>

                <div class="mt-6 border-t border-line pt-6">
                    <p class="text-sm text-ink-muted">{{ $storeSettings['bank_name'] }}</p>
                    <div class="mt-1 flex items-center justify-between gap-3">
                        <p class="font-display text-xl sm:text-2xl font-semibold tracking-wide whitespace-nowrap text-ink tabular-nums">
                            {{ $storeSettings['bank_account_number'] }}
                        </p>
                        <x-button.copy :text="str_replace(' ', '', $storeSettings['bank_account_number'])" label="Salin nomor rekening" />
                    </div>
                    <p class="mt-1 text-sm text-ink-muted">a.n. {{ $storeSettings['bank_account_holder'] }}</p>
                </div>
            </x-card.panel>

            <x-card title="Unggah bukti" class="lg:col-span-7 flex flex-col">
                <form action="{{ route('orders.payment.store', $order->order_number) }}" method="POST" enctype="multipart/form-data" data-prevent-double class="flex flex-1 flex-col gap-5">
                    @csrf

                    <x-form.field label="Nama pengirim" for="sender_name">
                        <x-form.input name="sender_name" :value="old('sender_name', $currentUser->name)" required autocomplete="name" placeholder="Sesuai mutasi rekening" />
                    </x-form.field>

                    <div class="flex flex-1 flex-col">
                        <label
                            for="proof"
                            data-proof-drop
                            class="relative flex flex-1 min-h-40 flex-col items-center justify-center rounded-2xl border-2 border-dashed {{ $errors->has('proof') ? 'border-danger/60' : 'border-ink/20' }} bg-surface/50 p-5 text-center hover:border-ink/40 focus-ring-within transition-colors"
                        >
                            <input
                                id="proof"
                                type="file"
                                name="proof"
                                accept="image/jpeg,image/png,image/webp"
                                data-proof-input
                                required
                                class="sr-only"
                            >
                            <span data-proof-empty class="flex flex-col items-center gap-3">
                                <x-icon.circle name="upload" tone="canvas" size="lg" class="shadow-float" />
                                <span class="text-sm font-medium text-ink">Pilih foto bukti transfer</span>
                                <span class="text-xs text-ink-muted">JPG, PNG, atau WebP. Maks. 2 MB</span>
                            </span>
                            <span data-proof-preview-wrap class="hidden absolute inset-0">
                                <span class="flex h-full items-center gap-4 p-4 text-left">
                                    <img data-proof-preview-img src="" alt="Pratinjau bukti transfer" class="h-full max-w-[45%] rounded-xl object-contain">
                                    <span class="min-w-0 flex-1">
                                        <span data-proof-preview-name class="block truncate text-xs text-ink-muted"></span>
                                        <span class="mt-1 block text-xs font-medium text-ink underline underline-offset-2">Ganti foto</span>
                                    </span>
                                </span>
                            </span>
                        </label>
                        <x-form.error name="proof" class="mt-1.5" />
                    </div>

                    <x-button type="submit" size="lg" data-loading-text="Mengunggah..." class="w-full">Kirim bukti</x-button>
                </form>
            </x-card>
        </div>

        <div class="mt-6">
            <x-order.cancel-button :orderNumber="$order->order_number" label="Batalkan pesanan" />
        </div>
    </x-layouts.page>
</x-layouts.store>
