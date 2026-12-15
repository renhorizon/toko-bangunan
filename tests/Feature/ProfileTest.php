<?php

namespace Tests\Feature;

use App\Models\Address;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    private function buyer(): User
    {
        return User::where('email', 'user@mail.com')->firstOrFail();
    }

    private function loginBuyer(): User
    {
        $this->post('/login', ['email' => 'user@mail.com', 'password' => 'user-test-123']);

        return $this->buyer();
    }

    private function addAddress(User $user, string $label, bool $default = false): Address
    {
        return $user->addresses()->create([
            'label' => $label,
            'recipient_name' => 'Penerima '.$label,
            'recipient_phone' => '081200000000',
            'street' => 'Jl. '.$label.' No. 1, Depok',
            'latitude' => -6.4,
            'longitude' => 106.84,
            'is_default' => $default,
        ]);
    }

    public function test_guest_is_sent_to_login(): void
    {
        $this->get('/akun/profil')->assertRedirect('/login');
        $this->put('/akun/profil', ['name' => 'X', 'phone' => '0812345678'])->assertRedirect('/login');
    }

    public function test_buyer_sees_profile_and_saved_addresses(): void
    {
        $this->loginBuyer();

        $this->get('/akun/profil')
            ->assertOk()
            ->assertSee('Rina Kusuma')
            ->assertSee('user@mail.com')
            ->assertSee('Rumah')
            ->assertSee('Utama')
            ->assertSee('Jl. Cendana Blok B No. 7', false);
        $this->get('/')->assertSee(route('account.profile.edit'), false);
    }

    public function test_buyer_updates_name_and_phone_but_not_email(): void
    {
        $user = $this->loginBuyer();

        $this->put('/akun/profil', ['name' => '  Rina Ayu  ', 'phone' => '0813 1111 2222', 'email' => 'lain@mail.com'])
            ->assertRedirect('/akun/profil')
            ->assertSessionHas('success');

        $user->refresh();
        $this->assertSame('Rina Ayu', $user->name);
        $this->assertSame('0813 1111 2222', $user->phone);
        $this->assertSame('user@mail.com', $user->email);
    }

    public function test_invalid_profile_input_is_rejected(): void
    {
        $user = $this->loginBuyer();

        $this->from('/akun/profil')
            ->put('/akun/profil', ['name' => 'R', 'phone' => 'abc'])
            ->assertRedirect('/akun/profil')
            ->assertSessionHasErrors(['name', 'phone']);

        $this->assertSame('Rina Kusuma', $user->refresh()->name);
    }

    public function test_make_default_keeps_a_single_default(): void
    {
        $user = $this->loginBuyer();
        $office = $this->addAddress($user, 'Kantor');

        $this->patch("/akun/profil/alamat/{$office->id}/utama")->assertRedirect('/akun/profil');

        $this->assertTrue($office->refresh()->is_default);
        $this->assertSame(1, $user->addresses()->where('is_default', true)->count());
    }

    public function test_deleting_default_address_promotes_the_newest_remaining(): void
    {
        $user = $this->loginBuyer();
        $home = $user->addresses()->where('label', 'Rumah')->firstOrFail();
        $office = $this->addAddress($user, 'Kantor');
        $project = $this->addAddress($user, 'Proyek');

        $this->delete("/akun/profil/alamat/{$home->id}")->assertRedirect('/akun/profil');

        $this->assertDatabaseMissing('addresses', ['id' => $home->id]);
        $this->assertTrue($project->refresh()->is_default);
        $this->assertFalse($office->refresh()->is_default);
    }

    public function test_deleting_last_address_shows_empty_state(): void
    {
        $user = $this->loginBuyer();
        $home = $user->addresses()->firstOrFail();

        $this->delete("/akun/profil/alamat/{$home->id}")->assertRedirect('/akun/profil');

        $this->assertSame(0, $user->addresses()->count());
        $this->get('/akun/profil')->assertOk()->assertSee('Belum ada alamat');
    }

    public function test_buyer_cannot_touch_another_users_address(): void
    {
        $other = User::forceCreate([
            'name' => 'Budi Santoso',
            'email' => 'budi@mail.com',
            'phone' => '081277778888',
            'password' => 'Rahasia#123',
            'role' => 'buyer',
        ]);
        $foreign = $this->addAddress($other, 'Gudang', true);
        $this->loginBuyer();

        $this->patch("/akun/profil/alamat/{$foreign->id}/utama")->assertNotFound();
        $this->delete("/akun/profil/alamat/{$foreign->id}")->assertNotFound();

        $this->assertDatabaseHas('addresses', ['id' => $foreign->id, 'is_default' => true]);
    }

    private function newAddressInput(array $overrides = []): array
    {
        return $overrides + [
            'recipient_name' => 'Rina Kusuma',
            'recipient_phone' => '0813-8821-4402',
            'street' => 'Jl. Proyek Baru No. 3, Beji',
            'latitude' => -6.33176,
            'longitude' => 106.83512,
            'address_label' => 'Proyek Beji',
        ];
    }

    private function fakeGeocoderMatch(float $latitude, float $longitude): void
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

    public function test_profile_page_shows_address_and_password_forms(): void
    {
        $this->loginBuyer();

        $this->get('/akun/profil')
            ->assertOk()
            ->assertSee('Tambah alamat')
            ->assertSee(route('account.profile.addresses.store'), false)
            ->assertSee('Kata sandi sekarang')
            ->assertSee('Ganti kata sandi');
    }

    public function test_buyer_adds_address_from_profile(): void
    {
        $user = $this->loginBuyer();
        $this->fakeGeocoderMatch(-6.33176, 106.83512);

        $this->post('/akun/profil/alamat', $this->newAddressInput())
            ->assertRedirect('/akun/profil')
            ->assertSessionHas('success', 'Alamat disimpan.');

        $address = $user->addresses()->where('label', 'Proyek Beji')->firstOrFail();
        $this->assertFalse($address->is_default);
        $this->assertSame(1, $user->addresses()->where('is_default', true)->count());
    }

    public function test_first_address_from_profile_becomes_default(): void
    {
        $user = $this->loginBuyer();
        $user->addresses()->delete();
        $this->fakeGeocoderMatch(-6.33176, 106.83512);

        $this->post('/akun/profil/alamat', $this->newAddressInput())->assertRedirect('/akun/profil');

        $this->assertTrue($user->addresses()->sole()->is_default);
    }

    public function test_out_of_range_or_unverified_address_is_rejected(): void
    {
        $user = $this->loginBuyer();
        Http::fake([
            'photon.komoot.io/*' => Http::response(null, 500),
            'nominatim.openstreetmap.org/*' => Http::response(null, 500),
        ]);

        $this->from('/akun/profil')
            ->post('/akun/profil/alamat', $this->newAddressInput(['latitude' => -7.25, 'longitude' => 112.75]))
            ->assertRedirect('/akun/profil')
            ->assertSessionHasErrors(['latitude' => 'Titik ini di luar jangkauan kirim. Pilih titik lain.']);

        $this->from('/akun/profil')
            ->post('/akun/profil/alamat', $this->newAddressInput())
            ->assertSessionHasErrors(['latitude' => 'Alamat tidak dapat diverifikasi. Periksa kembali alamat dan titik di peta.']);

        $this->assertSame(1, $user->addresses()->count());
    }

    public function test_address_limit_blocks_new_address(): void
    {
        $user = $this->loginBuyer();
        foreach (range(2, 10) as $number) {
            $this->addAddress($user, 'Alamat '.$number);
        }
        $this->fakeGeocoderMatch(-6.33176, 106.83512);

        $this->from('/akun/profil')
            ->post('/akun/profil/alamat', $this->newAddressInput())
            ->assertSessionHasErrors('latitude');

        $this->assertSame(10, $user->addresses()->count());
        $this->get('/akun/profil')->assertDontSee('Tambah alamat')->assertSee('Batas 10 alamat tercapai');
    }

    public function test_buyer_changes_password_with_current_password(): void
    {
        $user = $this->loginBuyer();

        $this->put('/akun/profil/kata-sandi', [
            'current_password' => 'user-test-123',
            'password' => 'Baru#Sandi1',
            'password_confirmation' => 'Baru#Sandi1',
        ])->assertRedirect('/akun/profil')->assertSessionHas('success', 'Kata sandi diganti.');

        $this->assertTrue(Hash::check('Baru#Sandi1', $user->refresh()->password));
    }

    public function test_password_change_rejects_wrong_current_or_weak_new_password(): void
    {
        $user = $this->loginBuyer();

        $this->from('/akun/profil')->put('/akun/profil/kata-sandi', [
            'current_password' => 'salah',
            'password' => 'Baru#Sandi1',
            'password_confirmation' => 'Baru#Sandi1',
        ])->assertSessionHasErrors(['current_password' => 'Kata sandi sekarang belum cocok.']);

        $this->from('/akun/profil')->put('/akun/profil/kata-sandi', [
            'current_password' => 'user-test-123',
            'password' => 'lemah',
            'password_confirmation' => 'beda',
        ])->assertSessionHasErrors(['password']);

        $this->assertTrue(Hash::check('user-test-123', $user->refresh()->password));
    }

    public function test_owner_is_sent_to_dashboard_from_buyer_pages(): void
    {
        $this->post('/login', ['email' => 'admin@mail.com', 'password' => 'admin-test-123']);

        foreach (['/keranjang', '/checkout', '/akun/pesanan', '/akun/profil'] as $url) {
            $this->get($url)->assertRedirect('/owner');
        }
        $this->post('/keranjang', ['variant_id' => 1, 'quantity' => 1])->assertRedirect('/owner');
        $this->postJson('/keranjang', ['variant_id' => 1, 'quantity' => 1])->assertForbidden();
        $this->assertSame(0, \App\Models\CartItem::count());

        $this->get('/produk/semen')
            ->assertOk()
            ->assertDontSee('Tambah ke keranjang')
            ->assertDontSee('Beli langsung')
            ->assertDontSee('aria-label="Keranjang belanja"', false);
    }
}
