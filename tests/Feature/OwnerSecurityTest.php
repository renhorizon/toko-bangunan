<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Category;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockMovement;
use App\Models\StoreSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OwnerSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    private int $orderSequence = 0;

    public function test_buyer_endpoints_cannot_touch_owner_account(): void
    {
        $this->loginOwner();
        $owner = $this->owner();
        $hashBefore = $owner->password;

        $this->get('/owner/pembeli/'.$owner->id)->assertNotFound();
        $this->postJson('/owner/pembeli/'.$owner->id.'/reset-password')->assertNotFound();
        $this->patchJson('/owner/pembeli/'.$owner->id.'/status', ['is_active' => false])->assertNotFound();
        $this->deleteJson('/owner/pembeli/'.$owner->id)->assertNotFound();

        $fresh = $this->owner();
        $this->assertSame($hashBefore, $fresh->password);
        $this->assertTrue((bool) $fresh->is_active);
        $this->assertNull($fresh->deleted_at);
    }

    public function test_mass_assignment_extra_fields_are_ignored(): void
    {
        $this->loginOwner();

        $this->postJson('/owner/kategori', [
            'id' => 999999,
            'name' => 'Kategori Sisipan',
            'slug' => 'slug-pilihan-penyerang',
        ])->assertSuccessful();
        $category = Category::where('name', 'Kategori Sisipan')->firstOrFail();
        $this->assertNotSame(999999, $category->id);
        $this->assertNotSame('slug-pilihan-penyerang', $category->slug);

        $this->patchJson('/owner/pembeli/'.$this->buyer()->id.'/status', [
            'is_active' => true,
            'role' => 'owner',
            'email' => 'penyerang@mail.com',
        ])->assertSuccessful();
        $buyer = $this->buyer();
        $this->assertSame('buyer', $buyer->role);
        $this->assertSame('user@mail.com', $buyer->email);

        $this->putJson('/owner/pengaturan/identitas', [
            'store_name' => 'TB Sumber Jaya',
            'store_phone' => '081234567890',
            'store_address' => 'Alamat toko',
            'opening_hours' => '',
            'is_admin' => '1',
            'bank_account_number' => '9999999999',
        ])->assertSuccessful();
        $this->assertDatabaseMissing('store_settings', ['name' => 'is_admin']);
        $this->assertNotSame('9999999999', StoreSetting::where('name', 'bank_account_number')->value('value'));
    }

    public function test_negative_and_huge_numbers_are_rejected(): void
    {
        $this->loginOwner();
        $variant = $this->variantOf('Besi Beton');
        $stockBefore = $this->stockOf($variant);

        foreach ([-5, 0, 1000001, 999999999] as $quantity) {
            $this->postJson('/owner/stok/masuk', [
                'variant_id' => $variant->id,
                'quantity' => $quantity,
            ])->assertUnprocessable();
        }

        $this->postJson('/owner/stok/koreksi', [
            'variant_id' => $variant->id,
            'counted_quantity' => -10,
            'reason' => 'uji',
        ])->assertUnprocessable();

        foreach ([-3, 0, 10000] as $quantity) {
            $this->postJson('/owner/penjualan', [
                'items' => [['variant_id' => $variant->id, 'quantity' => $quantity]],
                'payment_method' => 'cash',
            ])->assertUnprocessable();
        }

        $this->assertSame($stockBefore, $this->stockOf($variant));
        $this->assertDatabaseCount('store_sales', 0);
    }

    public function test_store_sale_uses_database_price_not_client_price(): void
    {
        $this->loginOwner();
        $variant = $this->variantOf('Lem G');

        $this->postJson('/owner/penjualan', [
            'items' => [['variant_id' => $variant->id, 'quantity' => 1, 'price' => 1]],
            'payment_method' => 'cash',
            'total' => 1,
        ])->assertSuccessful();

        $this->assertDatabaseHas('store_sale_items', [
            'product_variant_id' => $variant->id,
            'price' => $variant->price,
        ]);
    }

    public function test_product_update_cannot_hijack_variant_of_other_product(): void
    {
        $this->loginOwner();
        $victim = $this->variantOf('Besi Beton');
        $victimProductId = $victim->product_id;
        $victimPrice = $victim->price;

        $this->postJson('/owner/produk', $this->productPayload('Produk Penyerang', [
            $this->variantPayload('Varian Sendiri'),
        ]))->assertSuccessful();
        $attacker = Product::where('name', 'Produk Penyerang')->firstOrFail();

        $hijack = $this->variantPayload('Varian Curian', $victim->id);
        $hijack['price'] = 1;
        $response = $this->putJson('/owner/produk/'.$attacker->id, $this->productPayload('Produk Penyerang', [$hijack]));

        $fresh = $victim->fresh();
        $this->assertSame($victimProductId, $fresh->product_id);
        $this->assertSame($victimPrice, $fresh->price);
        $this->assertTrue($response->status() >= 400 || $fresh->variant_name !== 'Varian Curian');
    }

    public function test_search_and_sort_injection_do_not_leak_or_break(): void
    {
        $this->makeOrder(OrderStatus::AwaitingConfirmation);
        $this->loginOwner();

        $this->get('/owner/pesanan?q='.urlencode("' OR 1=1 --"))->assertOk()->assertDontSee('TB-'.now()->format('Ymd'));
        $this->get('/owner/pesanan?sort='.urlencode('id; DROP TABLE orders').'&direction='.urlencode('asc; SELECT 1'))->assertStatus(302);
        $this->get('/owner/pesanan/'.urlencode("' OR '1'='1"))->assertNotFound();
        $this->get('/owner/produk?q='.urlencode("' UNION SELECT password FROM users --"))->assertOk();
        $this->get('/owner/produk?q='.urlencode('%'))->assertOk()->assertDontSee('Semen 50 kg');
        $this->get('/owner/pesanan?q='.urlencode('_'))->assertOk()->assertDontSee('TB-'.now()->format('Ymd'));
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_stored_xss_is_escaped_on_owner_and_buyer_pages(): void
    {
        $this->loginOwner();
        $payload = '<script>alert(1)</script>';

        $this->postJson('/owner/produk', $this->productPayload($payload, [
            $this->variantPayload('Varian XSS'),
        ]))->assertSuccessful();
        $this->postJson('/owner/kategori', ['name' => $payload])->assertSuccessful();
        $this->putJson('/owner/pengaturan/identitas', [
            'store_name' => $payload,
            'store_phone' => '081234567890',
            'store_address' => 'Alamat toko',
            'opening_hours' => '',
        ])->assertSuccessful();

        $this->get('/owner/produk')->assertOk()->assertDontSee($payload, false)->assertSee(e($payload), false);
        $this->get('/owner/kategori')->assertOk()->assertDontSee($payload, false);
        $this->get('/')->assertOk()->assertDontSee($payload, false);
        $this->get('/produk')->assertOk()->assertDontSee($payload, false);
    }

    public function test_photo_upload_rejects_php_content_and_traversal_name(): void
    {
        Storage::fake('public');
        $this->loginOwner();

        $phpAsPng = UploadedFile::fake()->createWithContent('foto.png', "<?php system(\$_GET['c']); ?>");
        $this->post('/owner/produk', array_merge($this->productPayload('Produk Shell', [
            $this->variantPayload('Varian Shell'),
        ]), ['photos' => [$phpAsPng]]), ['Accept' => 'application/json'])->assertUnprocessable();
        $this->assertDatabaseMissing('products', ['name' => 'Produk Shell']);

        $traversal = UploadedFile::fake()->image('../../shell.php');
        $this->post('/owner/produk', array_merge($this->productPayload('Produk Traversal', [
            $this->variantPayload('Varian Traversal'),
        ]), ['photos' => [$traversal]]), ['Accept' => 'application/json']);
        foreach (Storage::disk('public')->allFiles() as $path) {
            $this->assertStringNotContainsString('..', $path);
            $this->assertStringNotContainsString('.php', $path);
        }
    }

    public function test_illegal_state_jumps_from_terminal_states_are_rejected(): void
    {
        $cancelled = $this->makeOrder(OrderStatus::Cancelled);
        $completed = $this->makeOrder(OrderStatus::Completed);
        $pickup = $this->makeOrder(OrderStatus::Processing, 'pickup');
        $delivery = $this->makeOrder(OrderStatus::Processing, 'delivery');
        $this->loginOwner();

        $this->postJson('/owner/pesanan/'.$cancelled->order_number.'/konfirmasi-pembayaran')->assertStatus(422);
        $this->postJson('/owner/pesanan/'.$completed->order_number.'/batalkan', ['reason' => 'uji'])->assertStatus(422);
        $this->postJson('/owner/pesanan/'.$completed->order_number.'/tolak-pembayaran', ['reason' => 'uji'])->assertStatus(422);
        $this->postJson('/owner/pesanan/'.$pickup->order_number.'/kirim', ['estimated_arrival' => now()->addDay()->toDateString()])->assertStatus(422);
        $this->postJson('/owner/pesanan/'.$delivery->order_number.'/siap-diambil')->assertStatus(422);

        $this->assertSame(OrderStatus::Cancelled, $cancelled->fresh()->status);
        $this->assertSame(OrderStatus::Completed, $completed->fresh()->status);
        $this->assertSame(OrderStatus::Processing, $pickup->fresh()->status);
        $this->assertSame(OrderStatus::Processing, $delivery->fresh()->status);
    }

    public function test_buyer_method_spoofing_still_blocked(): void
    {
        $category = Category::firstOrFail();
        $this->loginBuyer();

        $this->post('/owner/kategori/'.$category->id, ['_method' => 'DELETE'])->assertNotFound();
        $this->post('/owner/stok/masuk', ['_method' => 'POST', 'variant_id' => 1, 'quantity' => 100])->assertNotFound();
        $this->assertDatabaseHas('categories', ['id' => $category->id]);
    }

    public function test_settings_out_of_range_values_are_rejected(): void
    {
        $this->loginOwner();

        $this->putJson('/owner/pengaturan/titik-toko', [
            'store_latitude' => 999,
            'store_longitude' => -999,
        ])->assertUnprocessable();

        $this->putJson('/owner/pengaturan/tarif-ongkir', [
            'rates' => [['max_km' => 5, 'fee' => -5000, 'days' => 1]],
        ])->assertUnprocessable();

        $this->putJson('/owner/pengaturan/pembayaran', [
            'bank_name' => 'BCA',
            'bank_account_number' => '1234567890',
            'bank_account_holder' => 'TB Sumber Jaya',
            'payment_deadline_hours' => -1,
        ])->assertUnprocessable();
    }

    public function test_owner_password_change_invalidates_old_password(): void
    {
        $this->loginOwner();

        $this->putJson('/owner/pengaturan/password', [
            'current_password' => 'admin-test-123',
            'password' => 'KataSandiBaru#2026',
            'password_confirmation' => 'KataSandiBaru#2026',
        ])->assertSuccessful();

        $this->post('/logout');
        $this->post('/login', ['email' => 'admin@mail.com', 'password' => 'admin-test-123'])->assertSessionHasErrors();
        $this->assertGuest();
        $this->post('/login', ['email' => 'admin@mail.com', 'password' => 'KataSandiBaru#2026'])->assertRedirect('/owner');
    }

    public function test_initial_stock_replay_on_existing_variant_adds_nothing(): void
    {
        $this->loginOwner();
        $this->postJson('/owner/produk', $this->productPayload('Produk Stok Awal', [
            $this->variantPayload('Varian Awal'),
        ]))->assertSuccessful();
        $product = Product::where('name', 'Produk Stok Awal')->firstOrFail();
        $variant = $product->variants()->firstOrFail();
        $this->assertSame(5, $this->stockOf($variant));

        $replay = $this->variantPayload('Varian Awal', $variant->id);
        $replay['initial_stock'] = 100;
        $this->putJson('/owner/produk/'.$product->id, $this->productPayload('Produk Stok Awal', [$replay]))->assertSuccessful();

        $this->assertSame(5, $this->stockOf($variant));
    }

    public function test_image_ids_of_other_product_are_rejected(): void
    {
        $this->loginOwner();
        $otherProduct = Product::where('name', 'Besi Beton')->firstOrFail();
        $otherImage = $otherProduct->images()->create(['path' => 'products/foto-orang-lain.png', 'sort_order' => 0]);
        $otherImageId = $otherImage->id;
        $otherProductId = $otherProduct->id;

        $this->postJson('/owner/produk', $this->productPayload('Produk Foto Sendiri', [
            $this->variantPayload('Varian Foto'),
        ]))->assertSuccessful();
        $product = Product::where('name', 'Produk Foto Sendiri')->firstOrFail();

        $payload = $this->productPayload('Produk Foto Sendiri', [
            $this->variantPayload('Varian Foto', $product->variants()->firstOrFail()->id),
        ]);
        $payload['image_ids'] = [$otherImageId];
        $this->putJson('/owner/produk/'.$product->id, $payload)->assertStatus(422);

        $this->assertDatabaseHas('product_images', ['id' => $otherImageId, 'product_id' => $otherProductId]);
    }

    public function test_duplicate_and_symbol_only_names_do_not_crash(): void
    {
        $this->loginOwner();

        $this->postJson('/owner/kategori', ['name' => 'Kategori Ganda'])->assertSuccessful();
        $this->postJson('/owner/kategori', ['name' => 'Kategori Ganda'])->assertUnprocessable();
        $this->postJson('/owner/kategori', ['name' => '!!!'])->assertSuccessful();
        $this->assertNotSame('', Category::where('name', '!!!')->firstOrFail()->slug);

        $this->postJson('/owner/produk', $this->productPayload('Produk Ganda', [
            $this->variantPayload('Varian Satu'),
        ]))->assertSuccessful();
        $this->postJson('/owner/produk', $this->productPayload('Produk Ganda', [
            $this->variantPayload('Varian Dua'),
        ]))->assertSuccessful();
        $slugs = Product::where('name', 'Produk Ganda')->pluck('slug');
        $this->assertSame(2, $slugs->unique()->count());

        $this->postJson('/owner/produk', $this->productPayload('!!!', [
            $this->variantPayload('Varian Simbol'),
        ]))->assertSuccessful();
        $this->assertNotSame('', Product::where('name', '!!!')->firstOrFail()->slug);
    }

    public function test_deactivated_buyer_cannot_login(): void
    {
        $this->loginOwner();
        $this->patchJson('/owner/pembeli/'.$this->buyer()->id.'/status', ['is_active' => false])->assertSuccessful();
        $this->post('/logout');

        $this->post('/login', ['email' => 'user@mail.com', 'password' => 'user-test-123'])->assertSessionHasErrors();
        $this->assertGuest();
    }

    public function test_pickup_date_cannot_move_to_past(): void
    {
        $order = $this->makeOrder(OrderStatus::Processing, 'pickup');
        $this->loginOwner();

        $this->patchJson('/owner/pesanan/'.$order->order_number.'/tanggal-ambil', [
            'pickup_date' => now()->subDay()->toDateString(),
        ])->assertUnprocessable();
        $this->assertSame(now()->addDay()->toDateString(), $order->fresh()->pickup_date->toDateString());
    }

    public function test_same_proof_file_is_accepted_and_flagged_for_owner(): void
    {
        $first = $this->makeOrder(OrderStatus::AwaitingPayment);
        $second = $this->makeOrder(OrderStatus::AwaitingPayment);
        $this->loginBuyer();

        foreach ([$first, $second] as $order) {
            $this->post('/pesanan/'.$order->order_number.'/bayar', [
                'sender_name' => 'Rina Kusuma',
                'proof' => $this->proofUpload(),
            ])->assertSessionHas('success');
        }
        $this->assertSame(OrderStatus::AwaitingConfirmation, $second->fresh()->status);
        $this->post('/logout');

        $this->loginOwner();
        $this->get('/owner/pesanan/'.$second->order_number)
            ->assertOk()
            ->assertSee('Bukti yang sama persis juga dipakai di pesanan '.$first->order_number);
    }

    public function test_different_proof_file_is_accepted_for_another_order(): void
    {
        $first = $this->makeOrder(OrderStatus::AwaitingPayment);
        $second = $this->makeOrder(OrderStatus::AwaitingPayment);
        $this->loginBuyer();

        $this->post('/pesanan/'.$first->order_number.'/bayar', [
            'sender_name' => 'Rina Kusuma',
            'proof' => $this->proofUpload(),
        ])->assertSessionHas('success');
        $this->post('/pesanan/'.$second->order_number.'/bayar', [
            'sender_name' => 'Rina Kusuma',
            'proof' => UploadedFile::fake()->image('bukti-lain.png', 40, 30),
        ])->assertSessionHas('success');
        $this->assertSame(OrderStatus::AwaitingConfirmation, $second->fresh()->status);
    }

    public function test_owner_detail_warns_about_legacy_duplicate_proof(): void
    {
        $hash = hash('sha256', $this->proofBytes());
        $first = $this->makeOrder(OrderStatus::AwaitingConfirmation);
        $second = $this->makeOrder(OrderStatus::AwaitingConfirmation);
        Payment::query()->update(['proof_hash' => $hash]);

        $this->loginOwner();
        $this->get('/owner/pesanan/'.$second->order_number)
            ->assertOk()
            ->assertSee('Bukti yang sama persis juga dipakai di pesanan '.$first->order_number);
    }

    public function test_owner_detail_marks_missing_proof_file(): void
    {
        $order = $this->makeOrder(OrderStatus::AwaitingConfirmation);

        $this->loginOwner();
        $this->get('/owner/pesanan/'.$order->order_number)->assertOk()->assertSee('File bukti hilang');

        Storage::disk('local')->put(Payment::firstOrFail()->proof_path, $this->proofBytes());
        $this->get('/owner/pesanan/'.$order->order_number)->assertOk()->assertDontSee('File bukti hilang');
    }

    public function test_product_save_flashes_success_for_next_page(): void
    {
        $this->loginOwner();
        $this->postJson('/owner/produk', $this->productPayload('Produk Flash', [$this->variantPayload('Varian Flash')]))
            ->assertOk()
            ->assertSessionHas('success', 'Produk ditambahkan.');
    }

    private function proofBytes(): string
    {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8Xw8AAwMCAO+ip1sAAAAASUVORK5CYII=');
    }

    private function proofUpload(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('bukti.png', $this->proofBytes());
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

    private function variantOf(string $productName): ProductVariant
    {
        return ProductVariant::query()
            ->with(['product', 'brand', 'unit'])
            ->whereHas('product', fn ($query) => $query->where('name', $productName))
            ->orderBy('id')
            ->firstOrFail();
    }

    private function stockOf(ProductVariant $variant): int
    {
        return (int) StockMovement::where('product_variant_id', $variant->id)->sum('quantity');
    }

    private function makeOrder(OrderStatus $status, string $method = 'delivery'): Order
    {
        $variant = $this->variantOf('Besi Beton');
        $this->orderSequence++;
        $order = Order::create([
            'order_number' => 'TB-'.now()->format('Ymd').'-'.str_pad((string) $this->orderSequence, 4, '0', STR_PAD_LEFT),
            'user_id' => $this->buyer()->id,
            'fulfillment_method' => $method,
            'recipient_name' => 'Rina Kusuma',
            'recipient_phone' => '081388214402',
            'shipping_address' => $method === 'delivery' ? 'Jl. Cendana Blok B No. 7, Depok' : null,
            'shipping_latitude' => $method === 'delivery' ? -6.398200 : null,
            'shipping_longitude' => $method === 'delivery' ? 106.842100 : null,
            'shipping_distance_km' => $method === 'delivery' ? 1.25 : null,
            'shipping_fee' => $method === 'delivery' ? 20000 : 0,
            'note' => null,
            'payment_due_at' => now()->addDay(),
            'pickup_date' => $method === 'pickup' ? now()->addDay()->toDateString() : null,
            'estimated_arrival' => null,
        ]);
        $order->items()->create([
            'product_variant_id' => $variant->id,
            'product_name' => $variant->product->name,
            'variant_label' => $variant->label() ?: null,
            'unit_name' => $variant->unit->name,
            'price' => $variant->price,
            'quantity' => 1,
        ]);
        $order->stockMovements()->create([
            'product_variant_id' => $variant->id,
            'type' => 'order',
            'quantity' => -1,
            'created_by' => null,
            'note' => $order->order_number,
        ]);
        $sequence = match ($status) {
            OrderStatus::AwaitingConfirmation => [OrderStatus::AwaitingPayment, OrderStatus::AwaitingConfirmation],
            OrderStatus::Processing => [OrderStatus::AwaitingPayment, OrderStatus::AwaitingConfirmation, OrderStatus::Processing],
            OrderStatus::Completed => [OrderStatus::AwaitingPayment, OrderStatus::AwaitingConfirmation, OrderStatus::Processing, $method === 'pickup' ? OrderStatus::ReadyForPickup : OrderStatus::Shipped, OrderStatus::Completed],
            OrderStatus::Cancelled => [OrderStatus::AwaitingPayment, OrderStatus::Cancelled],
            default => [OrderStatus::AwaitingPayment],
        };
        foreach ($sequence as $step) {
            $order->statusLogs()->create([
                'status' => $step,
                'changed_by' => null,
                'note' => null,
            ]);
        }
        if ($status !== OrderStatus::AwaitingPayment && $status !== OrderStatus::Cancelled) {
            Payment::create([
                'order_id' => $order->id,
                'proof_path' => 'payment_proofs/'.str_repeat('b', 40).'.png',
                'sender_name' => 'Rina Kusuma',
                'status' => $status === OrderStatus::AwaitingConfirmation ? PaymentStatus::Pending : PaymentStatus::Confirmed,
                'owner_note' => null,
                'verified_by' => $status === OrderStatus::AwaitingConfirmation ? null : $this->owner()->id,
                'verified_at' => $status === OrderStatus::AwaitingConfirmation ? null : now(),
            ]);
        }

        return $order->fresh();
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
