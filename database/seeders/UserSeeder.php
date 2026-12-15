<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

class UserSeeder extends Seeder
{
    public function run(): void
    {
        $ownerPassword = $this->passwordFor('SEED_OWNER_PASSWORD', 12);
        $buyerPassword = $this->passwordFor('SEED_BUYER_PASSWORD', 8);

        User::forceCreate([
            'name' => 'Pak Hendra',
            'email' => 'admin@mail.com',
            'phone' => '081234567890',
            'password' => $ownerPassword,
            'role' => 'owner',
        ]);

        $buyer = User::forceCreate([
            'name' => 'Rina Kusuma',
            'email' => 'user@mail.com',
            'phone' => '081388214402',
            'password' => $buyerPassword,
            'role' => 'buyer',
        ]);

        $buyer->addresses()->create([
            'label' => 'Rumah',
            'recipient_name' => 'Rina Kusuma',
            'recipient_phone' => '081388214402',
            'street' => 'Jl. Cendana Blok B No. 7, Mekar Jaya, Kec. Sukmajaya, Depok',
            'latitude' => -6.398200,
            'longitude' => 106.842100,
            'postal_code' => '16411',
            'note' => 'Pagar abu-abu, depan taman kecil',
            'is_default' => true,
        ]);
    }

    private function passwordFor(string $key, int $minLength): string
    {
        $password = env($key);

        if (blank($password)) {
            throw new RuntimeException("Isi {$key} di .env dulu, lalu jalankan php artisan migrate:fresh --seed.");
        }

        if (mb_strlen($password) < $minLength) {
            throw new RuntimeException("{$key} di .env minimal {$minLength} karakter. Ganti dengan kata sandi yang lebih panjang, lalu jalankan php artisan migrate:fresh --seed.");
        }

        return $password;
    }
}
