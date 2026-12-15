<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Address;
use App\Models\Brand;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\FulfillmentService;
use App\Services\OrderService;
use App\Services\OrderStatusService;
use App\Services\PaymentService;
use App\Services\ProductImageService;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class StoreFlowTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    public function test_public_pages_render_cleanly(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertSee('TB Sumber Jaya')
            ->assertSee('Kayu Meranti')
            ->assertSee('alt="Dynamix"', false)
            ->assertSee('/images/brands/avitex.avif', false)
            ->assertSee('/images/brands/avitex.png', false)
            ->assertDontSee('Niro Granite');
        $this->get('/produk')->assertOk()->assertSee('Katalog');
        $this->get('/produk?q=Gresik')->assertOk()->assertSee('Semen')->assertSee('Rp 50.000')->assertDontSee('Kayu Meranti');
        $this->get('/produk?q=tidakada999')->assertOk()->assertSee('Produk tidak ditemukan');
        $this->get('/produk/semen')->assertOk()->assertSee('Rp 50.000');
        $this->get('/kontak')->assertOk()->assertSee('Ongkos kirim per jarak');
        $this->get('/privasi')->assertOk()->assertSee('Kebijakan Privasi');
        $this->get('/login')->assertOk()->assertSee('Masuk');
        $this->get('/register')->assertOk()->assertSee('Buat akun');
    }

    public function test_search_suggestions_match_products_and_ignore_short_terms(): void
    {
        $this->getJson('/produk/saran?q=Gresik')
            ->assertOk()
            ->assertJsonPath('items.0.name', 'Semen')
            ->assertJsonPath('items.0.price', 50000)
            ->assertJsonPath('items.0.unit', 'sak')
            ->assertJsonMissing(['name' => 'Kayu Meranti']);
        $this->getJson('/produk/saran?q=besi')->assertOk()->assertJsonPath('items.0.name', 'Besi Beton');
        $this->getJson('/produk/saran?q=s')->assertOk()->assertExactJson(['items' => []]);
        $this->getJson('/produk/saran?q=tidakada999')->assertOk()->assertExactJson(['items' => []]);
    }

    public function test_product_detail_links_calculable_material_to_preselected_calculator(): void
    {
        $this->get('/produk/semen')->assertOk()->assertSee('/kalkulator?bahan=semen', false);
        $this->get('/produk/kuas-cat')->assertOk()->assertDontSee('Hitung kebutuhan bahan');
        $preselected = $this->get('/kalkulator?bahan=pasir-campur')->assertOk();
        $this->assertSame('pasir-campur', $preselected->viewData('materials')[$preselected->viewData('selectedIndex')]['slug']);
        $this->assertSame(0, $this->get('/kalkulator?bahan=tidakada')->viewData('selectedIndex'));
    }

    public function test_catalog_seeder_updates_old_catalog_without_duplicating_stock(): void
    {
        $tinerB = Product::where('slug', 'tiner-b')->firstOrFail();
        $tinerB->variants()->update(['brand_id' => Brand::firstOrCreate(['name' => 'Avian'])->id]);
        $paint = Product::where('slug', 'cat-kayu-1-kg')->firstOrFail();
        $oldPaint = $paint->variants()->create(['brand_id' => $paint->variants()->value('brand_id'), 'unit_id' => $paint->variants()->value('unit_id'), 'variant_name' => 'Putih', 'price' => 85000]);
        $stockBefore = StockMovement::count();

        $this->seed(CatalogSeeder::class);

        $this->assertSame(['Srikaya Emas'], $tinerB->variants()->with('brand')->get()->pluck('brand.name')->unique()->values()->all());
        $this->assertFalse($oldPaint->fresh()->is_active);
        $this->assertSame($stockBefore, StockMovement::count());
        $this->get(route('catalog.show', ['slug' => 'cat-tembok-5-kg']))
            ->assertOk()
            ->assertSee('Cari nama atau kode')
            ->assertSee('Stone Grey');
    }

    public function test_calculator_lists_only_sellable_materials_with_capacity(): void
    {
        $this->get('/kalkulator')
            ->assertOk()
            ->assertSee('Kalkulator Bahan')
            ->assertSee('Pasir Lumajang')
            ->assertSee('Cat Tembok 5 kg')
            ->assertDontSee('Kuas Cat');

        $this->get('/')
            ->assertOk()
            ->assertSee(route('calculator'))
            ->assertSeeInOrder(['Hitung kebutuhan', 'Cat Tembok 5 kg', 'Semen', 'Besi Beton', 'Hitung bahan lain']);

        ProductVariant::whereNotNull('calculator_basis')->update(['is_active' => false]);

        $this->get('/kalkulator')->assertOk()->assertSee('Kalkulator belum tersedia');
        $this->get('/')->assertOk()->assertDontSee('Hitung kebutuhan');
    }

    public function test_product_photo_is_stored_as_square_formats_and_shown_on_card(): void
    {
        Storage::fake(ProductImageService::DISK);
        $source = sys_get_temp_dir().'/'.uniqid('foto-').'.png';
        imagepng(imagecreatetruecolor(1600, 1200), $source);
        $product = Product::where('slug', 'semen')->firstOrFail();

        $path = app(ProductImageService::class)->store($source, $product->slug);
        $product->images()->create(['path' => $path, 'sort_order' => 0]);
        unlink($source);

        $disk = Storage::disk(ProductImageService::DISK);
        foreach (['avif', 'webp', 'jpg'] as $format) {
            $disk->assertExists("products/semen.{$format}");
        }
        $this->assertSame([1024, 1024], array_slice(getimagesizefromstring($disk->get('products/semen.jpg')), 0, 2));
        $this->get(route('catalog.index'))->assertSee('/storage/products/semen.avif', false);
    }

    public function test_contact_shows_store_map_and_distance_ranges(): void
    {
        $this->get('/kontak')
            ->assertOk()
            ->assertSee('storeMap(', false)
            ->assertSee('https://www.google.com/maps/dir/?api=1&amp;destination=', false)
            ->assertSee('0 - 5 km')
            ->assertSee('Estimasi 1 hari')
            ->assertDontSee('sampai')
            ->assertDontSee('setelah pembayaran dikonfirmasi');
    }

    public function test_catalog_shows_one_card_per_product_and_only_sellable_variants(): void
    {
        $catalog = $this->get('/produk')->assertOk();
        $this->assertSame(1, substr_count($catalog->getContent(), '/produk/semen"'));

        $gresik = ProductVariant::whereHas('brand', fn ($query) => $query->where('name', 'Gresik'))->firstOrFail();
        $this->get('/produk/semen?varian='.$gresik->id)
            ->assertOk()
            ->assertSee('Gresik')
            ->assertSee('Dynamix')
            ->assertSee('Merdeka')
            ->assertSee('Rp 61.000');

        $this->get('/produk/besi-beton')->assertOk()->assertSee('10 mm')->assertDontSee('Tanpa Merek');

        ProductVariant::whereHas('brand', fn ($query) => $query->where('name', 'Dynamix'))->update(['is_active' => false]);
        $this->get('/produk/semen')->assertOk()->assertDontSee('Dynamix');

        $this->get('/produk/tidak-ada')->assertNotFound();
    }

    public function test_direct_checkout_orders_only_that_product_and_keeps_cart(): void
    {
        $gresik = $this->variantOf('Semen', 'Gresik');
        $merdeka = $this->variantOf('Semen', 'Merdeka');
        $pickupDate = array_key_first(app(FulfillmentService::class)->pickupDates());
        $this->post('/login', ['email' => 'user@mail.com', 'password' => 'user-test-123']);
        $this->post('/keranjang', ['variant_id' => $gresik->id, 'quantity' => 2]);
        $stockBefore = ProductVariant::withStock()->find($merdeka->id)->availableStock();

        $this->post('/checkout/langsung', ['variant_id' => $merdeka->id, 'quantity' => 3])
            ->assertRedirect('/checkout?langsung=1');

        $this->get('/checkout?langsung=1')
            ->assertOk()
            ->assertSee('Merdeka')
            ->assertDontSee('Gresik')
            ->assertSee('Kembali ke produk');

        $this->post('/checkout', [
            'fulfillment_method' => 'pickup',
            'pickup_name' => 'Pak Udin',
            'pickup_phone' => '0812-0000-1111',
            'pickup_date' => $pickupDate,
            'idempotency_key' => 'test-direct-001',
            'langsung' => 1,
        ])->assertRedirect();

        $order = Order::sole();
        $this->assertMatchesRegularExpression('/^TB-\d{8}-0001$/', $order->order_number);
        $this->assertSame('pickup', $order->fulfillment_method);
        $this->assertSame('Pak Udin', $order->recipient_name);
        $this->assertSame(0, $order->shipping_fee);
        $this->assertSame($pickupDate, $order->pickup_date->toDateString());
        $this->assertSame(3, $order->items()->sole()->quantity);
        $this->assertSame(OrderStatus::AwaitingPayment, $order->statusLogs()->sole()->status);
        $this->assertSame($stockBefore - 3, ProductVariant::withStock()->find($merdeka->id)->availableStock());
        $this->assertSame(2, CartItem::sole()->quantity);
        $this->assertNull(session('direct_checkout'));
    }

    public function test_cart_checkout_delivers_by_distance_saves_address_and_clears_cart(): void
    {
        $gresik = $this->variantOf('Semen', 'Gresik');
        $this->post('/login', ['email' => 'user@mail.com', 'password' => 'user-test-123']);
        $this->post('/keranjang', ['variant_id' => $gresik->id, 'quantity' => 2]);

        $this->get('/checkout')->assertOk()->assertSee('Jl. Cendana Blok B No. 7')->assertSee('km, gratis ongkir');

        $this->fakePhoton(-6.33176, 106.83512);

        $payload = [
            'fulfillment_method' => 'delivery',
            'saved_address_id' => 'new',
            'recipient_name' => 'Rina Kusuma',
            'recipient_phone' => '0813-8821-4402',
            'street' => 'Jl. Lenteng Agung Raya No. 3, Jagakarsa, Jakarta Selatan',
            'latitude' => -6.33176,
            'longitude' => 106.83512,
            'address_label' => 'Proyek Beji',
            'idempotency_key' => 'test-delivery-001',
        ];
        $this->post('/checkout', $payload)->assertRedirect();
        $this->post('/checkout', $payload)->assertRedirect();

        $order = Order::sole();
        $this->assertSame('delivery', $order->fulfillment_method);
        $this->assertSame(20000, $order->shipping_fee);
        $this->assertEqualsWithDelta(8.0, (float) $order->shipping_distance_km, 0.05);
        $this->assertSame(-2, StockMovement::where('order_id', $order->id)->sole()->quantity);
        $this->assertSame(0, CartItem::count());
        $this->assertTrue(Address::where('label', 'Proyek Beji')->where('is_default', false)->exists());
    }

    public function test_checkout_rejects_far_address_and_closed_pickup_day(): void
    {
        $this->post('/login', ['email' => 'user@mail.com', 'password' => 'user-test-123']);
        $this->post('/keranjang', ['variant_id' => $this->variantOf('Semen', 'Gresik')->id, 'quantity' => 1]);

        $this->fakePhoton(-6.2, 106.83512);

        $this->post('/checkout', [
            'fulfillment_method' => 'delivery',
            'saved_address_id' => 'new',
            'recipient_name' => 'Rina Kusuma',
            'recipient_phone' => '0813-8821-4402',
            'street' => 'Jl. Jauh Sekali No. 1, Jakarta',
            'latitude' => -6.2,
            'longitude' => 106.83512,
            'idempotency_key' => 'test-far-001',
        ])->assertSessionHas('error');

        $this->post('/checkout', [
            'fulfillment_method' => 'pickup',
            'pickup_name' => 'Rina Kusuma',
            'pickup_phone' => '0813-8821-4402',
            'pickup_date' => Carbon::today()->next(Carbon::SUNDAY)->toDateString(),
            'idempotency_key' => 'test-sunday-001',
        ])->assertSessionHasErrors('pickup_date');

        $this->assertSame(0, Order::count());
        $this->assertSame(1, Address::count());
        $this->assertSame(1, CartItem::count());
    }

    public function test_checkout_rejects_forged_coordinates_near_store(): void
    {
        $this->post('/login', ['email' => 'user@mail.com', 'password' => 'user-test-123']);
        $this->post('/keranjang', ['variant_id' => $this->variantOf('Semen', 'Gresik')->id, 'quantity' => 1]);

        $this->fakePhotonEmpty();
        $this->fakeNominatimReverse([
            'road' => 'Jalan Tole Iskandar',
            'village' => 'Depok',
            'city_district' => 'Pancoran Mas',
            'city' => 'Depok',
            'postcode' => '16436',
        ]);

        $this->post('/checkout', [
            'fulfillment_method' => 'delivery',
            'saved_address_id' => 'new',
            'recipient_name' => 'Rina Kusuma',
            'recipient_phone' => '0813-8821-4402',
            'street' => 'Jl. Proyek Baru No. 3, Beji',
            'latitude' => -6.40376,
            'longitude' => 106.83512,
            'idempotency_key' => 'test-forged-001',
        ])->assertSessionHas('error');

        $this->assertSame(0, Order::count());
        $this->assertSame(1, Address::count());
    }

    public function test_checkout_accepts_address_verified_by_reverse_geocoding(): void
    {
        $this->post('/login', ['email' => 'user@mail.com', 'password' => 'user-test-123']);
        $this->post('/keranjang', ['variant_id' => $this->variantOf('Semen', 'Gresik')->id, 'quantity' => 1]);

        $this->fakePhotonEmpty();
        $this->fakeNominatimReverse([
            'road' => 'Jalan Tole Iskandar',
            'village' => 'Depok',
            'city_district' => 'Pancoran Mas',
            'city' => 'Depok',
            'postcode' => '16436',
        ]);

        $this->post('/checkout', [
            'fulfillment_method' => 'delivery',
            'saved_address_id' => 'new',
            'recipient_name' => 'Rina Kusuma',
            'recipient_phone' => '0813-8821-4402',
            'street' => 'Jl. Raya Tole Iskandar No. 5, Pancoran Mas, Depok',
            'latitude' => -6.40376,
            'longitude' => 106.83512,
            'idempotency_key' => 'test-reverse-001',
        ])->assertRedirect();

        $order = Order::sole();
        $this->assertSame('delivery', $order->fulfillment_method);
        $this->assertSame(0, $order->shipping_fee);
        $this->assertEqualsWithDelta(0.0, (float) $order->shipping_distance_km, 0.05);
    }

    public function test_checkout_rejects_delivery_when_address_cannot_be_verified(): void
    {
        $this->post('/login', ['email' => 'user@mail.com', 'password' => 'user-test-123']);
        $this->post('/keranjang', ['variant_id' => $this->variantOf('Semen', 'Gresik')->id, 'quantity' => 1]);

        Http::fake([
            'photon.komoot.io/*' => Http::response(null, 500),
            'nominatim.openstreetmap.org/*' => Http::response(null, 500),
        ]);

        $this->post('/checkout', [
            'fulfillment_method' => 'delivery',
            'saved_address_id' => 'new',
            'recipient_name' => 'Rina Kusuma',
            'recipient_phone' => '0813-8821-4402',
            'street' => 'Jl. Proyek Baru No. 3, Beji',
            'latitude' => -6.33176,
            'longitude' => 106.83512,
            'idempotency_key' => 'test-unverified-001',
        ])->assertSessionHas('error');

        $this->assertSame(0, Order::count());
        $this->assertSame(1, Address::count());
    }

    public function test_checkout_rejects_saved_address_with_forged_coordinates(): void
    {
        $this->post('/login', ['email' => 'user@mail.com', 'password' => 'user-test-123']);
        $this->post('/keranjang', ['variant_id' => $this->variantOf('Semen', 'Gresik')->id, 'quantity' => 1]);

        Address::where('label', 'Rumah')->update([
            'latitude' => -6.40376,
            'longitude' => 106.83512,
        ]);
        $this->fakePhotonEmpty();
        $this->fakeNominatimReverse([
            'road' => 'Jalan Tole Iskandar',
            'village' => 'Depok',
            'city_district' => 'Pancoran Mas',
            'city' => 'Depok',
            'postcode' => '16436',
        ]);

        $this->post('/checkout', [
            'fulfillment_method' => 'delivery',
            'saved_address_id' => (string) Address::where('label', 'Rumah')->value('id'),
            'idempotency_key' => 'test-saved-forged-001',
        ])->assertSessionHas('error');

        $this->assertSame(0, Order::count());
        $this->assertEqualsWithDelta(-6.40376, (float) Address::where('label', 'Rumah')->value('latitude'), 0.00001);
    }

    public function test_checkout_uses_client_pin_when_geocode_returns_coarse_point(): void
    {
        $this->post('/login', ['email' => 'user@mail.com', 'password' => 'user-test-123']);
        $this->post('/keranjang', ['variant_id' => $this->variantOf('Semen', 'Gresik')->id, 'quantity' => 1]);

        $this->fakePhoton(-6.35, 106.83512);

        $this->post('/checkout', [
            'fulfillment_method' => 'delivery',
            'saved_address_id' => 'new',
            'recipient_name' => 'Rina Kusuma',
            'recipient_phone' => '0813-8821-4402',
            'street' => 'Jl. Lenteng Agung Raya No. 3, Jagakarsa, Jakarta Selatan',
            'latitude' => -6.33176,
            'longitude' => 106.83512,
            'idempotency_key' => 'test-coarse-geocode-001',
        ])->assertRedirect();

        $order = Order::sole();
        $this->assertSame('delivery', $order->fulfillment_method);
        $this->assertSame(20000, $order->shipping_fee);
        $this->assertEqualsWithDelta(8.0, (float) $order->shipping_distance_km, 0.05);
        $this->assertEqualsWithDelta(-6.33176, (float) $order->shipping_latitude, 0.00001);
        $this->assertEqualsWithDelta(106.83512, (float) $order->shipping_longitude, 0.00001);
    }

    public function test_checkout_accepts_address_when_geocode_falls_back_to_far_city_point(): void
    {
        $this->post('/login', ['email' => 'user@mail.com', 'password' => 'user-test-123']);
        $this->post('/keranjang', ['variant_id' => $this->variantOf('Semen', 'Gresik')->id, 'quantity' => 1]);

        $this->fakePhoton(-6.30, 106.80);
        $this->fakeNominatimReverse([
            'road' => 'Jalan Tole Iskandar',
            'village' => 'Depok',
            'city_district' => 'Pancoran Mas',
            'city' => 'Depok',
            'postcode' => '16436',
        ]);

        $this->post('/checkout', [
            'fulfillment_method' => 'delivery',
            'saved_address_id' => 'new',
            'recipient_name' => 'Rina Kusuma',
            'recipient_phone' => '0813-8821-4402',
            'street' => 'Jl. Raya Tole Iskandar No. 5, Pancoran Mas, Depok',
            'latitude' => -6.40376,
            'longitude' => 106.83512,
            'idempotency_key' => 'test-far-city-geocode-001',
        ])->assertRedirect();

        $order = Order::sole();
        $this->assertSame('delivery', $order->fulfillment_method);
        $this->assertSame(0, $order->shipping_fee);
        $this->assertEqualsWithDelta(0.0, (float) $order->shipping_distance_km, 0.05);
    }

    public function test_checkout_rejects_reverse_match_on_single_common_word(): void
    {
        $this->post('/login', ['email' => 'user@mail.com', 'password' => 'user-test-123']);
        $this->post('/keranjang', ['variant_id' => $this->variantOf('Semen', 'Gresik')->id, 'quantity' => 1]);

        $this->fakePhotonEmpty();
        $this->fakeNominatimReverse([
            'road' => 'Jalan Taman Indah',
            'city_district' => 'Pancoran Mas',
            'city' => 'Depok',
            'postcode' => '16436',
        ]);

        $this->post('/checkout', [
            'fulfillment_method' => 'delivery',
            'saved_address_id' => 'new',
            'recipient_name' => 'Rina Kusuma',
            'recipient_phone' => '0813-8821-4402',
            'street' => 'Jl. Taman Sari No. 1, Beji, Depok',
            'latitude' => -6.33176,
            'longitude' => 106.83512,
            'idempotency_key' => 'test-single-word-001',
        ])->assertSessionHas('error');

        $this->assertSame(0, Order::count());
        $this->assertSame(1, Address::count());
    }

    private function fakePhoton(float $latitude, float $longitude): void
    {
        Http::fake([
            'photon.komoot.io/*' => Http::response([
                'features' => [[
                    'geometry' => ['coordinates' => [$longitude, $latitude]],
                    'properties' => ['name' => 'Jl. Proyek Baru'],
                ]],
            ], 200),
        ]);
    }

    private function fakePhotonEmpty(): void
    {
        Http::fake([
            'photon.komoot.io/*' => Http::response(['features' => []], 200),
        ]);
    }

    private function fakeNominatimReverse(array $address): void
    {
        Http::fake([
            'nominatim.openstreetmap.org/*' => Http::response([
                'address' => $address,
            ], 200),
        ]);
    }

    public function test_guest_is_redirected_to_login_when_adding_to_cart_and_returns_after_login(): void
    {
        $response = $this->from('/produk/semen')->post('/keranjang', [
            'product_id' => 1,
            'quantity' => 2,
        ]);

        $response->assertRedirect('/login');

        $login = $this->post('/login', [
            'email' => 'user@mail.com',
            'password' => 'user-test-123',
        ]);

        $login->assertRedirect('/produk/semen');
    }

    public function test_removed_cart_item_can_be_restored(): void
    {
        $gresik = $this->variantOf('Semen', 'Gresik');
        $this->post('/login', ['email' => 'user@mail.com', 'password' => 'user-test-123']);
        $this->post('/keranjang', ['variant_id' => $gresik->id, 'quantity' => 3]);
        $item = CartItem::sole();

        $this->delete("/keranjang/{$item->id}")
            ->assertSessionHas('cart_removed', ['variant_id' => $gresik->id, 'quantity' => 3]);
        $this->assertSame(0, CartItem::count());

        $this->get('/keranjang')->assertSee('Urungkan');
        $this->post('/keranjang', ['variant_id' => $gresik->id, 'quantity' => 3]);
        $this->assertSame(3, CartItem::sole()->quantity);
    }

    public function test_cart_rejects_overstock_and_skips_inactive_variants(): void
    {
        $gresik = $this->variantOf('Semen', 'Gresik');
        $merdeka = $this->variantOf('Semen', 'Merdeka');
        $this->post('/login', ['email' => 'user@mail.com', 'password' => 'user-test-123']);

        $this->post('/keranjang', ['variant_id' => $gresik->id, 'quantity' => 101])->assertSessionHas('error');
        $this->post('/keranjang', ['variant_id' => $gresik->id, 'quantity' => 2]);
        $this->post('/keranjang', ['variant_id' => $merdeka->id, 'quantity' => 1]);

        $merdeka->update(['is_active' => false]);

        $this->get('/keranjang')
            ->assertOk()
            ->assertSee('Tidak tersedia')
            ->assertSee('Rp 122.000');

        $this->post('/keranjang', ['variant_id' => $merdeka->id, 'quantity' => 1])->assertSessionHas('error');
    }

    public function test_buyer_pays_and_follows_pickup_order_until_completed(): void
    {
        Storage::fake('local');
        $this->loginAsBuyer();
        $order = $this->placeOrder([[$this->variantOf('Semen', 'Gresik'), 2]]);
        $orderUrl = '/akun/pesanan/'.$order->order_number;
        $paymentUrl = '/pesanan/'.$order->order_number.'/bayar';

        $this->get($paymentUrl)->assertOk()->assertSee('Rp 122.000');

        $this->post($paymentUrl, [
            'sender_name' => 'Rina Kusuma',
            'proof' => UploadedFile::fake()->image('bukti.jpg'),
        ])->assertRedirect($orderUrl)->assertSessionHas('success');

        $payment = Payment::sole();
        $this->assertSame(PaymentStatus::Pending, $payment->status);
        Storage::disk('local')->assertExists($payment->proof_path);
        $this->assertSame(OrderStatus::AwaitingConfirmation, $order->fresh()->status);
        $this->get($orderUrl)->assertOk()->assertSee('Menunggu Konfirmasi')->assertSee('aria-label="Tahap pesanan"', false);
        $this->get('/pesanan/'.$order->order_number.'/bukti/'.$payment->id)->assertOk();

        $this->post($paymentUrl, [
            'sender_name' => 'Rina Kusuma',
            'proof' => UploadedFile::fake()->image('bukti-lagi.jpg'),
        ])->assertSessionHas('error');
        $this->assertSame(1, Payment::count());
        $this->assertCount(1, Storage::disk('local')->allFiles('payment_proofs'));

        $this->get($paymentUrl)->assertRedirect($orderUrl);
        $this->post($orderUrl.'/batalkan')->assertSessionHas('error');
        $this->post($orderUrl.'/terima')->assertSessionHas('error');

        $this->advanceOrder($order, OrderStatus::Processing, OrderStatus::ReadyForPickup);
        $this->get($orderUrl)->assertOk()->assertSee('Siap Diambil')->assertSee('Sudah diambil');

        $this->post($orderUrl.'/terima')->assertSessionHas('success');
        $this->post($orderUrl.'/terima')->assertSessionHas('error');
        $this->assertSame(OrderStatus::Completed, $order->fresh()->status);
        $this->assertSame(1, $order->statusLogs()->where('status', OrderStatus::Completed)->count());

        $this->get('/akun/pesanan?status=completed')->assertOk()->assertSee($order->order_number);
        $this->get('/akun/pesanan?status=awaiting_payment')->assertOk()->assertDontSee($order->order_number);
        $this->get('/akun/pesanan?status=ngawur')->assertOk()->assertSee($order->order_number);
    }

    public function test_buyer_cancel_restores_stock_once_and_blocks_later_payment(): void
    {
        Storage::fake('local');
        $merdeka = $this->variantOf('Semen', 'Merdeka');
        $stockBefore = $this->stockOf($merdeka);
        $this->loginAsBuyer();
        $order = $this->placeOrder([[$merdeka, 3]]);
        $orderUrl = '/akun/pesanan/'.$order->order_number;
        $this->assertSame($stockBefore - 3, $this->stockOf($merdeka));

        $this->post($orderUrl.'/batalkan')->assertRedirect($orderUrl)->assertSessionHas('success');
        $this->post($orderUrl.'/batalkan')->assertSessionHas('error');

        $this->assertSame($stockBefore, $this->stockOf($merdeka));
        $this->assertSame(1, StockMovement::where('order_id', $order->id)->where('type', 'cancellation')->count());
        $cancelLog = $order->latestStatus()->sole();
        $this->assertSame(OrderStatus::Cancelled, $cancelLog->status);
        $this->assertSame($order->user_id, $cancelLog->changed_by);

        $this->post('/pesanan/'.$order->order_number.'/bayar', [
            'sender_name' => 'Rina Kusuma',
            'proof' => UploadedFile::fake()->image('bukti.jpg'),
        ])->assertSessionHas('error');
        $this->assertSame(0, Payment::count());
        $this->assertSame([], Storage::disk('local')->allFiles('payment_proofs'));

        $this->get('/pesanan/'.$order->order_number.'/bayar')->assertRedirect($orderUrl);
        $this->get($orderUrl)->assertOk()->assertSee('Anda membatalkan pesanan ini.')->assertSee('Pesan ulang');
    }

    public function test_overdue_order_expires_once_and_rejects_late_proof(): void
    {
        Storage::fake('local');
        $gresik = $this->variantOf('Semen', 'Gresik');
        $stockBefore = $this->stockOf($gresik);
        $this->loginAsBuyer();
        $order = $this->placeOrder([[$gresik, 4]]);

        $this->travelTo($order->payment_due_at->copy()->subMinute());
        $this->get('/akun/pesanan')->assertOk();
        $this->assertSame(OrderStatus::AwaitingPayment, $order->fresh()->status);

        $this->travelTo($order->payment_due_at->copy()->addSecond());
        $this->post('/pesanan/'.$order->order_number.'/bayar', [
            'sender_name' => 'Rina Kusuma',
            'proof' => UploadedFile::fake()->image('bukti.jpg'),
        ])->assertSessionHas('error');

        $cancelLog = $order->latestStatus()->sole();
        $this->assertSame(OrderStatus::Cancelled, $cancelLog->status);
        $this->assertNull($cancelLog->changed_by);
        $this->assertSame($stockBefore, $this->stockOf($gresik));
        $this->assertSame(0, Payment::count());
        $this->assertSame([], Storage::disk('local')->allFiles('payment_proofs'));
        $this->assertSame(0, app(OrderService::class)->expireOverdue());
        $this->assertSame(1, StockMovement::where('order_id', $order->id)->where('type', 'cancellation')->count());
        $this->get('/akun/pesanan/'.$order->order_number)->assertSee('Batas waktu pembayaran terlewati.');

        $this->travelBack();
        $lateOrder = $this->placeOrder([[$gresik, 1]], 'order-late');
        $this->travelTo($lateOrder->payment_due_at->copy()->addMinute());

        $result = app(PaymentService::class)->uploadProof($lateOrder, 'Rina Kusuma', UploadedFile::fake()->image('telat.jpg'));

        $this->assertStringContainsString('Batas waktu pembayaran', $result['error']);
        $this->assertSame(OrderStatus::Cancelled, $lateOrder->fresh()->status);
        $this->assertSame([], Storage::disk('local')->allFiles('payment_proofs'));
        $this->assertSame($stockBefore, $this->stockOf($gresik));
    }

    public function test_reorder_refills_cart_within_stock_and_skips_unavailable(): void
    {
        $gresik = $this->variantOf('Semen', 'Gresik');
        $merdeka = $this->variantOf('Semen', 'Merdeka');
        $this->loginAsBuyer();
        $order = $this->placeOrder([[$gresik, 2], [$merdeka, 1]]);
        $orderUrl = '/akun/pesanan/'.$order->order_number;
        $this->post($orderUrl.'/batalkan');

        $gresikStock = $this->stockOf($gresik);
        $this->post('/keranjang', ['variant_id' => $gresik->id, 'quantity' => $gresikStock - 1]);
        $merdeka->update(['is_active' => false]);

        $this->post($orderUrl.'/pesan-ulang')->assertRedirect('/keranjang')->assertSessionHas('success');

        $this->assertSame($gresikStock, CartItem::where('product_variant_id', $gresik->id)->sole()->quantity);
        $this->assertFalse(CartItem::where('product_variant_id', $merdeka->id)->exists());

        $gresik->update(['is_active' => false]);
        $this->post($orderUrl.'/pesan-ulang')->assertRedirect($orderUrl)->assertSessionHas('error');
    }

    public function test_buyer_cannot_touch_another_users_order_and_owner_login_redirects_to_owner(): void
    {
        Storage::fake('local');
        $this->loginAsBuyer();
        $order = $this->placeOrder([[$this->variantOf('Semen', 'Gresik'), 1]]);
        $this->post('/logout');

        $this->post('/register', [
            'name' => 'Budi Pembeli',
            'email' => 'budi@contoh.example',
            'phone' => '081299998888',
            'password' => 'Rahasia#1',
            'password_confirmation' => 'Rahasia#1',
        ])->assertRedirect('/produk');

        $orderUrl = '/akun/pesanan/'.$order->order_number;
        $this->get($orderUrl)->assertNotFound();
        $this->get('/pesanan/'.$order->order_number.'/bayar')->assertNotFound();
        $this->post('/pesanan/'.$order->order_number.'/bayar', [
            'sender_name' => 'Budi',
            'proof' => UploadedFile::fake()->image('bukti.jpg'),
        ])->assertNotFound();
        $this->post($orderUrl.'/batalkan')->assertNotFound();
        $this->post($orderUrl.'/terima')->assertNotFound();
        $this->post($orderUrl.'/pesan-ulang')->assertNotFound();
        $this->get('/akun/pesanan')->assertOk()->assertDontSee($order->order_number);

        $this->assertSame(OrderStatus::AwaitingPayment, $order->fresh()->status);
        $this->assertSame(0, Payment::count());
        $this->assertSame([], Storage::disk('local')->allFiles('payment_proofs'));

        $this->post('/logout')->assertRedirect('/');
        $this->post('/login', ['email' => 'admin@mail.com', 'password' => 'admin-test-123'])->assertRedirect('/owner');
        $this->get('/owner')->assertOk()->assertSee('Pak Hendra');
        $this->get('/login')->assertRedirect('/owner');
        $this->get($orderUrl)->assertRedirect('/owner');
    }

    public function test_buyer_cannot_open_another_users_payment_proof_through_own_order(): void
    {
        Storage::fake('local');
        $this->loginAsBuyer();
        $victimOrder = $this->placeOrder([[$this->variantOf('Semen', 'Gresik'), 1]], 'victim');
        $this->post('/pesanan/'.$victimOrder->order_number.'/bayar', [
            'sender_name' => 'Rina Kusuma',
            'proof' => UploadedFile::fake()->image('bukti.jpg'),
        ]);
        $victimPayment = Payment::sole();
        $this->post('/logout');

        $this->post('/register', [
            'name' => 'Budi Pembeli',
            'email' => 'budi@contoh.example',
            'phone' => '081299998888',
            'password' => 'Rahasia#1',
            'password_confirmation' => 'Rahasia#1',
        ]);
        $ownOrder = $this->placeOrder([[$this->variantOf('Semen', 'Gresik'), 1]], 'attacker');

        $this->get('/pesanan/'.$ownOrder->order_number.'/bukti/'.$victimPayment->id)->assertNotFound();
    }

    public function test_login_ignores_offsite_referer_as_return_address(): void
    {
        $this->withHeader('Referer', 'https://jahat.example/tiru-toko')
            ->post('/keranjang', ['variant_id' => 1, 'quantity' => 1])
            ->assertRedirect('/login');

        $this->post('/login', ['email' => 'user@mail.com', 'password' => 'user-test-123'])->assertRedirect('/produk');
    }

    public function test_expired_form_token_returns_to_previous_page_and_stays_on_site(): void
    {
        $this->app['env'] = 'local';
        $this->get('/produk/semen');

        $this->withHeader('Referer', 'https://jahat.example/tiru-toko')
            ->post('/login', ['_token' => 'salah', 'email' => 'user@mail.com', 'password' => 'user-test-123'])
            ->assertRedirect('/produk/semen')
            ->assertSessionHas('error', 'Sesi berakhir. Coba lagi.');
        $this->assertGuest();

        $this->postJson('/keranjang', ['_token' => 'salah'])
            ->assertStatus(419)
            ->assertJson(['message' => 'Sesi berakhir. Coba lagi.']);
    }

    public function test_login_lock_survives_spoofed_forwarded_ip(): void
    {
        foreach (range(1, 10) as $attempt) {
            $this->withHeader('X-Forwarded-For', "10.0.0.{$attempt}")
                ->post('/login', ['email' => 'user@mail.com', 'password' => 'salah']);
        }

        $this->withHeader('X-Forwarded-For', '10.0.0.99')
            ->post('/login', ['email' => 'user@mail.com', 'password' => 'user-test-123'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_checkout_rejects_malformed_address_id_and_speaks_indonesian(): void
    {
        $this->loginAsBuyer();
        $this->post('/keranjang', ['variant_id' => $this->variantOf('Semen', 'Gresik')->id, 'quantity' => 1]);

        $this->post('/checkout', [
            'fulfillment_method' => 'delivery',
            'saved_address_id' => '1 or 1=1',
            'idempotency_key' => 'malformed',
        ])->assertSessionHasErrors(['saved_address_id' => 'Alamat tidak ditemukan. Pilih alamat lain.']);
        $this->assertSame(0, Order::count());

        $this->post('/keranjang', ['variant_id' => 'abc', 'quantity' => 1])
            ->assertSessionHasErrors(['variant_id' => 'Varian harus bilangan bulat.']);
    }

    public function test_failed_payment_save_removes_uploaded_proof(): void
    {
        Storage::fake('local');
        $this->loginAsBuyer();
        $order = $this->placeOrder([[$this->variantOf('Semen', 'Gresik'), 1]]);
        $this->mock(OrderStatusService::class)
            ->shouldReceive('withLockedOrder')
            ->andThrow(new RuntimeException('Koneksi database putus.'));

        $this->post('/pesanan/'.$order->order_number.'/bayar', [
            'sender_name' => 'Rina Kusuma',
            'proof' => UploadedFile::fake()->image('bukti.jpg'),
        ])->assertStatus(500);

        $this->assertSame([], Storage::disk('local')->allFiles('payment_proofs'));
        $this->assertSame(0, Payment::count());
    }

    public function test_status_changes_follow_fulfillment_method(): void
    {
        $this->loginAsBuyer();
        $pickup = $this->placeOrder([[$this->variantOf('Semen', 'Gresik'), 1]], 'order-pickup');
        $this->advanceOrder($pickup, OrderStatus::AwaitingConfirmation, OrderStatus::Processing);

        $this->expectException(RuntimeException::class);
        $this->advanceOrder($pickup, OrderStatus::Shipped);
    }

    public function test_login_rejects_wrong_password_and_inactive_account(): void
    {
        $this->post('/login', ['email' => 'user@mail.com', 'password' => 'salah'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();

        User::where('email', 'user@mail.com')->update(['is_active' => false]);

        $this->post('/login', ['email' => 'user@mail.com', 'password' => 'user-test-123'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_login_locks_after_too_many_failures_and_guest_pages_redirect_members(): void
    {
        foreach (range(1, 10) as $attempt) {
            $this->post('/login', ['email' => 'user@mail.com', 'password' => 'salah']);
        }

        $this->post('/login', ['email' => 'user@mail.com', 'password' => 'user-test-123'])->assertSessionHasErrors('email');
        $this->assertStringStartsWith('Terlalu banyak percobaan masuk.', session('errors')->first('email'));
        $this->assertGuest();

        RateLimiter::clear('login:127.0.0.1');
        $this->loginAsBuyer();
        $this->get('/login')->assertRedirect('/produk');
        $this->get('/register')->assertRedirect('/produk');
    }

    public function test_phone_number_rule_rejects_letters(): void
    {
        $this->post('/register', [
            'name' => 'Sari',
            'email' => 'sari@contoh.example',
            'phone' => 'nomor-saya',
            'password' => 'Rahasia#1',
            'password_confirmation' => 'Rahasia#1',
        ])->assertSessionHasErrors(['phone' => 'Nomor HP belum benar. Contoh: 0812 3456 7890.']);
    }

    public function test_register_requires_strong_password_and_unique_email(): void
    {
        $this->post('/register', [
            'name' => 'Sari',
            'email' => 'sari@contoh.example',
            'phone' => '081277776666',
            'password' => 'lemah123',
            'password_confirmation' => 'lemah123',
        ])->assertSessionHasErrors('password');

        $this->post('/register', [
            'name' => 'Rina Lain',
            'email' => 'USER@mail.com',
            'phone' => '081277776666',
            'password' => 'Rahasia#1',
            'password_confirmation' => 'Rahasia#1',
        ])->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    private function loginAsBuyer(): void
    {
        $this->post('/login', ['email' => 'user@mail.com', 'password' => 'user-test-123'])->assertRedirect();
    }

    private function placeOrder(array $lines, string $idempotencyKey = 'order-1'): Order
    {
        foreach ($lines as [$variant, $quantity]) {
            $this->post('/keranjang', ['variant_id' => $variant->id, 'quantity' => $quantity])->assertSessionHas('success');
        }

        $this->post('/checkout', [
            'fulfillment_method' => 'pickup',
            'pickup_name' => 'Rina Kusuma',
            'pickup_phone' => '0813-8821-4402',
            'pickup_date' => array_key_first(app(FulfillmentService::class)->pickupDates()),
            'idempotency_key' => $idempotencyKey,
        ])->assertRedirect();

        return Order::latest('id')->firstOrFail();
    }

    private function advanceOrder(Order $order, OrderStatus ...$statuses): void
    {
        $statusService = app(OrderStatusService::class);
        $ownerId = User::where('role', 'owner')->value('id');

        foreach ($statuses as $status) {
            $statusService->withLockedOrder($order->id, fn (Order $locked) => $statusService->transition($locked, $status, $ownerId));
        }
    }

    private function stockOf(ProductVariant $variant): int
    {
        return ProductVariant::withStock()->findOrFail($variant->id)->availableStock();
    }

    private function variantOf(string $product, string $brand): ProductVariant
    {
        return ProductVariant::whereRelation('product', 'name', $product)
            ->whereRelation('brand', 'name', $brand)
            ->sole();
    }
}
