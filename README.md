# Backend-IstanaJaya — Dokumentasi API, Database, & Panduan Setup

## 1. Deskripsi Singkat Proyek & Tautan Model ML

**Backend-IstanaJaya** adalah Backend REST API berbasis **Laravel 13 + Sanctum** untuk proyek Capstone **Asah 2026 (Tim A26-CS182 — DataForge)**:  
**Digitalisasi Pencatatan dan Pemantauan Stok Barang pada Toko Istana Jaya Elektronik**.

Dokumen ini menjadi acuan utama (*single source of truth*) untuk setup environment & database (**MariaDB/MySQL** maupun **SQLite**), cara menjalankan aplikasi bersama Frontend & AI Service, struktur database (6 tabel utama), aturan bisnis stok, proses seeding (`UserSeeder`, `CategorySeeder`, `ProductSeeder`), serta spesifikasi lengkap **29 endpoint REST API**.

### Tech Stack & Prasyarat
- **PHP:** `^8.3` (disarankan PHP 8.3 / 8.4 dengan ekstensi `pdo_mysql`, `pdo_sqlite`, `mbstring`, `openssl`, `tokenizer`, `xml`)
- **Framework:** Laravel 13 + Laravel Sanctum `^4.0` (API-Only / Decoupled, prefix `/api/v1/...`)
- **Database:** MariaDB / MySQL (`utf8mb4` / `utf8mb4_unicode_ci`) — *disarankan untuk integrasi & production*, atau SQLite untuk pengujian cepat lokal
- **Integrasi Eksternal:**
  - Frontend React + Vite (`Istana_Jaya_Inventory_Frontend_React`, port `5173`)
  - Unified AI Service FastAPI (`IstanaJaya_AI_Integration`, port `8001` — Klasifikasi ML 7 Kategori, Deskripsi Gemini, & Ekstraksi Struk/Faktur Gemini Vision)
- **Sumber Dataset Awal:** `database/data/inventaris_clean.csv` dari tim Data Science (**158 produk unik, 7 kategori**)

### Tautan Model ML (Digunakan via Layanan AI)
Backend ini terhubung ke layanan AI [`IstanaJaya-AI-Integration`](https://github.com/DataForge-Asah/IstanaJaya-AI-Integration) melalui `AI_SERVICE_URL` (default `http://127.0.0.1:8001`):
- **Tautan Unduh Model ML 7 Kategori (`joblib`):**  
  `https://github.com/DataForge-Asah/IstanaJaya-AI-Integration/raw/main/model_kategori_barang.joblib`
- **Halaman Model & Dokumentasi Cara Load:**  
  [`DataForge-Asah/IstanaJaya-AI-Integration`](https://github.com/DataForge-Asah/IstanaJaya-AI-Integration/blob/main/README.md) (`joblib.load("model_kategori_barang.joblib")` dengan `from preprocessing import bersihkan_teks`).

---

## 2. Batasan Cakupan & Privasi Data (WAJIB DIPATUHI)

Sesuai kesepakatan wawancara dengan PIC UMKM (Bapak M. Nauval Rianda), skema database **DILARANG** menyimpan:
- Harga beli / harga modal barang dan nominal keuntungan.
- Data transaksi penjualan / kasir, retur, garansi, atau laporan keuangan.
- Data pribadi pelanggan maupun data pemasok (*supplier*).

Database hanya berfokus pada **katalog inventaris, pencarian stok instan, pembaruan stok, sinkronisasi Excel, riwayat pergerakan stok (`IN`/`OUT`/`OPNAME`), autentikasi akun toko, dan log layanan AI**.

---

## 3. Klasifikasi Tabel & ERD

Database terdiri dari **5 tabel utama** (3 Tabel Master dan 2 Tabel Transaksi/Log) ditambah tabel sistem Laravel (`migrations`, `personal_access_tokens`, `sessions`, `cache`, `jobs`):

| Jenis Tabel | Nama Tabel | Status | Peran Utama |
| :--- | :--- | :--- | :--- |
| **Master** | `categories` | Wajib (MVP) | Master 7 kode & nama kategori barang hasil finalisasi tim DS. |
| **Master** | `products` | Wajib (MVP) | Data induk katalog stok barang (mapping dari `inventaris_clean.csv`). |
| **Master** | `users` | Wajib (Login Owner) | Akun `owner` & `staff` (memperluas tabel `users` bawaan Laravel + token Sanctum). |
| **Transaksi / Log** | `stock_logs` | Wajib (MVP) | Audit trail setiap perubahan stok (`IN`, `OUT`, `OPNAME`). |
| **Transaksi / Log** | `ai_logs` | Pendukung (AI) | Riwayat request/response klasifikasi ML & deskripsi Generative AI. |

### Entity Relationship Diagram (Mermaid)

```mermaid
erDiagram
    categories ||--o{ products : "category_id (RESTRICT)"
    products ||--o{ stock_logs : "product_id (CASCADE)"
    products |o--o{ ai_logs : "product_id (SET NULL)"
    users |o--o{ stock_logs : "user_id (SET NULL)"

    categories {
        bigint id PK
        varchar code UK "VARCHAR 10 NOT NULL"
        varchar name UK "VARCHAR 100 NOT NULL"
        timestamp created_at
        timestamp updated_at
    }

    users {
        bigint id PK
        varchar name "VARCHAR 255 NOT NULL"
        varchar username UK "VARCHAR 50 NULLABLE"
        varchar email UK "VARCHAR 255 NOT NULL"
        varchar password "VARCHAR 255 NOT NULL"
        enum role "owner | staff DEFAULT staff"
        boolean is_active "DEFAULT true"
        timestamp created_at
        timestamp updated_at
    }

    products {
        bigint id PK
        char kode_barang UK "CHAR 8 NOT NULL - cth 00001415"
        varchar nama_barang "VARCHAR 150 NOT NULL INDEX"
        bigint category_id FK "NOT NULL -> categories.id"
        varchar dept "VARCHAR 10 NULL INDEX - BB, BR, LP, AL, PKJ"
        varchar barcode UK "VARCHAR 30 NULL"
        int harga "UNSIGNED NOT NULL DEFAULT 0"
        int qty "UNSIGNED NOT NULL DEFAULT 0 INDEX"
        int qty_asli "SIGNED NULL - arsip kasir"
        boolean needs_stock_check "DEFAULT false INDEX"
        varchar satuan "VARCHAR 30 NOT NULL DEFAULT pcs"
        int min_stock "UNSIGNED NOT NULL DEFAULT 5"
        varchar lokasi_rak "VARCHAR 50 NULL"
        text deskripsi "NULL - manual atau Gen AI"
        boolean is_active "DEFAULT true"
        timestamp created_at
        timestamp updated_at
    }

    stock_logs {
        bigint id PK
        bigint product_id FK "NOT NULL -> products.id"
        bigint user_id FK "NULL -> users.id"
        enum change_type "IN | OUT | OPNAME"
        int qty_before "SIGNED NOT NULL"
        int qty_change "SIGNED NOT NULL"
        int qty_after "UNSIGNED NOT NULL"
        text note "NULL"
        timestamp created_at
        timestamp updated_at
    }

    ai_logs {
        bigint id PK
        bigint product_id FK "NULL -> products.id"
        enum ai_type "CLASSIFICATION | GEN_AI_DESCRIPTION"
        text input_text "NOT NULL"
        text output_result "NOT NULL"
        decimal confidence_score "DECIMAL 5,4 NULL"
        varchar model_name "VARCHAR 100 NULL"
        timestamp created_at
        timestamp updated_at
    }
```

---

## 4. Spesifikasi Detail Migrasi (Laravel Blueprint — MariaDB/MySQL)

> **Catatan Migrasi:**
> 1. Laravel 13 sudah memiliki migrasi bawaan `0001_01_01_000000_create_users_table.php`. Kolom `username`, `role`, dan `is_active` ditambahkan lewat migrasi `ALTER TABLE` (`2026_11_25_090002_add_role_fields_to_users_table.php`).
> 2. Semua Primary Key menggunakan `$table->id()` (`BIGINT UNSIGNED AUTO_INCREMENT`), sehingga Foreign Key wajib menggunakan `$table->foreignId(...)`.
> 3. Urutan migrasi sudah tersusun aman: `categories` → `users` (alter) → `products` → `stock_logs` → `ai_logs`.

### 4.1. Tabel `categories`
| Kolom | Laravel Blueprint | Constraint & Keterangan |
| :--- | :--- | :--- |
| `id` | `$table->id()` | Primary Key |
| `code` | `$table->string('code', 10)->unique()` | Kode kategori: `BL`, `CA`, `KS`, `KA`, `MT`, `PP`, `LM` |
| `name` | `$table->string('name', 100)->unique()` | Nama tampilan UI |
| `timestamps` | `$table->timestamps()` | `created_at`, `updated_at` |

### 4.2. Alter Tabel `users`
| Kolom | Laravel Blueprint | Constraint & Keterangan |
| :--- | :--- | :--- |
| `username` | `$table->string('username', 50)->nullable()->unique()->after('name')` | Username login pemilik/staf |
| `role` | `$table->enum('role', ['owner', 'staff'])->default('staff')->after('password')` | Hak akses (`owner` untuk akses penuh dashboard & impor Excel) |
| `is_active` | `$table->boolean('is_active')->default(true)->after('role')` | Status aktif akun |

### 4.3. Tabel `products`
| Kolom | Laravel Blueprint | Constraint & Keterangan |
| :--- | :--- | :--- |
| `id` | `$table->id()` | Primary Key |
| `kode_barang` | `$table->char('kode_barang', 8)->unique()` | Teks 8 digit dari `inventaris_clean.csv` (cth: `'00001415'`) |
| `nama_barang` | `$table->string('nama_barang', 150)->index()` | Nama barang (di-index untuk pencarian cepat) |
| `category_id` | `$table->foreignId('category_id')->constrained('categories')->cascadeOnUpdate()->restrictOnDelete()` | Relasi wajib ke `categories.id` |
| `dept` | `$table->string('dept', 10)->nullable()->index()` | Kode departemen kasir (`BB`, `BR`, `LP`, `AL`, `PKJ`); 2 baris `NULL` |
| `barcode` | `$table->string('barcode', 30)->nullable()->unique()` | Barcode kasir/EAN-13; banyak `NULL` diizinkan pada kolom `UNIQUE` |
| `harga` | `$table->unsignedInteger('harga')->default(0)` | Harga jual (Rp) bilangan bulat tanpa titik ribuan |
| `qty` | `$table->unsignedInteger('qty')->default(0)->index()` | Stok aktif di aplikasi (`>= 0`); awal diisi dari `qty_bersih` |
| `qty_asli` | `$table->integer('qty_asli')->nullable()` | Signed integer; arsip stok asli kasir (boleh negatif atau `NULL`) |
| `needs_stock_check` | `$table->boolean('needs_stock_check')->default(false)->index()` | `true` jika `qty_asli < 0` untuk badge **"Perlu Dicek"** di UI |
| `satuan` | `$table->string('satuan', 30)->default('pcs')` | Satuan barang (`pcs`, `kaleng`, `batang`, `buah`, `meter`, dll.) |
| `min_stock` | `$table->unsignedInteger('min_stock')->default(5)` | Ambang batas peringatan stok menipis (`qty <= min_stock`) |
| `lokasi_rak` | `$table->string('lokasi_rak', 50)->nullable()` | Lokasi fisik rak/gudang di toko |
| `deskripsi` | `$table->text('deskripsi')->nullable()` | Keterangan manual atau hasil Generative AI |
| `is_active` | `$table->boolean('is_active')->default(true)` | Soft delete barang yang tidak lagi dijual |
| `timestamps` | `$table->timestamps()` | `created_at`, `updated_at` |

### 4.4. Tabel `stock_logs`
| Kolom | Laravel Blueprint | Constraint & Keterangan |
| :--- | :--- | :--- |
| `id` | `$table->id()` | Primary Key |
| `product_id` | `$table->foreignId('product_id')->constrained('products')->cascadeOnDelete()` | Relasi ke `products.id` |
| `user_id` | `$table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete()` | Otomatis terisi jika request memakai Bearer Token Sanctum |
| `change_type` | `$table->enum('change_type', ['IN', 'OUT', 'OPNAME'])` | Jenis transaksi stok |
| `qty_before` | `$table->integer('qty_before')` | Jumlah stok sebelum perubahan |
| `qty_change` | `$table->integer('qty_change')` | Selisih perubahan (positif/negatif) |
| `qty_after` | `$table->unsignedInteger('qty_after')` | Jumlah stok setelah perubahan (`>= 0`) |
| `note` | `$table->text('note')->nullable()` | Catatan barang masuk/keluar/opname/sinkronisasi Excel |
| `timestamps` | `$table->timestamps()` | Composite index pada `['product_id', 'created_at']` |

### 4.5. Tabel `ai_logs`
| Kolom | Laravel Blueprint | Constraint & Keterangan |
| :--- | :--- | :--- |
| `id` | `$table->id()` | Primary Key |
| `product_id` | `$table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete()` | Relasi opsional (boleh `NULL` saat prediksi sebelum produk disimpan) |
| `ai_type` | `$table->enum('ai_type', ['CLASSIFICATION', 'GEN_AI_DESCRIPTION'])` | Jenis layanan AI yang dipanggil |
| `input_text` | `$table->text('input_text')` | Nama barang atau input prompt |
| `output_result` | `$table->text('output_result')` | Prediksi kategori atau teks deskripsi hasil AI |
| `confidence_score` | `$table->decimal('confidence_score', 5, 4)->nullable()` | Skor kepercayaan model ML (misal `0.9450`) |
| `model_name` | `$table->string('model_name', 100)->nullable()` | Nama model ML atau model Gemini yang digunakan |
| `timestamps` | `$table->timestamps()` | `created_at`, `updated_at` |

---

## 5. Relasi Eloquent & Aturan Bisnis Inti

### Relasi Model
- `Category`: `hasMany(Product::class)`
- `Product`: `belongsTo(Category::class)`, `hasMany(StockLog::class)`, `hasMany(AiLog::class)`
- `StockLog`: `belongsTo(Product::class)`, `belongsTo(User::class)`
- `AiLog`: `belongsTo(Product::class)`
- `User`: `hasMany(StockLog::class)`

### Aturan Bisnis Stok
1. Setiap perubahan stok wajib dibungkus `DB::transaction()` dengan `lockForUpdate()` pada baris `products`.
2. **`IN`**: `qty_after = qty_before + amount`, `qty_change = +amount`.
3. **`OUT`**: Ditolak dengan **HTTP `422`** jika `amount > qty_before` (stok tidak boleh negatif).
4. **`OPNAME`**: `qty_after = amount`, `qty_change = qty_after - qty_before`, dan otomatis set `products.needs_stock_check = false`.
5. **Sinkronisasi Excel (`POST /api/v1/products/import`)**: Khusus akun `owner` aktif (`auth:sanctum`). Produk baru dengan `qty > 0` mencatat `stock_logs` tipe `IN`; produk lama yang berubah stoknya mencatat `stock_logs` tipe `OPNAME`.
6. **Status Stok (Computed di `ProductResource`):**
   - `HABIS` jika `qty == 0`
   - `MENIPIS` jika `qty > 0 && qty <= min_stock`
   - `AMAN` jika `qty > min_stock`

---

## 6. Spesifikasi Seeding Data Awal (`DatabaseSeeder`)

`DatabaseSeeder` menjalankan tiga seeder secara berurutan (semuanya *idempotent* dengan `updateOrCreate`):

### 6.1. Akun Pemilik Default (`UserSeeder`)
Dipakai untuk login ke dashboard Frontend dan mengakses endpoint terproteksi seperti sinkronisasi Excel:

| Field | Nilai Default |
| :--- | :--- |
| `name` | `Pemilik Toko` |
| `username` | `owner` |
| `email` | `owner@istanajaya.com` |
| `password` | `owner123` *(otomatis di-hash lewat cast `password => hashed`)* |
| `role` | `owner` |
| `is_active` | `true` |

> **Penting untuk Production:** Segera ubah password akun `owner` sebelum aplikasi dipublikasikan ke internet.

### 6.2. Master 7 Kategori (`CategorySeeder`)
> Kode `ATG` dari kasir lama sudah digabung ke `MT` (**Meteran**) oleh tim DS. Kategori `LM` (**Lem**, 1 baris asli) tetap disimpan di database inventaris.

| `code` | `name` |
| :--- | :--- |
| `BL` | Bola Lampu |
| `CA` | Cat |
| `KS` | Kuas |
| `KA` | Kran Air |
| `MT` | Meteran |
| `PP` | Pipa |
| `LM` | Lem |

### 6.3. Data Awal 158 Produk (`ProductSeeder`)
Membaca `database/data/inventaris_clean.csv` dan memetakan kolomnya sebagai berikut:

| Kolom CSV (`inventaris_clean.csv`) | Kolom Tabel `products` | Aturan Transformasi |
| :--- | :--- | :--- |
| `kode` | `kode_barang` | Disimpan sebagai string 8 digit (`str_pad(..., 8, '0', STR_PAD_LEFT)`). |
| `nama_barang` | `nama_barang` | Trim & rapikan spasi; pertahankan tanda kutip inci (`"`) dengan `fgetcsv`. |
| `kategori` | `category_id` | Cocokkan case-insensitive dengan `categories.name`. |
| `dept` | `dept` | Kosong (`""`) dikonversi menjadi `null`. |
| `barcode` | `barcode` | Kosong (`""`) dikonversi menjadi `null`. |
| `harga` | `harga` | Integer non-negatif. |
| `qty_bersih` | `qty` | Integer non-negatif (stok awal di aplikasi). |
| `qty_asli` | `qty_asli` | Signed integer; kosong (`""`) dikonversi menjadi `null`. |
| *(diturunkan dari `qty_asli`)* | `needs_stock_check` | `true` jika `qty_asli !== null && qty_asli < 0` (47 produk), selain itu `false`. |

---

## 7. Panduan Setup Database & Cara Menjalankan

### 7.1. Instalasi Awal
```bash
cd Backend-IstanaJaya

# 1. Install dependensi PHP
composer install

# 2. Salin file konfigurasi lingkungan
cp .env.example .env

# 3. Generate application key
php artisan key:generate
```

---

### 7.2. Setup Database — Pilih Salah Satu

#### Opsi A: MariaDB / MySQL *(Disarankan untuk Integrasi & Production)*

1. **Pastikan server MariaDB atau MySQL sudah berjalan** di komputermu (Homebrew / XAMPP / Laragon / DBngin):
   ```bash
   # Cek versi & engine (MariaDB vs Oracle MySQL)
   mysql --version

   # Jika memakai Homebrew di macOS:
   brew services list
   ```
2. **Buat database kosong `istana_jaya_db`** lewat terminal `mysql`, TablePlus, DBeaver, atau phpMyAdmin:
   ```sql
   CREATE DATABASE IF NOT EXISTS istana_jaya_db
     CHARACTER SET utf8mb4
     COLLATE utf8mb4_unicode_ci;
   ```
3. **Atur konfigurasi `.env` di `Backend-IstanaJaya/.env`:**
   ```env
   APP_NAME="Istana Jaya Inventory API"
   APP_ENV=production
   APP_DEBUG=false
   APP_URL=http://127.0.0.1:8000

   # Masa berlaku token Sanctum (menit; default 1440 = 24 jam)
   SANCTUM_EXPIRATION=1440

   # Gunakan 'mariadb' jika server database adalah MariaDB,
   # atau 'mysql' jika server database adalah Oracle MySQL 8+.
   DB_CONNECTION=mariadb
   DB_HOST=127.0.0.1
   DB_PORT=3306
   DB_DATABASE=istana_jaya_db
   DB_USERNAME=root
   DB_PASSWORD=

   # Integrasi Unified AI Service (FastAPI)
   AI_SERVICE_URL=http://127.0.0.1:8001
   AI_SERVICE_TIMEOUT=120
   ```
   > **Catatan Penting:**
   > - Selalu pastikan `APP_DEBUG=false` dan `APP_ENV=production` pada lingkungan produksi (gunakan `APP_DEBUG=true` hanya di pengembangan lokal).
   > - Gunakan `DB_HOST=127.0.0.1` (bukan `localhost`) agar tidak terkena error UNIX socket di macOS.
   > - Sesuaikan `DB_PORT` jika database lokalmu berjalan di port selain `3306` (misal `3308` pada beberapa setup MAMP/XAMPP/Docker).
   > - Jika muncul error `Table 'performance_schema.session_status' doesn't exist` saat menjalankan `php artisan db:show`, berarti servermu adalah **MariaDB** — pastikan `DB_CONNECTION=mariadb`.

#### Opsi B: SQLite *(Opsional — Khusus Testing Cepat Lokal Tanpa Server DB)*

1. Buat file SQLite kosong (jika belum ada):
   ```bash
   touch database/database.sqlite
   ```
2. Atur `.env`:
   ```env
   DB_CONNECTION=sqlite
   # DB_HOST=127.0.0.1
   # DB_PORT=3306
   # DB_DATABASE=istana_jaya_db
   # DB_USERNAME=root
   # DB_PASSWORD=

   AI_SERVICE_URL=http://127.0.0.1:8001
   AI_SERVICE_TIMEOUT=120
   ```
   > **Catatan:** Jangan gunakan SQLite untuk deployment cloud (*ephemeral filesystem*) karena file `.sqlite` dapat ter-reset saat redeploy.

---

### 7.3. Migrasi, Seeding, & Verifikasi Database

Setiap kali kamu mengubah `.env`, **selalu bersihkan cache konfigurasi** terlebih dahulu:

```bash
# 1. Bersihkan cache config
php artisan config:clear

# 2. Jalankan seluruh migrasi & seeder (UserSeeder + CategorySeeder + ProductSeeder)
php artisan migrate:fresh --seed

# 3. Verifikasi tabel & jumlah data
php artisan migrate:status
php artisan db:table users
php artisan db:table categories
php artisan db:table products
```

Hasil yang diharapkan setelah seeding:
- `users`: **1** akun (`owner`)
- `categories`: **7** kategori
- `products`: **158** produk

*(Jika hanya ingin menambah/memperbarui user tanpa mereset database, jalankan `php artisan db:seed --class=UserSeeder`.)*

---

### 7.4. Cara Menjalankan Server

#### Menjalankan Backend Saja
```bash
cd Backend-IstanaJaya
php artisan serve --host=127.0.0.1 --port=8000
```

Verifikasi API aktif di terminal baru:
```bash
curl http://127.0.0.1:8000/api/v1/health
```
Output yang diharapkan:
```json
{"status":"ok","app":"Istana Jaya Inventory API","timestamp":"..."}
```

#### Menjalankan Lengkap 3 Layanan (Backend + AI Service + Frontend)
Buka **3 terminal terpisah**:

1. **Terminal 1 — Backend Laravel (`http://127.0.0.1:8000`):**
   ```bash
   cd Backend-IstanaJaya
   php artisan serve --host=127.0.0.1 --port=8000
   ```
2. **Terminal 2 — Unified AI Service FastAPI (`http://127.0.0.1:8001`):**
   ```bash
   cd IstanaJaya_AI_Integration
   source .venv/bin/activate
   uvicorn app:app --host 127.0.0.1 --port 8001 --reload
   ```
3. **Terminal 3 — Frontend React + Vite (`http://localhost:5173`):**
   ```bash
   cd Istana_Jaya_Inventory_Frontend_React
   npm run dev
   ```

Lalu buka `http://localhost:5173` di browser dan login dengan akun default dari `UserSeeder`:
- **Username:** `owner` (atau `owner@istanajaya.com`)
- **Password:** `owner123`

#### Troubleshooting Cepat
- **Frontend muncul `Permintaan API gagal (500)` tanpa log baru di `storage/logs/laravel.log`:** Pastikan server Laravel benar-benar menyala di `127.0.0.1:8000` (Vite proxy mengembalikan HTTP `500` saat port `8000` mati).
- **Baru edit `.env` tapi masih membaca database lama:** Hentikan `php artisan serve` (`Ctrl + C`), jalankan `php artisan config:clear`, lalu jalankan `php artisan serve` kembali.
- **Error `503` saat klik *Bantu dengan AI*:** Pastikan Terminal 2 (`uvicorn` di port `8001`) sudah aktif dan `GEMINI_API_KEY` valid di `IstanaJaya_AI_Integration/.env`.

---

## 8. Spesifikasi REST API (`/api/v1/...` — 29 Routes)

- **Base URL Lokal:** `http://127.0.0.1:8000/api/v1`
- **Format:** JSON (`Accept: application/json`, `Content-Type: application/json`)
- **Autentikasi & Keamanan:** Seluruh endpoint operasional wajib menyertakan `Authorization: Bearer <token>` (`auth:sanctum` + user aktif), kecuali `/health` dan `/auth/login`. Endpoint sensitif (`/products/import`, `/stock/receive`, `/auth/register`) khusus role `owner`. Rate limiting aktif pada `/auth/login`, `/auth/register`, `/ai/*`, dan `/api/v1/*`.

### 8.1. Health & Dashboard
| Method | Endpoint | Keterangan |
| :--- | :--- | :--- |
| `GET` | `/api/v1/health` | Cek status kesehatan API |
| `GET` | `/api/v1/dashboard/summary` | Ringkasan total produk, total qty, distribusi status (`AMAN`/`MENIPIS`/`HABIS`), jumlah `needs_stock_check`, breakdown per kategori, dan 10 riwayat stok terbaru |

### 8.2. Master Kategori (`categories`)
| Method | Endpoint | Keterangan |
| :--- | :--- | :--- |
| `GET` | `/api/v1/categories` | Daftar seluruh kategori (+ `products_count` & `total_qty`). Mendukung `?search=` |
| `POST` | `/api/v1/categories` | Tambah kategori baru (`code`, `name`) |
| `GET` | `/api/v1/categories/{id}` | Detail kategori |
| `PUT/PATCH` | `/api/v1/categories/{id}` | Perbarui kategori |
| `DELETE` | `/api/v1/categories/{id}` | Hapus kategori (HTTP `409` jika masih dipakai produk) |

### 8.3. Katalog, Pencarian, & Sinkronisasi Excel Produk (`products`)
| Method | Endpoint | Auth | Keterangan |
| :--- | :--- | :---: | :--- |
| `GET` | `/api/v1/products` | — | Daftar produk terpaginasi dengan pencarian & filter |
| `GET` | `/api/v1/products/lookup?code=...` | — | Pencarian exact match by `barcode` atau `kode_barang` (barcode scanner) |
| `POST` | `/api/v1/products/import` | Bearer (`owner`) | Sinkronisasi / impor massal dari baris Excel yang sudah diparse Frontend (maks 1000 baris per request) |
| `POST` | `/api/v1/products` | — | Tambah produk baru (auto-pad `kode_barang` 8 digit & catat `stock_logs` `IN` jika `qty > 0`) |
| `GET` | `/api/v1/products/{id}` | — | Detail produk beserta kategori, 20 `stock_logs` terbaru, dan 10 `ai_logs` terbaru |
| `PUT/PATCH` | `/api/v1/products/{id}` | — | Perbarui metadata produk (bukan perubahan stok) |
| `DELETE` | `/api/v1/products/{id}` | — | Soft-deactivate produk (`is_active = false`) |

**Query Parameters `GET /api/v1/products`:**
- `search` — cari di `nama_barang`, `kode_barang`, `barcode`, atau `lokasi_rak`
- `category_id` / `category_code` — filter berdasarkan ID atau kode kategori (`BL`, `CA`, `KS`, `KA`, `MT`, `PP`, `LM`)
- `dept` — filter departemen kasir (`BB`, `BR`, `LP`, `AL`, `PKJ`)
- `status` — filter status stok: `HABIS`, `MENIPIS`, atau `AMAN`
- `needs_stock_check` — `true` atau `false`
- `is_active` — `true` (default), `false`, atau `all`
- `sort_by` — `nama_barang` (default), `kode_barang`, `harga`, `qty`, `updated_at`, `created_at`
- `sort_dir` — `asc` (default) atau `desc`
- `per_page` — jumlah data per halaman (default `15`, maks `100`)

**Contoh Request `POST /api/v1/products`:**
```json
{
  "kode_barang": "00009901",
  "nama_barang": "BOLA LAMPU LED 12W PUTIH",
  "category_id": 1,
  "dept": "LP",
  "barcode": "8990100999001",
  "harga": 28000,
  "qty": 20,
  "satuan": "pcs",
  "min_stock": 5,
  "lokasi_rak": "RAK-A1",
  "deskripsi": "Lampu LED hemat energi 12W cahaya putih."
}
```

**Contoh Request `POST /api/v1/products/import` (Header `Authorization: Bearer <owner-token>`):**
```json
{
  "rows": [
    {
      "kode_barang": "00001415",
      "nama_barang": "BOLA LAMPU STARLUX EXO 5 W",
      "kategori": "Bola Lampu",
      "harga": 15000,
      "qty": 210,
      "satuan": "pcs",
      "dept": "LP",
      "barcode": "8990100658053",
      "min_stock": 5,
      "lokasi_rak": "RAK-A1"
    }
  ]
}
```
Respons: `{ "message": "...", "data": { "created": 0, "updated": 1, "unchanged": 0, "total": 1 } }`.

### 8.4. Pergerakan & Riwayat Stok (`stock_logs`)
| Method | Endpoint | Keterangan |
| :--- | :--- | :--- |
| `POST` | `/api/v1/products/{id}/stock` | Update stok atomik (`DB::transaction` + `lockForUpdate`) |
| `GET` | `/api/v1/products/{id}/stock-logs` | Riwayat pergerakan stok untuk 1 produk (paginated) |
| `GET` | `/api/v1/stock-logs` | Riwayat seluruh stok lintas produk. Filter: `?product_id=`, `?change_type=IN\|OUT\|OPNAME`, `?date_from=YYYY-MM-DD`, `?date_to=YYYY-MM-DD`, `?per_page=` |

**Contoh Request `POST /api/v1/products/{id}/stock`:**
```json
{
  "change_type": "IN",
  "amount": 10,
  "note": "Restok dari gudang belakang"
}
```
> - `IN`: `amount >= 1`, menambah stok.
> - `OUT`: `amount >= 1`, ditolak dengan **HTTP `422`** jika `amount > qty` saat ini.
> - `OPNAME`: `amount >= 0`, menyetel stok sesuai hitungan fisik dan otomatis mengubah `needs_stock_check = false`.

### 8.5. Scan Struk / Faktur & Terima Stok (`receipt_scans`)
| Method | Endpoint | Auth | Keterangan |
| :--- | :--- | :---: | :--- |
| `GET` | `/api/v1/receipts/exists` | Bearer | Cek apakah kombinasi `supplier` + `invoice_number` pernah diproses (via hash SHA-256, tanpa menyimpan PII supplier) |
| `POST` | `/api/v1/stock/receive` | Bearer (`owner`) | Kalkulasi & simpan stok massal dari hasil scan struk (`direction`: `IN` \| `OUT`, `doc_type`: `pembelian_supplier` \| `penjualan`, `force` opsional). Mengembalikan `409 DUPLICATE_RECEIPT` jika faktur ganda |

### 8.6. Integrasi Layanan AI (`ai_logs` — FastAPI)
| Method | Endpoint | Auth | Keterangan |
| :--- | :--- | :---: | :--- |
| `POST` | `/api/v1/ai/classify` | Bearer | Klasifikasi kategori ML via `AI_SERVICE_URL/classify`, mencocokkan dengan `categories`, dan menyimpan log ke `ai_logs` |
| `POST` | `/api/v1/ai/generate-description` | Bearer | Generate deskripsi via `AI_SERVICE_URL/generate-description`, simpan ke `ai_logs`, dan opsional update `products.deskripsi` |
| `POST` | `/api/v1/ai/extract-receipt` | Bearer | Ekstraksi gambar/teks struk/faktur via `AI_SERVICE_URL/extract-receipt` (otomatis deteksi `dalam_toko` → `OUT` atau `luar_toko` → `IN`) |
| `GET` | `/api/v1/ai/logs` | Bearer | Riwayat log AI. Filter: `?product_id=`, `?ai_type=CLASSIFICATION\|GEN_AI_DESCRIPTION`, `?per_page=` |

**Contoh Request `POST /api/v1/ai/classify`:**
```json
{
  "nama_barang": "LAMPU LED PHILIPS 12W",
  "product_id": 1
}
```

**Contoh Request `POST /api/v1/ai/generate-description`:**
```json
{
  "nama_barang": "LAMPU LED PHILIPS 12W",
  "kategori": "Bola Lampu",
  "harga": 35000,
  "satuan": "pcs",
  "product_id": 1,
  "apply_to_product": true
}
```
> Jika service FastAPI sedang tidak aktif atau timeout, API mengembalikan **HTTP `503 Service Unavailable`** dengan pesan JSON yang rapi.

### 8.7. Autentikasi (`users` — Sanctum Bearer Token)
| Method | Endpoint | Auth | Keterangan |
| :--- | :--- | :---: | :--- |
| `POST` | `/api/v1/auth/register` | Bearer (`owner`) | Daftar akun (`name`, `username`, `email`, `password`, `password_confirmation`, `role`: `owner`\|`staff`) |
| `POST` | `/api/v1/auth/login` | Publik | Login dengan `login` (`email` atau `username`) dan `password` → mengembalikan Bearer `token` |
| `GET` | `/api/v1/auth/me` | Bearer | Ambil profil user yang sedang login |
| `PUT` | `/api/v1/auth/profile` | Bearer | Update profil (`name`, `username`, `email`) dan ganti password (otomatis revoke semua token saat password diganti) |
| `POST` | `/api/v1/auth/logout` | Bearer | Revoke token aktif (atau semua token jika `?all=1`) |
| `POST` | `/api/v1/auth/logout-all` | Bearer | Revoke seluruh token aktif milik user |

---

## 9. Integrasi Frontend (React + Vite & CORS)

Pada development lokal, Frontend React (`Istana_Jaya_Inventory_Frontend_React`) meneruskan request `/api/*` melalui Vite proxy ke Laravel:

```env
# Istana_Jaya_Inventory_Frontend_React/.env
VITE_USE_MOCK_DATA=false
VITE_API_BASE_URL=/api/v1
VITE_BACKEND_PROXY_TARGET=http://127.0.0.1:8000
```

Konfigurasi CORS tersedia di `config/cors.php` (saat ini mengizinkan `http://localhost:5173`, `http://127.0.0.1:5173`, dan `http://192.168.56.1:5173`). Untuk deployment production, tambahkan domain Frontend production pada `allowed_origins` di `config/cors.php` (atau baca dari environment variable) dan atur `VITE_API_BASE_URL=https://domain-api-anda.com/api/v1` di Frontend.

---

## 10. Pengujian (Automated Testing)

Proyek dilengkapi **23 feature tests (244 assertions)** di `tests/Feature/InventoryApiTest.php` dan `tests/Feature/ReceiptApiTest.php` yang menggunakan SQLite in-memory (`phpunit.xml`) sehingga aman dijalankan tanpa menyentuh database MySQL/MariaDB lokal:

```bash
# Jalankan seluruh test API
php artisan test

# Lihat seluruh daftar 29 route API
php artisan route:list --path=api
```


---

## Deployment Produksi (AWS EC2 + TiDB Cloud)

Backend berjalan 24/7 menggunakan `Dockerfile` (`php:8.4-apache` + `docker/start.sh`) di **AWS EC2** di balik reverse proxy **Caddy HTTPS** (`https://13.211.207.186.sslip.io`), terhubung ke **TiDB Cloud Serverless** (`MYSQL_ATTR_SSL_CA=/etc/ssl/certs/ca-certificates.crt`) dan container **AI Service** (`AI_SERVICE_URL=http://ai:8001`).

### Environment Variables Produksi Utama
- `APP_ENV=production`, `APP_DEBUG=false`, `LOG_CHANNEL=stderr`
- `DB_CONNECTION=mysql`, `DB_PORT=4000`, `MYSQL_ATTR_SSL_CA=/etc/ssl/certs/ca-certificates.crt`
- `CORS_ALLOWED_ORIGINS=https://istana-jaya-inventory.vercel.app`
- `AI_SERVICE_URL=http://ai:8001`, `AI_SERVICE_TIMEOUT=120`
- `RUN_SEED=false` *(set `true` hanya saat inisialisasi database pertama)*
