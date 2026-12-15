# TB Sumber Jaya

Toko bahan bangunan online berbasis Laravel 13.

## Prasyarat

| Tool | Versi |
| --- | --- |
| PHP | 8.4 |
| MariaDB atau MySQL | MariaDB 10.11+ atau MySQL 9 |
| Composer | 2.x |
| Node.js | 20.19 atau 22.12+ |
| Git | versi apa saja |

Ekstensi PHP yang harus aktif: `pdo_mysql`, `gd`, `fileinfo`, `mbstring`, `openssl`, `curl`, `zip`.

Cek versinya:

```bash
php -v
composer --version
node -v
mysql --version
```

## Langkah setup

1. Clone repository.

   ```bash
   git clone https://github.com/kukanggg89/toko-bangunan.git
   cd toko-bangunan
   ```

2. Install dependencies.

   ```bash
   composer install
   npm ci
   ```

3. Siapkan environment. Salin `.env.example` ke `.env`, lalu buat app key.

   ```bash
   cp .env.example .env
   php artisan key:generate
   ```

   Buka `.env`, lalu isi:

   - `SEED_OWNER_PASSWORD` (minimal 12 karakter) dan `SEED_BUYER_PASSWORD` (minimal 8 karakter), kata sandi akun bawaan. Kalau kata sandinya mengandung `#` atau spasi, apit dengan tanda kutip (`"..."`).
   - `DB_USERNAME` dan `DB_PASSWORD` kalau database kamu tidak memakai `root` tanpa password.
   - `DB_CONNECTION=mysql` kalau memakai MySQL.

4. Buat database, tabel, dan data awal.

   ```bash
   mysql -u root -e "CREATE DATABASE toko_bangunan CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
   php artisan migrate --seed
   php artisan storage:link
   ```

5. Build tampilan, lalu jalankan aplikasi.

   ```bash
   npm run build
   php artisan serve
   ```

Aplikasi bisa dibuka di http://localhost:8000. Masuk pakai akun bawaan dengan kata sandi dari langkah 3:

| Peran | Email |
| --- | --- |
| Pembeli | `user@mail.com` |
| Pemilik toko | `admin@mail.com` |

Langkah 2 sampai 5 juga bisa dijalankan sekaligus dengan `composer run setup`, setelah database dibuat dan `.env` diisi.

## Kalau ada masalah

- **`Isi SEED_OWNER_PASSWORD di .env dulu`**: kata sandi akun bawaan belum diisi. Isi di `.env`, lalu jalankan `php artisan migrate:fresh --seed`.
- **Foto produk tidak muncul**: jalankan `php artisan storage:link`, lalu pastikan `APP_URL` di `.env` sama dengan alamat yang dibuka di browser. Setelah mengubah `.env`, jalankan `php artisan config:clear`.
- **`Column not found` setelah `git pull`**: struktur tabel masih versi lama. Jalankan `php artisan migrate:fresh --seed`. Semua data lokal terhapus dan diganti data awal.
