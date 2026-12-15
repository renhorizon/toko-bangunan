<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Category;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ShippingRate;
use App\Models\StockMovement;
use App\Models\StoreSale;
use App\Models\StoreSetting;
use App\Models\User;
use App\Services\Owner\OwnerDashboardService;
use App\Services\Owner\OwnerPresenter;
use App\Services\Owner\OwnerStockService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OwnerAreaTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    private const PAGES = [
        '/owner' => 'Dashboard',
        '/owner/pesanan' => 'Pesanan',
        '/owner/penjualan' => 'Penjualan Toko',
        '/owner/produk' => 'Produk',
        '/owner/kategori' => 'Kategori',
        '/owner/stok' => 'Stok',
        '/owner/pembeli' => 'Pembeli',
        '/owner/pengaturan' => 'Pengaturan',
    ];

    private int $orderSequence = 0;

    private int $saleSequence = 0;

    public function test_guest_is_sent_to_login_for_pages_and_writes(): void
    {
        foreach (array_keys(self::PAGES) as $url) {
            $this->get($url)->assertRedirect('/login');
        }

        $this->postJson('/owner/kategori', ['name' => 'Kategori Tamu'])->assertUnauthorized();
        $this->postJson('/owner/stok/masuk', ['variant_id' => 1, 'quantity' => 1])->assertUnauthorized();
        $this->assertDatabaseMissing('categories', ['name' => 'Kategori Tamu']);
    }

    public function test_buyer_cannot_see_or_write_owner_area(): void
    {
        $order = $this->makeOrder(OrderStatus::AwaitingConfirmation);
        $this->loginBuyer();

        foreach (array_keys(self::PAGES) as $url) {
            $this->get($url)->assertNotFound();
        }

        $this->postJson('/owner/kategori', ['name' => 'Kategori Pembeli'])->assertNotFound();
        $this->postJson('/owner/pesanan/'.$order->order_number.'/konfirmasi-pembayaran')->assertNotFound();
        $this->postJson('/owner/pembeli/'.$this->buyer()->id.'/reset-password')->assertNotFound();
        $this->putJson('/owner/pengaturan/identitas', [
            'store_name' => 'Toko Pembeli',
            'store_phone' => '081234567890',
            'store_address' => 'Alamat',
            'opening_hours' => '',
        ])->assertNotFound();

        $this->assertDatabaseMissing('categories', ['name' => 'Kategori Pembeli']);
        $this->assertSame(OrderStatus::AwaitingConfirmation, $order->fresh()->status);
        $this->assertSame('TB Sumber Jaya', StoreSetting::where('name', 'store_name')->value('value'));
    }

    public function test_owner_opens_every_menu_page_with_active_item_marked(): void
    {
        $this->loginOwner();

        foreach (self::PAGES as $url => $title) {
            $html = $this->get($url)->assertOk()->assertSee('<title>'.$title.' |', false)->getContent();

            $this->assertMatchesRegularExpression('/href="'.preg_quote(url($url), '/').'"\s+aria-current="page"/', $html);
            $this->assertGreaterThanOrEqual(2, substr_count($html, 'aria-current="page"'));
            $this->assertStringContainsString('aria-controls="owner-quick-actions"', $html);
        }
    }

    public function test_dashboard_counts_only_paid_online_orders_and_open_store_sales(): void
    {
        $variant = $this->variantOf('Besi Beton');
        $this->makeOrder(OrderStatus::Processing, quantity: 2, price: 50000, shippingFee: 20000);
        $this->makeOrder(OrderStatus::AwaitingConfirmation, quantity: 10, price: 50000, shippingFee: 20000);
        $this->makeStoreSale($variant, 1, 30000);
        $this->makeStoreSale($variant, 1, 90000, cancelled: true);

        $summary = app(OwnerDashboardService::class)->summary(CarbonImmutable::now(), 7);

        $this->assertSame(120000, $summary['current']['online']);
        $this->assertSame(30000, $summary['current']['store']);
        $this->assertSame(1, $summary['current']['online_orders']);
        $this->assertSame(1, $summary['current']['store_notes']);
        $this->assertSame(0, $summary['previous']['online']);
        $this->assertSame('Besi Beton', $summary['top_products'][0]['name']);
        $this->assertSame(150000, $summary['daily_revenue'][6]['value']);

        $this->loginOwner();
        $this->get('/owner')
            ->assertOk()
            ->assertSee('Kategori terlaris')
            ->assertSee('Besi Beton')
            ->assertSee('status=processing', false)
            ->assertSee('Kuas Cat Eterna 4 inci');
    }

    public function test_dashboard_period_follows_query_and_falls_back_to_seven_days(): void
    {
        $this->loginOwner();

        $this->get('/owner?periode=30-hari')->assertOk()->assertSee('Ringkasan 30 hari');
        $this->get('/owner?periode=hari-ini')->assertOk()->assertSee('Ringkasan hari ini');
        $this->get('/owner?periode[]=x')->assertOk()->assertSee('Ringkasan 7 hari');
        $this->get('/owner?periode=asing')->assertOk()->assertSee('Ringkasan 7 hari');
    }

    public function test_owner_opens_real_detail_and_form_pages(): void
    {
        $order = $this->makeOrder(OrderStatus::AwaitingConfirmation);
        $sale = $this->makeStoreSale($this->variantOf('Lem Fox'), 2, 12000);
        $this->loginOwner();

        $this->get('/owner/pesanan/'.$order->order_number)->assertOk()->assertSee('Rina Kusuma')->assertSee('Total pesanan');
        $this->get('/owner/penjualan/'.$sale->sale_number)->assertOk()->assertSee($sale->sale_number);
        $this->get('/owner/penjualan/buat')->assertOk()->assertSee('Simpan nota');
        $this->get('/owner/produk/buat')->assertOk()->assertSee('Tambah produk');
        $this->get('/owner/produk/1/ubah')->assertOk()->assertSee('Besi Beton');
        $this->get('/owner/pembeli/'.$this->buyer()->id)->assertOk()->assertSee('user@mail.com');
        $this->get('/owner/stok?filter=low')->assertOk()->assertSee('Barang masuk')->assertSee('Kuas Cat Eterna 4 inci');
    }

    public function test_unknown_records_return_not_found(): void
    {
        $this->loginOwner();

        $this->get('/owner/pesanan/TB-00000000-0000')->assertNotFound();
        $this->get('/owner/pesanan/TB-00000000-0000/bukti')->assertNotFound();
        $this->get('/owner/penjualan/TB-T-00000000-0000')->assertNotFound();
        $this->get('/owner/produk/99999/ubah')->assertNotFound();
        $this->get('/owner/pembeli/'.$this->owner()->id)->assertNotFound();
        $this->get('/owner/pembeli/99999')->assertNotFound();
    }

    public function test_payment_proof_is_private_and_owner_only(): void
    {
        Storage::fake('local');
        $path = 'payment_proofs/'.str_repeat('a', 40).'.png';
        $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=');
        Storage::disk('local')->put($path, $bytes);
        $order = $this->makeOrder(OrderStatus::AwaitingConfirmation, proofPath: $path);

        $this->get('/owner/pesanan/'.$order->order_number.'/bukti')->assertRedirect('/login');

        $this->post('/login', ['email' => 'user@mail.com', 'password' => 'user-test-123']);
        $this->get('/owner/pesanan/'.$order->order_number.'/bukti')->assertNotFound();

        $this->post('/logout');
        $this->loginOwner();
        $response = $this->get('/owner/pesanan/'.$order->order_number.'/bukti')->assertOk();

        $this->assertSame($bytes, file_get_contents($response->baseResponse->getFile()->getPathname()));
        $this->assertStringStartsWith('image/png', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    public function test_payment_proof_rejects_traversal_and_svg_paths(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('secret.png', 'rahasia');
        $traversal = $this->makeOrder(OrderStatus::AwaitingConfirmation, proofPath: 'payment_proofs/../secret.png');
        $svg = $this->makeOrder(OrderStatus::AwaitingConfirmation, proofPath: 'payment_proofs/'.str_repeat('b', 40).'.svg');
        $this->loginOwner();

        $this->get('/owner/pesanan/'.$traversal->order_number.'/bukti')->assertNotFound();
        $this->get('/owner/pesanan/'.$svg->order_number.'/bukti')->assertNotFound();
    }

    public function test_variant_names_do_not_repeat_brand_already_in_product_name(): void
    {
        $variant = $this->variantOf('Lem Fox');

        $this->assertSame('Lem Fox', OwnerPresenter::variantName($variant));

        $this->loginOwner();
        $this->get('/owner/stok?q='.urlencode('Lem Fox'))->assertOk()->assertSee('Lem Fox')->assertDontSee('Lem Fox Fox');
    }

    public function test_sales_series_covers_recent_days_and_last_full_months(): void
    {
        $series = app(OwnerDashboardService::class)->salesSeries(CarbonImmutable::parse('2026-12-06 10:00'));

        $this->assertCount(7, $series['7d']['online']);
        $this->assertCount(30, $series['30d']['store']);
        $this->assertCount(12, $series['12m']['online']);
        $this->assertSame('Desember 2025', $series['12m']['titles'][0]);
        $this->assertSame('November 2026', $series['12m']['titles'][11]);
    }

    public function test_confirm_payment_fills_audit_fields_and_double_confirm_is_rejected(): void
    {
        $order = $this->makeOrder(OrderStatus::AwaitingConfirmation);
        $this->loginOwner();

        $this->postJson('/owner/pesanan/'.$order->order_number.'/konfirmasi-pembayaran')
            ->assertOk()
            ->assertJsonPath('ok', true);

        $payment = $order->payments()->firstOrFail();
        $this->assertSame(PaymentStatus::Confirmed, $payment->status);
        $this->assertSame($this->owner()->id, $payment->verified_by);
        $this->assertNotNull($payment->verified_at);
        $this->assertNull($payment->owner_note);
        $this->assertSame(OrderStatus::Processing, $order->fresh()->status);
        $this->assertDatabaseHas('order_status_logs', [
            'order_id' => $order->id,
            'status' => 'processing',
            'changed_by' => $this->owner()->id,
        ]);

        $logs = $order->statusLogs()->count();
        $this->postJson('/owner/pesanan/'.$order->order_number.'/konfirmasi-pembayaran')->assertUnprocessable();
        $this->assertSame($logs, $order->statusLogs()->count());
        $this->assertSame(OrderStatus::Processing, $order->fresh()->status);
    }

    public function test_reject_payment_returns_order_to_awaiting_payment_with_reason(): void
    {
        $order = $this->makeOrder(OrderStatus::AwaitingConfirmation);
        $this->loginOwner();

        $this->postJson('/owner/pesanan/'.$order->order_number.'/tolak-pembayaran', ['reason' => 'Nominal kurang'])
            ->assertOk();

        $payment = $order->payments()->firstOrFail();
        $this->assertSame(PaymentStatus::Rejected, $payment->status);
        $this->assertSame('Nominal kurang', $payment->owner_note);
        $this->assertSame($this->owner()->id, $payment->verified_by);
        $this->assertNotNull($payment->verified_at);
        $this->assertSame(OrderStatus::AwaitingPayment, $order->fresh()->status);
        $this->assertDatabaseHas('order_status_logs', [
            'order_id' => $order->id,
            'status' => 'awaiting_payment',
            'changed_by' => $this->owner()->id,
            'note' => 'Bukti transfer ditolak: Nominal kurang',
        ]);

        $this->postJson('/owner/pesanan/'.$order->order_number.'/tolak-pembayaran', ['reason' => 'x'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reason');
    }

    public function test_illegal_order_transitions_are_rejected_without_partial_writes(): void
    {
        $unpaid = $this->makeOrder(OrderStatus::AwaitingConfirmation, method: 'delivery');
        $delivery = $this->makeOrder(OrderStatus::Processing, method: 'delivery');
        $pickup = $this->makeOrder(OrderStatus::Processing, method: 'pickup');
        $completed = $this->makeOrder(OrderStatus::Completed, method: 'pickup');
        $arrival = OwnerPresenter::openDates(2)[1]['key'];
        $this->loginOwner();

        $this->postJson('/owner/pesanan/'.$unpaid->order_number.'/kirim', ['estimated_arrival' => $arrival])->assertUnprocessable();
        $this->postJson('/owner/pesanan/'.$delivery->order_number.'/selesai')->assertUnprocessable();
        $this->postJson('/owner/pesanan/'.$delivery->order_number.'/siap-diambil')->assertUnprocessable();
        $this->postJson('/owner/pesanan/'.$pickup->order_number.'/kirim', ['estimated_arrival' => $arrival])->assertUnprocessable();
        $this->postJson('/owner/pesanan/'.$completed->order_number.'/batalkan', ['reason' => 'Tidak jadi'])->assertUnprocessable();

        $this->assertSame(OrderStatus::AwaitingConfirmation, $unpaid->fresh()->status);
        $this->assertNull($unpaid->fresh()->estimated_arrival);
        $this->assertSame(OrderStatus::Processing, $delivery->fresh()->status);
        $this->assertSame(OrderStatus::Processing, $pickup->fresh()->status);
        $this->assertSame(OrderStatus::Completed, $completed->fresh()->status);
        $this->assertSame(0, StockMovement::where('order_id', $completed->id)->where('type', 'cancellation')->count());
    }

    public function test_delivery_order_can_be_shipped_and_completed(): void
    {
        $order = $this->makeOrder(OrderStatus::Processing, method: 'delivery');
        $arrival = OwnerPresenter::openDates(3)[2]['key'];
        $this->loginOwner();

        $this->postJson('/owner/pesanan/'.$order->order_number.'/kirim', ['estimated_arrival' => $arrival])->assertOk();
        $this->assertSame(OrderStatus::Shipped, $order->fresh()->status);
        $this->assertSame($arrival, $order->fresh()->estimated_arrival->toDateString());

        $this->postJson('/owner/pesanan/'.$order->order_number.'/selesai')->assertOk();
        $this->assertSame(OrderStatus::Completed, $order->fresh()->status);
    }

    public function test_pickup_order_date_can_change_then_ready_and_completed(): void
    {
        $order = $this->makeOrder(OrderStatus::Processing, method: 'pickup');
        $pickupDate = OwnerPresenter::openDates(4)[3]['key'];
        $this->loginOwner();

        $this->patchJson('/owner/pesanan/'.$order->order_number.'/tanggal-ambil', ['pickup_date' => $pickupDate])->assertOk();
        $this->assertSame($pickupDate, $order->fresh()->pickup_date->toDateString());

        $this->postJson('/owner/pesanan/'.$order->order_number.'/siap-diambil')->assertOk();
        $this->assertSame(OrderStatus::ReadyForPickup, $order->fresh()->status);

        $this->postJson('/owner/pesanan/'.$order->order_number.'/selesai')->assertOk();
        $this->assertSame(OrderStatus::Completed, $order->fresh()->status);
    }

    public function test_cancel_order_restocks_exactly_once_and_rejects_pending_payment(): void
    {
        $variant = $this->variantOf('Besi Beton');
        $before = $this->stockOf($variant);
        $order = $this->makeOrder(OrderStatus::AwaitingConfirmation, variant: $variant, quantity: 3);
        $this->assertSame($before - 3, $this->stockOf($variant));
        $this->loginOwner();

        $this->postJson('/owner/pesanan/'.$order->order_number.'/batalkan', ['reason' => 'Pembeli membatalkan'])->assertOk();

        $this->assertSame($before, $this->stockOf($variant));
        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
        $payment = $order->payments()->firstOrFail();
        $this->assertSame(PaymentStatus::Rejected, $payment->status);
        $this->assertSame('Pembeli membatalkan', $payment->owner_note);
        $this->assertSame(1, StockMovement::where('order_id', $order->id)->where('type', 'cancellation')->count());

        $this->postJson('/owner/pesanan/'.$order->order_number.'/batalkan', ['reason' => 'Pembeli membatalkan'])->assertUnprocessable();
        $this->assertSame($before, $this->stockOf($variant));
        $this->assertSame(1, StockMovement::where('order_id', $order->id)->where('type', 'cancellation')->count());
    }

    public function test_order_list_search_escapes_like_and_supports_filter_sort_pagination(): void
    {
        $literal = $this->makeOrder(OrderStatus::Processing, recipientName: 'Diskon 100% Asli', price: 30000);
        $other = $this->makeOrder(OrderStatus::AwaitingPayment, recipientName: 'Pembeli Biasa', price: 10000);
        $this->loginOwner();

        $this->get('/owner/pesanan?q='.urlencode('%'))
            ->assertOk()
            ->assertSee($literal->order_number)
            ->assertDontSee($other->order_number);

        $this->get('/owner/pesanan?status=awaiting_payment&method=delivery')
            ->assertOk()
            ->assertSee($other->order_number)
            ->assertDontSee($literal->order_number);

        $html = $this->get('/owner/pesanan?sort=total&dir=asc')->assertOk()->getContent();
        $this->assertLessThan(strpos($html, $literal->order_number), strpos($html, $other->order_number));

        for ($index = 0; $index < 15; $index++) {
            $this->makeOrder(OrderStatus::Processing, recipientName: 'Pembeli '.$index, price: 20000);
        }
        $this->get('/owner/pesanan?page=2')->assertOk()->assertSee('16-17 dari 17');
    }

    public function test_product_create_auto_creates_brand_unit_and_initial_stock(): void
    {
        $category = Category::firstOrFail();
        $this->loginOwner();

        $response = $this->postJson('/owner/produk', [
            'name' => 'Pipa Uji Owner',
            'category_id' => $category->id,
            'description' => 'Produk pengujian.',
            'is_active' => true,
            'variants' => [
                [
                    'brand' => 'Merek Baru Uji',
                    'variant_name' => '1 inci',
                    'unit' => 'lonjor',
                    'price' => 75000,
                    'min_stock' => 5,
                    'initial_stock' => 12,
                    'is_active' => true,
                    'calculator_basis' => 'length',
                    'capacity_per_unit' => 4,
                    'waste_percent' => 10,
                ],
                [
                    'brand' => 'Merek Baru Uji',
                    'variant_name' => '2 inci',
                    'unit' => 'lonjor',
                    'price' => 125000,
                    'min_stock' => 3,
                    'initial_stock' => 7,
                    'is_active' => true,
                    'calculator_basis' => 'length',
                    'capacity_per_unit' => 4,
                    'waste_percent' => 10,
                ],
            ],
        ])->assertOk();

        $product = Product::where('name', 'Pipa Uji Owner')->firstOrFail();
        $response->assertJsonPath('product_id', $product->id);
        $this->assertSame('pipa-uji-owner', $product->slug);
        $this->assertDatabaseHas('brands', ['name' => 'Merek Baru Uji']);
        $this->assertDatabaseHas('units', ['name' => 'lonjor']);
        $this->assertSame(2, $product->variants()->count());
        $this->assertSame(19, (int) StockMovement::whereIn('product_variant_id', $product->variants()->pluck('id'))->sum('quantity'));
        $this->assertDatabaseHas('stock_movements', [
            'type' => 'stock_in',
            'quantity' => 12,
            'created_by' => $this->owner()->id,
            'note' => 'Stok awal',
        ]);
    }

    public function test_product_edit_keeps_slug_deactivates_unsubmitted_variants_and_visibility_works(): void
    {
        $product = Product::where('name', 'Lem Fox')->with('variants')->firstOrFail();
        $variant = $product->variants->firstOrFail();
        $slug = $product->slug;
        $this->loginOwner();

        $this->putJson('/owner/produk/'.$product->id, [
            'name' => 'Lem Fox Diubah',
            'category_id' => $product->category_id,
            'description' => $product->description,
            'is_active' => true,
            'variants' => [[
                'id' => $variant->id,
                'brand' => 'Fox',
                'variant_name' => '',
                'unit' => 'buah',
                'price' => 13000,
                'min_stock' => 10,
                'is_active' => true,
            ]],
        ])->assertOk();

        $this->assertSame($slug, $product->fresh()->slug);
        $this->assertSame(13000, $variant->fresh()->price);

        $this->patchJson('/owner/produk/'.$product->id.'/tampil', ['is_active' => false])->assertOk();
        $this->assertFalse($product->fresh()->is_active);
        $this->patchJson('/owner/produk/'.$product->id.'/tampil', ['is_active' => true])->assertOk();
        $this->assertTrue($product->fresh()->is_active);

        $created = $this->postJson('/owner/produk', $this->productPayload('Produk Dua Varian', [
            $this->variantPayload('Satu'),
            $this->variantPayload('Dua'),
        ]))->assertOk();
        $createdProduct = Product::findOrFail($created->json('product_id'));
        $kept = $createdProduct->variants()->where('variant_name', 'Satu')->firstOrFail();
        $removed = $createdProduct->variants()->where('variant_name', 'Dua')->firstOrFail();

        $this->putJson('/owner/produk/'.$createdProduct->id, $this->productPayload('Produk Dua Varian', [
            $this->variantPayload('Satu', $kept->id),
        ]))->assertOk();

        $this->assertTrue($kept->fresh()->is_active);
        $this->assertFalse($removed->fresh()->is_active);
    }

    public function test_product_photo_validation_rejects_svg_and_oversize_files(): void
    {
        $this->loginOwner();
        $payload = $this->productPayload('Produk Foto Uji', [$this->variantPayload('Standar')]);

        $this->postJson('/owner/produk', $payload + [
            'photos' => [UploadedFile::fake()->createWithContent('bukti.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>')],
        ])->assertUnprocessable()->assertJsonValidationErrors('photos.0');

        $this->postJson('/owner/produk', $payload + [
            'photos' => [UploadedFile::fake()->create('besar.jpg', 3000, 'image/jpeg')],
        ])->assertUnprocessable()->assertJsonValidationErrors('photos.0');

        $this->assertDatabaseMissing('products', ['name' => 'Produk Foto Uji']);
    }

    public function test_category_crud_and_delete_guard(): void
    {
        $this->loginOwner();

        $created = $this->postJson('/owner/kategori', ['name' => 'Kategori Uji'])
            ->assertOk()
            ->assertJsonPath('category.name', 'Kategori Uji');
        $id = $created->json('category.id');
        $slug = Category::findOrFail($id)->slug;

        $this->putJson('/owner/kategori/'.$id, ['name' => 'Kategori Uji Baru'])->assertOk();
        $this->assertSame($slug, Category::findOrFail($id)->slug);

        $used = Category::whereHas('products')->firstOrFail();
        $this->deleteJson('/owner/kategori/'.$used->id)->assertUnprocessable();
        $this->assertDatabaseHas('categories', ['id' => $used->id]);

        $this->deleteJson('/owner/kategori/'.$id)->assertOk();
        $this->assertDatabaseMissing('categories', ['id' => $id]);
    }

    public function test_stock_in_and_adjustment_use_movements_and_reject_zero_difference(): void
    {
        $variant = $this->variantOf('Kuas Cat', '4 inci');
        $before = $this->stockOf($variant);
        $this->loginOwner();

        $this->postJson('/owner/stok/masuk', [
            'variant_id' => $variant->id,
            'quantity' => 4,
            'note' => 'Kiriman supplier',
        ])->assertOk()->assertJsonPath('stock', $before + 4);

        $this->postJson('/owner/stok/koreksi', [
            'variant_id' => $variant->id,
            'counted_quantity' => $before + 1,
            'reason' => 'Tiga rusak kena air',
        ])->assertOk()->assertJsonPath('stock', $before + 1);

        $this->postJson('/owner/stok/koreksi', [
            'variant_id' => $variant->id,
            'counted_quantity' => $before + 1,
            'reason' => 'Hitung ulang',
        ])->assertUnprocessable();

        $this->assertSame($before + 1, $this->stockOf($variant));
        $this->assertDatabaseHas('stock_movements', [
            'product_variant_id' => $variant->id,
            'type' => 'stock_in',
            'quantity' => 4,
            'created_by' => $this->owner()->id,
            'note' => 'Kiriman supplier',
        ]);
        $this->assertDatabaseHas('stock_movements', [
            'product_variant_id' => $variant->id,
            'type' => 'adjustment',
            'quantity' => -3,
            'created_by' => $this->owner()->id,
            'note' => 'Tiga rusak kena air',
        ]);
    }

    public function test_stock_low_and_out_filters_show_real_levels_and_history(): void
    {
        $variant = $this->variantOf('Kuas Cat', '4 inci');
        $this->loginOwner();

        $this->get('/owner/stok?filter=low&q='.urlencode('Kuas Cat'))
            ->assertOk()
            ->assertSee('Kuas Cat Eterna 4 inci')
            ->assertSee('Menipis');

        $this->postJson('/owner/stok/koreksi', [
            'variant_id' => $variant->id,
            'counted_quantity' => 0,
            'reason' => 'Habis terjual',
        ])->assertOk();

        $this->get('/owner/stok?filter=out&q='.urlencode('Kuas Cat'))
            ->assertOk()
            ->assertSee('Kuas Cat Eterna 4 inci')
            ->assertSee('Habis')
            ->assertSee('Koreksi');
    }

    public function test_store_sale_create_uses_race_safe_number_format_and_decrements_stock(): void
    {
        $first = $this->variantOf('Lem Fox');
        $second = $this->variantOf('Kuas Cat', '2 inci');
        $firstBefore = $this->stockOf($first);
        $secondBefore = $this->stockOf($second);
        $this->loginOwner();

        $created = $this->postJson('/owner/penjualan', [
            'items' => [
                ['variant_id' => $first->id, 'quantity' => 2],
                ['variant_id' => $second->id, 'quantity' => 3],
            ],
            'payment_method' => 'cash',
            'customer_name' => 'Pak Budi',
            'customer_phone' => '081234567890',
            'note' => 'Ambil sendiri',
        ])->assertOk();

        $number = $created->json('saved.number');
        $this->assertMatchesRegularExpression('/^TB-T-\d{8}-0001$/', $number);
        $this->assertSame($first->price * 2 + $second->price * 3, $created->json('saved.total'));
        $this->assertSame($firstBefore - 2, $this->stockOf($first));
        $this->assertSame($secondBefore - 3, $this->stockOf($second));
        $this->assertDatabaseHas('store_sales', [
            'sale_number' => $number,
            'created_by' => $this->owner()->id,
            'customer_name' => 'Pak Budi',
        ]);
        $this->assertSame(2, StockMovement::whereHas('storeSale', fn ($query) => $query->where('sale_number', $number))->where('type', 'store_sale')->count());

        $next = $this->postJson('/owner/penjualan', [
            'items' => [['variant_id' => $first->id, 'quantity' => 1]],
            'payment_method' => 'transfer',
        ])->assertOk();
        $this->assertMatchesRegularExpression('/^TB-T-\d{8}-0002$/', $next->json('saved.number'));

        $this->get('/owner/penjualan?all=1')->assertOk()->assertSee($number)->assertSee($next->json('saved.number'));
        $this->get('/owner/penjualan/'.$number)->assertOk()->assertSee('Pak Budi');
    }

    public function test_store_sale_rejects_oversell_and_inactive_variant_without_writes(): void
    {
        $variant = $this->variantOf('Kuas Cat', '4 inci');
        $stock = $this->stockOf($variant);
        $this->loginOwner();

        $this->postJson('/owner/penjualan', [
            'items' => [['variant_id' => $variant->id, 'quantity' => $stock + 1]],
            'payment_method' => 'cash',
        ])->assertUnprocessable();

        $variant->update(['is_active' => false]);
        $this->postJson('/owner/penjualan', [
            'items' => [['variant_id' => $variant->id, 'quantity' => 1]],
            'payment_method' => 'cash',
        ])->assertUnprocessable();

        $this->assertSame(0, StoreSale::count());
        $this->assertSame($stock, $this->stockOf($variant));
    }

    public function test_store_sale_cancel_restocks_exactly_once(): void
    {
        $variant = $this->variantOf('Lem Fox');
        $before = $this->stockOf($variant);
        $this->loginOwner();

        $created = $this->postJson('/owner/penjualan', [
            'items' => [['variant_id' => $variant->id, 'quantity' => 4]],
            'payment_method' => 'transfer',
        ])->assertOk();
        $number = $created->json('saved.number');
        $this->assertSame($before - 4, $this->stockOf($variant));

        $this->postJson('/owner/penjualan/'.$number.'/batalkan', ['reason' => 'Salah input'])->assertOk();
        $this->assertSame($before, $this->stockOf($variant));
        $sale = StoreSale::where('sale_number', $number)->firstOrFail();
        $this->assertNotNull($sale->cancelled_at);
        $this->assertSame('Salah input', $sale->cancel_reason);
        $this->assertSame(1, StockMovement::where('store_sale_id', $sale->id)->where('type', 'cancellation')->count());

        $this->postJson('/owner/penjualan/'.$number.'/batalkan', ['reason' => 'Salah input'])->assertUnprocessable();
        $this->assertSame($before, $this->stockOf($variant));
        $this->assertSame(1, StockMovement::where('store_sale_id', $sale->id)->where('type', 'cancellation')->count());
    }

    public function test_buyer_reset_password_shows_temporary_password_once_and_kills_sessions(): void
    {
        $buyer = $this->buyer();
        DB::table('sessions')->insert([
            'id' => 'buyer-session',
            'user_id' => $buyer->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'test',
            'payload' => 'payload',
            'last_activity' => now()->timestamp,
        ]);
        $this->loginOwner();

        $response = $this->postJson('/owner/pembeli/'.$buyer->id.'/reset-password')->assertOk();
        $password = $response->json('password');

        $this->assertSame(12, strlen($password));
        $this->assertTrue(Hash::check($password, $buyer->fresh()->password));
        $this->assertTrue($buyer->fresh()->must_change_password);
        $this->assertDatabaseMissing('sessions', ['id' => 'buyer-session']);
    }

    public function test_buyer_toggle_and_delete_anonymizes_after_running_orders_finish(): void
    {
        $buyer = $this->buyer();
        $order = $this->makeOrder(OrderStatus::Processing);
        DB::table('sessions')->insert([
            'id' => 'buyer-toggle-session',
            'user_id' => $buyer->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'test',
            'payload' => 'payload',
            'last_activity' => now()->timestamp,
        ]);
        $this->loginOwner();

        $this->deleteJson('/owner/pembeli/'.$buyer->id)->assertUnprocessable();
        $this->patchJson('/owner/pembeli/'.$buyer->id.'/status', ['is_active' => false])->assertOk();
        $this->assertFalse($buyer->fresh()->is_active);
        $this->assertDatabaseMissing('sessions', ['id' => 'buyer-toggle-session']);
        $this->patchJson('/owner/pembeli/'.$buyer->id.'/status', ['is_active' => true])->assertOk();
        $this->assertTrue($buyer->fresh()->is_active);

        $order->statusLogs()->create(['status' => OrderStatus::Cancelled, 'changed_by' => $this->owner()->id, 'note' => 'Selesai urusan']);
        $this->deleteJson('/owner/pembeli/'.$buyer->id)
            ->assertOk()
            ->assertJsonPath('redirect', route('owner.buyers.index'));

        $deleted = User::withTrashed()->findOrFail($buyer->id);
        $this->assertNotNull($deleted->deleted_at);
        $this->assertSame('Pembeli dihapus', $deleted->name);
        $this->assertSame('deleted-'.$buyer->id.'@deleted.local', $deleted->email);
        $this->assertSame('-', $deleted->phone);
        $this->assertFalse($deleted->is_active);
        $this->assertSame(0, $deleted->addresses()->count());
        $this->get('/owner/pembeli/'.$buyer->id)->assertNotFound();
    }

    public function test_settings_sections_save_and_validate(): void
    {
        $this->loginOwner();

        $this->putJson('/owner/pengaturan/identitas', [
            'store_name' => 'TB Uji',
            'store_phone' => '0812-3456-7890',
            'store_address' => 'Jl. Uji No. 1',
            'opening_hours' => 'Senin - Sabtu',
        ])->assertOk();
        $this->assertSame('TB Uji', StoreSetting::where('name', 'store_name')->value('value'));

        $this->putJson('/owner/pengaturan/identitas', [
            'store_name' => 'TB Uji',
            'store_phone' => '123',
            'store_address' => 'Jl. Uji No. 1',
            'opening_hours' => '',
        ])->assertUnprocessable()->assertJsonValidationErrors('store_phone');

        $this->putJson('/owner/pengaturan/hari-tutup', ['closed_days' => [0, 6]])->assertOk();
        $this->assertSame('0,6', StoreSetting::where('name', 'closed_days')->value('value'));
        $this->putJson('/owner/pengaturan/hari-tutup', ['closed_days' => [0, 1, 2, 3, 4, 5, 6]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('closed_days');

        $this->putJson('/owner/pengaturan/titik-toko', [
            'store_latitude' => -6.4,
            'store_longitude' => 106.8,
        ])->assertOk();
        $this->assertSame('-6.400000', StoreSetting::where('name', 'store_latitude')->value('value'));
        $this->putJson('/owner/pengaturan/titik-toko', ['store_latitude' => -91, 'store_longitude' => 106.8])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('store_latitude');

        $this->putJson('/owner/pengaturan/pembayaran', [
            'bank_name' => 'Bank Uji',
            'bank_account_number' => '1234 5678',
            'bank_account_holder' => 'TB Uji',
            'payment_deadline_hours' => 12,
        ])->assertOk();
        $this->assertSame('12', StoreSetting::where('name', 'payment_deadline_hours')->value('value'));
        $this->putJson('/owner/pengaturan/pembayaran', [
            'bank_name' => 'Bank Uji',
            'bank_account_number' => 'abc',
            'bank_account_holder' => 'TB Uji',
            'payment_deadline_hours' => 99,
        ])->assertUnprocessable()->assertJsonValidationErrors(['bank_account_number', 'payment_deadline_hours']);
    }

    public function test_shipping_rates_save_empty_rates_close_delivery_and_duplicates_rejected(): void
    {
        $this->loginOwner();

        $this->putJson('/owner/pengaturan/tarif-ongkir', [
            'rates' => [
                ['max_km' => 5, 'fee' => 0, 'days' => 1],
                ['max_km' => 10, 'fee' => 20000, 'days' => 2],
            ],
        ])->assertOk();
        $this->assertSame(2, ShippingRate::count());
        $this->assertDatabaseHas('shipping_rates', ['max_distance_km' => '10.00', 'fee' => 20000, 'estimated_days' => 2]);

        $this->putJson('/owner/pengaturan/tarif-ongkir', [
            'rates' => [
                ['max_km' => 5, 'fee' => 0, 'days' => 1],
                ['max_km' => 5.00, 'fee' => 1000, 'days' => 1],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors('rates');
        $this->assertSame(2, ShippingRate::count());

        $this->putJson('/owner/pengaturan/tarif-ongkir', ['rates' => []])->assertOk();
        $this->assertSame(0, ShippingRate::count());
    }

    public function test_owner_change_password_requires_current_and_strong_password(): void
    {
        $this->loginOwner();

        $this->putJson('/owner/pengaturan/password', [
            'current_password' => 'salah',
            'password' => 'BaruKuat!123',
            'password_confirmation' => 'BaruKuat!123',
        ])->assertUnprocessable()->assertJsonValidationErrors('current_password');

        $this->putJson('/owner/pengaturan/password', [
            'current_password' => 'admin-test-123',
            'password' => 'lemah',
            'password_confirmation' => 'lemah',
        ])->assertUnprocessable()->assertJsonValidationErrors('password');

        $this->putJson('/owner/pengaturan/password', [
            'current_password' => 'admin-test-123',
            'password' => 'BaruKuat!123',
            'password_confirmation' => 'BaruKuat!123',
        ])->assertOk();

        $owner = $this->owner()->fresh();
        $this->assertTrue(Hash::check('BaruKuat!123', $owner->password));
        $this->assertFalse($owner->must_change_password);
    }

    public function test_sensitive_owner_actions_are_rate_limited(): void
    {
        $buyer = $this->buyer();
        $this->loginOwner();

        for ($index = 0; $index < 10; $index++) {
            $this->postJson('/owner/pembeli/'.$buyer->id.'/reset-password')->assertOk();
        }

        $this->postJson('/owner/pembeli/'.$buyer->id.'/reset-password')->assertTooManyRequests();
    }

    public function test_owner_writes_are_rate_limited(): void
    {
        $this->loginOwner();

        for ($index = 1; $index <= 60; $index++) {
            $this->postJson('/owner/kategori', ['name' => 'Kategori Batas '.$index])->assertOk();
        }

        $this->postJson('/owner/kategori', ['name' => 'Kategori Batas 61'])->assertTooManyRequests();
        $this->assertDatabaseMissing('categories', ['name' => 'Kategori Batas 61']);
    }

    public function test_stock_list_groups_variants_per_product_with_urgent_first(): void
    {
        $result = app(OwnerStockService::class)->list([]);
        $products = $result['products']->items();
        $grouped = collect($products)->first(fn (array $product): bool => count($product['variants']) > 1);
        $gaps = array_map(fn (array $variant): int => $variant['stock'] - $variant['min_stock'], $grouped['variants']);

        $this->assertSame(collect($products)->pluck('id')->unique()->count(), count($products));
        $this->assertSame($gaps, collect($gaps)->sort()->values()->all());

        $low = app(OwnerStockService::class)->list(['filter' => 'low'])['products']->items();
        foreach ($low as $product) {
            foreach ($product['variants'] as $variant) {
                $this->assertLessThanOrEqual($variant['min_stock'], $variant['stock']);
            }
        }
    }

    public function test_product_and_buyer_lists_use_real_filters(): void
    {
        $this->loginOwner();

        $this->get('/owner/produk?q='.urlencode('Besi Beton'))
            ->assertOk()
            ->assertSee('Besi Beton')
            ->assertDontSee('Lem Fox');

        $this->get('/owner/produk?q='.urlencode('Semen Gresik'))
            ->assertOk()
            ->assertSee('Semen')
            ->assertDontSee('Besi Beton');

        $stock = app(OwnerStockService::class)->list(['q' => 'Semen Gresik']);
        $this->assertSame(1, $stock['products']->total());
        $this->assertCount(1, $stock['products']->items()[0]['variants']);
        $this->assertStringContainsString('Gresik', $stock['products']->items()[0]['variants'][0]['name']);

        $this->get('/owner/produk?status=inactive')->assertOk()->assertDontSee('Besi Beton');
        $this->get('/owner/pembeli?q='.urlencode('Rina'))->assertOk()->assertSee('Rina Kusuma');
        $this->get('/owner/pembeli?status=inactive')->assertOk()->assertDontSee('Rina Kusuma');
    }

    private function loginOwner(): void
    {
        $this->post('/login', ['email' => 'admin@mail.com', 'password' => 'admin-test-123'])->assertRedirect('/owner');
    }

    private function loginBuyer(): void
    {
        $this->post('/login', ['email' => 'user@mail.com', 'password' => 'user-test-123'])->assertRedirect('/produk');
    }

    private function owner(): User
    {
        return User::where('email', 'admin@mail.com')->firstOrFail();
    }

    private function buyer(): User
    {
        return User::where('email', 'user@mail.com')->firstOrFail();
    }

    private function variantOf(string $productName, ?string $variantName = null): ProductVariant
    {
        return ProductVariant::query()
            ->with(['product', 'brand', 'unit'])
            ->whereHas('product', fn ($query) => $query->where('name', $productName))
            ->when($variantName !== null, fn ($query) => $query->where('variant_name', $variantName))
            ->orderBy('id')
            ->firstOrFail();
    }

    private function stockOf(ProductVariant $variant): int
    {
        return (int) StockMovement::where('product_variant_id', $variant->id)->sum('quantity');
    }

    private function makeOrder(
        OrderStatus $status,
        string $method = 'delivery',
        ?ProductVariant $variant = null,
        int $quantity = 1,
        ?int $price = null,
        int $shippingFee = 20000,
        string $recipientName = 'Rina Kusuma',
        ?string $proofPath = null,
    ): Order {
        $variant ??= $this->variantOf('Besi Beton');
        $this->orderSequence++;
        $order = Order::create([
            'order_number' => 'TB-'.now()->format('Ymd').'-'.str_pad((string) $this->orderSequence, 4, '0', STR_PAD_LEFT),
            'user_id' => $this->buyer()->id,
            'fulfillment_method' => $method,
            'recipient_name' => $recipientName,
            'recipient_phone' => '081388214402',
            'shipping_address' => $method === 'delivery' ? 'Jl. Cendana Blok B No. 7, Mekar Jaya, Kec. Sukmajaya, Depok' : null,
            'shipping_latitude' => $method === 'delivery' ? -6.398200 : null,
            'shipping_longitude' => $method === 'delivery' ? 106.842100 : null,
            'shipping_distance_km' => $method === 'delivery' ? 1.25 : null,
            'shipping_fee' => $method === 'delivery' ? $shippingFee : 0,
            'note' => null,
            'payment_due_at' => now()->addDay(),
            'pickup_date' => $method === 'pickup' ? OwnerPresenter::openDates(2)[1]['key'] : null,
            'estimated_arrival' => null,
        ]);

        $order->items()->create([
            'product_variant_id' => $variant->id,
            'product_name' => $variant->product->name,
            'variant_label' => $variant->label() ?: null,
            'unit_name' => $variant->unit->name,
            'price' => $price ?? $variant->price,
            'quantity' => $quantity,
        ]);
        $order->stockMovements()->create([
            'product_variant_id' => $variant->id,
            'type' => 'order',
            'quantity' => -$quantity,
            'created_by' => null,
            'note' => $order->order_number,
        ]);

        $sequence = match ($status) {
            OrderStatus::AwaitingPayment => [OrderStatus::AwaitingPayment],
            OrderStatus::AwaitingConfirmation => [OrderStatus::AwaitingPayment, OrderStatus::AwaitingConfirmation],
            OrderStatus::Processing => [OrderStatus::AwaitingPayment, OrderStatus::AwaitingConfirmation, OrderStatus::Processing],
            OrderStatus::Shipped => [OrderStatus::AwaitingPayment, OrderStatus::AwaitingConfirmation, OrderStatus::Processing, OrderStatus::Shipped],
            OrderStatus::ReadyForPickup => [OrderStatus::AwaitingPayment, OrderStatus::AwaitingConfirmation, OrderStatus::Processing, OrderStatus::ReadyForPickup],
            OrderStatus::Completed => [OrderStatus::AwaitingPayment, OrderStatus::AwaitingConfirmation, OrderStatus::Processing, $method === 'pickup' ? OrderStatus::ReadyForPickup : OrderStatus::Shipped, OrderStatus::Completed],
            OrderStatus::Cancelled => [OrderStatus::AwaitingPayment, OrderStatus::Cancelled],
        };
        foreach ($sequence as $step) {
            $order->statusLogs()->create([
                'status' => $step,
                'changed_by' => in_array($step, [OrderStatus::Processing, OrderStatus::Shipped, OrderStatus::ReadyForPickup, OrderStatus::Completed], true) ? $this->owner()->id : null,
                'note' => null,
            ]);
        }

        if ($status !== OrderStatus::AwaitingPayment) {
            Payment::create([
                'order_id' => $order->id,
                'proof_path' => $proofPath ?? 'payment_proofs/'.str_repeat('a', 40).'.png',
                'sender_name' => 'Rina Kusuma',
                'status' => $status === OrderStatus::AwaitingConfirmation ? PaymentStatus::Pending : PaymentStatus::Confirmed,
                'owner_note' => null,
                'verified_by' => $status === OrderStatus::AwaitingConfirmation ? null : $this->owner()->id,
                'verified_at' => $status === OrderStatus::AwaitingConfirmation ? null : now(),
            ]);
        }

        return $order->fresh();
    }

    private function makeStoreSale(ProductVariant $variant, int $quantity, int $price, bool $cancelled = false): StoreSale
    {
        $this->saleSequence++;
        $sale = StoreSale::create([
            'sale_number' => 'TB-T-'.now()->format('Ymd').'-'.str_pad((string) $this->saleSequence, 4, '0', STR_PAD_LEFT),
            'payment_method' => 'cash',
            'customer_name' => 'Pembeli Toko',
            'customer_phone' => '081234567890',
            'note' => null,
            'created_by' => $this->owner()->id,
            'cancelled_at' => $cancelled ? now() : null,
            'cancel_reason' => $cancelled ? 'Salah input' : null,
        ]);
        $sale->items()->create([
            'product_variant_id' => $variant->id,
            'product_name' => $variant->product->name,
            'variant_label' => $variant->label() ?: null,
            'unit_name' => $variant->unit->name,
            'price' => $price,
            'quantity' => $quantity,
        ]);
        $sale->stockMovements()->create([
            'product_variant_id' => $variant->id,
            'type' => 'store_sale',
            'quantity' => -$quantity,
            'created_by' => null,
            'note' => $sale->sale_number,
        ]);
        if ($cancelled) {
            $sale->stockMovements()->create([
                'product_variant_id' => $variant->id,
                'type' => 'cancellation',
                'quantity' => $quantity,
                'created_by' => null,
                'note' => 'Salah input',
            ]);
        }

        return $sale;
    }

    private function productPayload(string $name, array $variants): array
    {
        return [
            'name' => $name,
            'category_id' => Category::firstOrFail()->id,
            'description' => 'Produk pengujian.',
            'is_active' => true,
            'variants' => $variants,
        ];
    }

    private function variantPayload(string $name, ?int $id = null): array
    {
        return array_filter([
            'id' => $id,
            'brand' => 'Merek Uji',
            'variant_name' => $name,
            'unit' => 'buah',
            'price' => 10000,
            'min_stock' => 1,
            'initial_stock' => $id === null ? 5 : null,
            'is_active' => true,
        ], fn ($value) => $value !== null);
    }
}
