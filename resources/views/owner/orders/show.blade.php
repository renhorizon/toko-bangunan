@php
    $whatsapp = 'https://wa.me/62'.substr(preg_replace('/\D/', '', $order['buyer_phone']), 1);
    $dateChips = 'grid grid-cols-3 gap-2 sm:grid-cols-4';
    $dateChip = 'min-h-11 rounded-xl border px-2 text-sm transition-colors';
    $method = \App\Enums\FulfillmentMethod::from($order['fulfillment']);
    $isPickup = $order['fulfillment'] === 'pickup';
    $initials = collect(explode(' ', $order['buyer']))->take(2)->map(fn (string $word) => mb_substr($word, 0, 1))->join('');
    $shipping = $isPickup ? 'Tanpa ongkir' : ($order['shipping_fee'] === 0 ? 'Gratis' : \App\Support\Rupiah::format($order['shipping_fee']));
@endphp
<x-layouts.owner :title="$order['number']" :back="['href' => route('owner.orders.index'), 'label' => 'Pesanan']">
    <div x-data="orderDetail(@js($order), @js($context))" class="mx-auto flex w-full max-w-6xl flex-col gap-6">
        <header class="flex flex-wrap items-center justify-between gap-4">
            <div class="min-w-0">
                <h1 class="font-display text-[1.75rem] leading-tight font-semibold tracking-tight tabular-nums text-ink">{{ $order['number'] }}</h1>
            </div>
            <div class="flex flex-wrap gap-2">
                <span class="meta-chip"><x-icon :name="$isPickup ? 'bag' : 'truck'" class="h-4 w-4 text-ink-muted" />{{ $method->label() }}</span>
                <span class="meta-chip"><x-icon name="package" class="h-4 w-4 text-ink-muted" /><span class="tabular-nums">{{ count($order['items']) }} barang</span></span>
                <span x-show="dueChip" class="meta-chip"><x-icon name="calendar" class="h-4 w-4 text-ink-muted" /><span class="tabular-nums" x-text="dueChip"></span></span>
            </div>
        </header>

        <section class="owner-card p-5 sm:p-6" aria-labelledby="order-status">
            <div class="flex flex-col gap-5 lg:flex-row lg:items-start lg:justify-between lg:gap-10">
                <div class="min-w-0 flex-1">
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                        <h2 id="order-status" :class="order.status === 'cancelled' ? 'text-ink' : 'text-accent'" class="font-display text-2xl font-semibold tracking-tight" x-text="statusLabel(order.status)"></h2>
                        <span x-show="isOverdue" x-cloak class="inline-flex items-center gap-1 rounded-full bg-surface px-2.5 py-1 text-xs font-medium text-warning"><x-icon name="alert" class="h-3.5 w-3.5" />Lewat tanggal ambil</span>
                    </div>
                    <p x-show="hint" class="mt-1.5 max-w-xl text-sm text-ink" x-text="hint"></p>

                    <ol x-show="stepIndex >= 0" class="mt-5 grid grid-cols-5 gap-1.5" aria-label="Tahap pesanan">
                        <template x-for="(step, index) in steps" :key="step">
                            <li class="min-w-0" :aria-current="index === stepIndex ? 'step' : null">
                                <span class="block h-1.5 rounded-full" :class="index <= stepIndex ? 'bg-accent' : 'bg-surface'" aria-hidden="true"></span>
                                <span class="mt-2 hidden truncate text-xs sm:block" :class="index === stepIndex ? 'font-semibold text-accent-hover' : index < stepIndex ? 'text-ink' : 'text-ink-muted'" x-text="statusShort(step)"></span>
                                <span class="sr-only" x-text="`${statusShort(step)}${index < stepIndex ? ', selesai' : index === stepIndex ? ', sekarang' : ''}`"></span>
                            </li>
                        </template>
                    </ol>
                    <p x-show="stepIndex >= 0" class="mt-2 text-xs text-ink-muted tabular-nums sm:hidden" x-text="`Tahap ${stepIndex + 1} dari ${steps.length}`"></p>
                </div>

                <div x-show="hasActions" class="flex shrink-0 flex-col gap-2 sm:flex-row lg:w-56 lg:flex-col">
                    <template x-if="order.status === 'awaiting_confirmation'">
                        <div class="contents">
                            <x-button x-on:click="openDialog('confirm-payment')" class="w-full sm:w-auto lg:w-full"><x-icon name="check" class="h-4 w-4" />Konfirmasi pembayaran</x-button>
                            <x-button variant="danger-outline" x-on:click="openWithReason('reject')" class="w-full sm:w-auto lg:w-full">Tolak bukti</x-button>
                        </div>
                    </template>
                    <template x-if="order.status === 'processing' && !isPickup">
                        <x-button x-on:click="openShip()" class="w-full sm:w-auto lg:w-full"><x-icon name="truck" class="h-4 w-4" />Kirim pesanan</x-button>
                    </template>
                    <template x-if="order.status === 'processing' && isPickup">
                        <x-button x-on:click="openDialog('ready')" class="w-full sm:w-auto lg:w-full"><x-icon name="bag" class="h-4 w-4" />Tandai siap diambil</x-button>
                    </template>
                    <template x-if="['shipped', 'ready_for_pickup'].includes(order.status)">
                        <x-button x-on:click="openDialog('complete')" class="w-full sm:w-auto lg:w-full"><x-icon name="check" class="h-4 w-4" />Tandai selesai</x-button>
                    </template>
                    <template x-if="canCancel">
                        <x-button variant="danger-outline" x-on:click="openWithReason('cancel')" class="w-full sm:w-auto lg:w-full">Batalkan pesanan</x-button>
                    </template>
                </div>
            </div>
        </section>

        <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_22rem] lg:items-start">
            <div class="flex min-w-0 flex-col gap-6">
                <x-card.sheet>
                    <x-card.header title="Barang dipesan" :count="count($order['items'])" />
                    <ul class="divide-y divide-line px-4 sm:px-5">
                        @foreach ($order['items'] as $item)
                            <x-order.item-row :item="$item" />
                        @endforeach
                    </ul>
                    <dl class="m-4 space-y-2 rounded-2xl bg-surface p-4 text-sm sm:m-5 sm:mt-3">
                        <div class="flex justify-between gap-4">
                            <dt class="text-ink-muted">Subtotal</dt>
                            <dd class="tabular-nums text-ink">@rupiah($order['subtotal'])</dd>
                        </div>
                        <div class="flex justify-between gap-4">
                            <dt class="text-ink-muted">Ongkos kirim</dt>
                            <dd class="tabular-nums text-ink">{{ $shipping }}</dd>
                        </div>
                        <div class="flex items-baseline justify-between gap-4 border-t border-ink/10 pt-3">
                            <dt class="font-medium text-ink">Total</dt>
                            <dd class="font-display text-xl font-semibold tabular-nums text-ink">@rupiah($order['total'])</dd>
                        </div>
                    </dl>
                </x-card.sheet>

                <x-card.sheet>
                    <x-card.header :title="$method->label()">
                        @if ($isPickup)
                            <button type="button" x-show="['awaiting_payment', 'awaiting_confirmation', 'processing', 'ready_for_pickup'].includes(order.status)" @click="openPickupDate()" class="inline-flex min-h-11 items-center gap-1.5 text-sm font-medium text-ink-muted transition-colors hover:text-ink">
                                <x-icon name="pencil" class="h-4 w-4" />Ubah tanggal
                            </button>
                        @else
                            <a href="https://www.google.com/maps/search/?api=1&query={{ $order['latitude'] }},{{ $order['longitude'] }}" target="_blank" rel="noopener" class="group inline-flex min-h-11 items-center gap-1.5 text-sm font-medium text-ink-muted transition-colors hover:text-ink">
                                Buka di Google Maps
                                <x-icon name="arrow-up-right" class="h-4 w-4 motion-safe:transition-transform group-hover:-translate-y-0.5 group-hover:translate-x-0.5" />
                            </a>
                        @endif
                    </x-card.header>
                    <div class="flex flex-col gap-4 px-4 pb-4 sm:px-5 sm:pb-5">
                        @unless ($isPickup)
                            <div class="h-56 overflow-hidden rounded-2xl bg-surface" x-data="storeMap(@js(['lat' => $order['latitude'], 'lng' => $order['longitude']]))"></div>
                            <p class="flex items-start gap-2 text-sm text-ink"><x-icon name="map-pin" class="mt-0.5 h-4 w-4 shrink-0 text-ink-muted" />{{ $order['address'] }}</p>
                        @endunless
                        <dl class="fact-grid sm:grid-cols-3">
                            <div class="fact-cell">
                                <dt class="text-xs text-ink-muted">{{ $isPickup ? 'Pengambil' : 'Penerima' }}</dt>
                                <dd class="mt-1 truncate text-sm font-medium text-ink">{{ $order['recipient_name'] }}</dd>
                            </div>
                            @if ($isPickup)
                                <div class="fact-cell">
                                    <dt class="text-xs text-ink-muted">Telepon</dt>
                                    <dd class="mt-1 text-sm font-medium tabular-nums text-ink">{{ $order['recipient_phone'] }}</dd>
                                </div>
                                <div class="fact-cell">
                                    <dt class="text-xs text-ink-muted">Tanggal ambil</dt>
                                    <dd class="mt-1 text-sm font-medium tabular-nums" :class="isOverdue ? 'text-warning' : 'text-ink'" x-text="date(order.pickup_date)"></dd>
                                </div>
                            @else
                                <div class="fact-cell">
                                    <dt class="text-xs text-ink-muted">Jarak</dt>
                                    <dd class="mt-1 text-sm font-medium tabular-nums text-ink">{{ \App\Support\Kilometer::format((float) $order['distance_km']) }} km dari toko</dd>
                                </div>
                                <div class="fact-cell">
                                    <dt class="text-xs text-ink-muted">Estimasi tiba</dt>
                                    <dd class="mt-1 text-sm font-medium tabular-nums" :class="order.estimated_arrival ? 'text-ink' : 'text-ink-muted'" x-text="order.estimated_arrival ? date(order.estimated_arrival) : (order.status === 'cancelled' ? 'Tidak dikirim' : 'Diisi saat dikirim')"></dd>
                                </div>
                            @endif
                        </dl>
                        @if ($order['note'])
                            <div class="rounded-2xl bg-surface px-4 py-3.5">
                                <p class="text-xs text-ink-muted">Catatan pembeli</p>
                                <p class="mt-1 text-sm text-ink">{{ $order['note'] }}</p>
                            </div>
                        @endif
                    </div>
                </x-card.sheet>
            </div>

            <div class="flex min-w-0 flex-col gap-6">
                <x-card.sheet class="p-4 sm:p-5">
                    <div class="flex items-center gap-3">
                        <x-media.avatar :initials="$initials" class="h-11 w-11 text-sm" />
                        <div class="min-w-0">
                            <p class="truncate font-medium text-ink">{{ $order['buyer'] }}</p>
                            <p class="text-sm text-ink-muted tabular-nums">{{ $order['buyer_phone'] }}</p>
                        </div>
                    </div>
                    <x-button variant="outline" :href="$whatsapp" target="_blank" rel="noopener" class="mt-4 w-full">
                        <x-icon name="phone" class="h-4 w-4" />Chat WhatsApp
                    </x-button>
                </x-card.sheet>

                <x-card.sheet>
                    <x-card.header title="Pembayaran" />
                    <div class="px-4 pb-4 sm:px-5 sm:pb-5">
                        @if ($order['proof'])
                            <div x-show="order.proof" class="flex gap-4">
                                @if (($order['proof']['method'] ?? 'manual') === 'gateway')
                                    <div class="flex h-32 w-24 shrink-0 items-center justify-center rounded-xl bg-surface px-2 text-center text-xs font-medium text-ink-muted ring-1 ring-ink/[0.07]">Midtrans</div>
                                @elseif ($order['proof']['file_missing'])
                                    <div class="flex h-32 w-24 shrink-0 items-center justify-center rounded-xl bg-surface px-2 text-center text-xs text-ink-muted ring-1 ring-ink/[0.07]">File bukti hilang</div>
                                @else
                                    <button type="button" @click="openDialog('proof')" class="group relative h-32 w-24 shrink-0 overflow-hidden rounded-xl bg-surface ring-1 ring-ink/[0.07]" aria-label="Perbesar bukti transfer">
                                        <img src="{{ route('owner.orders.proof', $order['number']) }}" alt="" width="96" height="128" class="h-full w-full object-cover object-top transition-transform duration-300 group-hover:scale-105">
                                    </button>
                                @endif
                                <dl class="flex min-w-0 flex-col gap-3 text-sm">
                                    <div>
                                        <dt class="text-xs text-ink-muted">Total pesanan</dt>
                                        <dd class="mt-0.5 font-medium tabular-nums text-ink">@rupiah($order['proof']['amount'])</dd>
                                    </div>
                                    <div>
                                        <dt class="text-xs text-ink-muted">Cara bayar</dt>
                                        <dd class="mt-0.5 truncate text-ink">{{ $order['proof']['method_label'] ?? 'Transfer manual' }}</dd>
                                    </div>
                                    @if (($order['proof']['method'] ?? 'manual') === 'gateway')
                                        <div>
                                            <dt class="text-xs text-ink-muted">Status Midtrans</dt>
                                            <dd class="mt-0.5 truncate text-ink">{{ $order['proof']['gateway_status'] ?? '-' }}</dd>
                                        </div>
                                    @else
                                        <div>
                                            <dt class="text-xs text-ink-muted">Pengirim</dt>
                                            <dd class="mt-0.5 truncate text-ink">{{ $order['proof']['sender_name'] ?? '-' }}</dd>
                                        </div>
                                    @endif
                                    <div>
                                        <dt class="text-xs text-ink-muted">Status</dt>
                                        <dd class="mt-0.5 text-ink">{{ $order['proof']['status_label'] }}</dd>
                                    </div>
                                    <div>
                                        <dt class="text-xs text-ink-muted">{{ ($order['proof']['method'] ?? 'manual') === 'gateway' ? 'Transaksi dibuat' : 'Diunggah' }}</dt>
                                        <dd class="mt-0.5 tabular-nums text-ink" x-text="dateTime(order.proof?.uploaded_at)"></dd>
                                    </div>
                                </dl>
                            </div>
                            @if (! empty($order['proof']['duplicate_of']))
                                <p class="mt-4 rounded-xl bg-danger/10 px-4 py-3 text-sm font-medium text-danger">
                                    Bukti yang sama persis juga dipakai di pesanan {{ implode(', ', $order['proof']['duplicate_of']) }}. Periksa sebelum mengonfirmasi.
                                </p>
                            @endif
                        @endif
                        <div x-show="!order.proof" class="flex items-center gap-3 rounded-2xl bg-surface px-4 py-3.5">
                            <x-icon name="receipt" class="h-5 w-5 shrink-0 text-ink-muted" />
                            <div class="min-w-0">
                                <p class="text-sm font-medium text-ink">Belum ada bukti</p>
                            </div>
                        </div>
                    </div>
                </x-card.sheet>

                <x-card.sheet>
                    <x-card.header title="Jejak status" />
                    <ol class="px-4 pb-5 sm:px-5">
                        <template x-for="(log, index) in logs" :key="log.at + log.status">
                            <li class="relative grid grid-cols-[1rem_minmax(0,1fr)] gap-3 pb-5 last:pb-0">
                                <span class="relative z-10 mt-1 h-2.5 w-2.5 rounded-full ring-4" :class="index === 0 ? 'bg-accent ring-accent-soft' : 'bg-control/50 ring-canvas'" aria-hidden="true"></span>
                                <span x-show="index < logs.length - 1" class="absolute left-[4.5px] top-5 bottom-0 w-px bg-line" aria-hidden="true"></span>
                                <div class="min-w-0">
                                    <p class="text-sm text-ink" :class="index === 0 && 'font-medium'" x-text="statusLabel(log.status)"></p>
                                    <p x-show="log.note" class="mt-0.5 text-sm text-ink-muted" x-text="log.note"></p>
                                    <p class="mt-1 text-xs text-ink-muted tabular-nums" x-text="dateTime(log.at)"></p>
                                </div>
                            </li>
                        </template>
                    </ol>
                </x-card.sheet>
            </div>
        </div>

        @if ($order['proof'] && ($order['proof']['method'] ?? 'manual') === 'manual' && ! $order['proof']['file_missing'])
            <x-dialog.named name="proof" title="Bukti transfer" :description="$order['number']" :meta="\App\Support\Rupiah::format($order['proof']['amount'])">
                <img src="{{ route('owner.orders.proof', $order['number']) }}" alt="Bukti transfer {{ $order['number'] }}" class="mx-auto w-full max-w-xs rounded-2xl border border-ink/[0.07]">
            </x-dialog.named>
        @endif

        <x-dialog.named name="confirm-payment" title="Konfirmasi pembayaran?" description="Pesanan lanjut ke Diproses.">
            <dl class="space-y-2 rounded-2xl bg-surface p-4 text-sm">
                <div class="flex justify-between gap-4">
                    <dt class="text-ink-muted">Nomor pesanan</dt>
                    <dd class="font-medium tabular-nums text-ink">{{ $order['number'] }}</dd>
                </div>
                <div class="flex justify-between gap-4">
                    <dt class="text-ink-muted">Total</dt>
                    <dd class="font-medium tabular-nums text-ink">@rupiah($order['total'])</dd>
                </div>
            </dl>
            <x-slot:footer>
                <x-button variant="outline" x-on:click="closeDialog()">Kembali</x-button>
                <x-button x-on:click="confirmPayment()">Konfirmasi</x-button>
            </x-slot:footer>
        </x-dialog.named>

        <x-dialog.named name="ready" title="Tandai siap diambil?" description="Pesanan lanjut ke Siap Diambil.">
            <dl class="space-y-2 rounded-2xl bg-surface p-4 text-sm">
                <div class="flex justify-between gap-4">
                    <dt class="text-ink-muted">Nomor pesanan</dt>
                    <dd class="font-medium tabular-nums text-ink">{{ $order['number'] }}</dd>
                </div>
                <div class="flex justify-between gap-4">
                    <dt class="text-ink-muted">Pengambil</dt>
                    <dd class="font-medium text-ink">{{ $order['recipient_name'] }}</dd>
                </div>
            </dl>
            <x-slot:footer>
                <x-button variant="outline" x-on:click="closeDialog()">Kembali</x-button>
                <x-button x-on:click="markReady()">Tandai siap</x-button>
            </x-slot:footer>
        </x-dialog.named>

        <x-dialog.named name="reject" title="Tolak bukti transfer" description="Pembeli bisa unggah ulang sebelum batas bayar.">
            <x-form.choice-chips options="rejectReasons" model="reason" then="error = ''" />
            <x-form.field label="Alasan" for="reject-reason" error-expr="error" class="mt-4">
                <textarea id="reject-reason" x-model="reason" maxlength="255" @input="error = ''" rows="3" :aria-invalid="error !== ''" aria-describedby="reject-reason-error" class="form-control p-3.5" placeholder="Tulis alasan penolakan"></textarea>
            </x-form.field>
            <x-slot:footer>
                <x-button variant="outline" x-on:click="closeDialog()">Kembali</x-button>
                <x-button variant="danger" x-on:click="submitReject()">Tolak bukti</x-button>
            </x-slot:footer>
        </x-dialog.named>

        <x-dialog.named name="cancel" title="Batalkan pesanan" description="Stok kembali otomatis. Refund di luar sistem.">
            <x-form.choice-chips options="cancelReasons" model="reason" then="error = ''" />
            <x-form.field label="Alasan" for="cancel-reason" error-expr="error" class="mt-4">
                <textarea id="cancel-reason" x-model="reason" maxlength="255" @input="error = ''" rows="3" :aria-invalid="error !== ''" aria-describedby="cancel-reason-error" class="form-control p-3.5" placeholder="Tulis alasan pembatalan"></textarea>
            </x-form.field>
            <x-slot:footer>
                <x-button variant="outline" x-on:click="closeDialog()">Kembali</x-button>
                <x-button variant="danger" x-on:click="submitCancel()">Batalkan pesanan</x-button>
            </x-slot:footer>
        </x-dialog.named>

        <x-dialog.named name="ship" title="Kirim pesanan" description="Pilih perkiraan tanggal tiba.">
            <div class="{{ $dateChips }}" role="group" aria-label="Estimasi tiba">
                <template x-for="option in dateOptions" :key="option.key">
                    <button type="button" @click="chosenDate = option.key" :aria-pressed="(chosenDate === option.key).toString()" :class="chosenDate === option.key ? 'border-ink bg-ink text-white' : 'border-ink/15 text-ink hover:border-ink/40'" class="{{ $dateChip }}" x-text="option.label"></button>
                </template>
            </div>
            <x-slot:footer>
                <x-button variant="outline" x-on:click="closeDialog()">Kembali</x-button>
                <x-button x-on:click="submitShip()">Tandai dikirim</x-button>
            </x-slot:footer>
        </x-dialog.named>

        <x-dialog.named name="pickup-date" title="Ubah tanggal ambil" description="Ubah setelah sepakat dengan pembeli.">
            <div class="{{ $dateChips }}" role="group" aria-label="Tanggal ambil">
                <template x-for="option in dateOptions" :key="option.key">
                    <button type="button" @click="chosenDate = option.key" :aria-pressed="(chosenDate === option.key).toString()" :class="chosenDate === option.key ? 'border-ink bg-ink text-white' : 'border-ink/15 text-ink hover:border-ink/40'" class="{{ $dateChip }}" x-text="option.label"></button>
                </template>
            </div>
            <x-slot:footer>
                <x-button variant="outline" x-on:click="closeDialog()">Kembali</x-button>
                <x-button x-on:click="submitPickupDate()">Simpan tanggal</x-button>
            </x-slot:footer>
        </x-dialog.named>

        <x-dialog.named name="complete" title="Tandai pesanan selesai?" description="{{ $order['fulfillment'] === 'pickup' ? 'Cocokkan nomor dan nama pengambil.' : 'Kalau pembeli lupa konfirmasi terima.' }}">
            <dl class="space-y-2 rounded-2xl bg-surface p-4 text-sm">
                <div class="flex justify-between gap-4">
                    <dt class="text-ink-muted">Nomor pesanan</dt>
                    <dd class="font-medium tabular-nums text-ink">{{ $order['number'] }}</dd>
                </div>
                <div class="flex justify-between gap-4">
                    <dt class="text-ink-muted">{{ $order['fulfillment'] === 'pickup' ? 'Pengambil' : 'Penerima' }}</dt>
                    <dd class="font-medium text-ink">{{ $order['recipient_name'] }}</dd>
                </div>
            </dl>
            <x-slot:footer>
                <x-button variant="outline" x-on:click="closeDialog()">Kembali</x-button>
                <x-button x-on:click="submitComplete()">Tandai selesai</x-button>
            </x-slot:footer>
        </x-dialog.named>

        <form id="confirm-payment-form" method="POST" action="{{ route('owner.orders.confirm-payment', $order['number']) }}" class="hidden">@csrf</form>
        <form id="reject-payment-form" method="POST" action="{{ route('owner.orders.reject-payment', $order['number']) }}" class="hidden">
            @csrf
            <input type="hidden" name="reason" :value="reason">
        </form>
        <form id="ship-order-form" method="POST" action="{{ route('owner.orders.ship', $order['number']) }}" class="hidden">
            @csrf
            <input type="hidden" name="estimated_arrival" :value="chosenDate">
        </form>
        <form id="ready-order-form" method="POST" action="{{ route('owner.orders.ready', $order['number']) }}" class="hidden">@csrf</form>
        <form id="complete-order-form" method="POST" action="{{ route('owner.orders.complete', $order['number']) }}" class="hidden">@csrf</form>
        <form id="cancel-order-form" method="POST" action="{{ route('owner.orders.cancel', $order['number']) }}" class="hidden">
            @csrf
            <input type="hidden" name="reason" :value="reason">
        </form>
        <form id="pickup-date-form" method="POST" action="{{ route('owner.orders.pickup-date', $order['number']) }}" class="hidden">
            @csrf
            @method('PATCH')
            <input type="hidden" name="pickup_date" :value="chosenDate">
        </form>
    </div>
</x-layouts.owner>
