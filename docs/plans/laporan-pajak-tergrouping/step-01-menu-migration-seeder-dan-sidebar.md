# Step 01: Migration Menu, Seeder, Role Akses & Icon Sidebar

- **Plan Utama:** [laporan-pajak-tergrouping.md](../laporan-pajak-tergrouping.md)
- **Prasyarat:** Tidak ada (langkah awal)
- **Status:** `done`

## Tujuan Langkah

Mendaftarkan dua submenu baru di bawah parent menu `REPORT` (`Laporan`) yaitu **Laporan Pajak Pabrik** (`report/factory-tax-report`) dan **Laporan Pajak Vendor** (`report/vendor-tax-report`), menyalin hak akses `role_menu` dari menu input pajak terkait, menyinkronkan seeder menu/role agar aman terhadap re-seeding, serta mendaftarkan icon submenu di sidebar.

## Daftar File yang Disentuh

- `[NEW]` `database/migrations/2026_12_19_113000_add_grouped_tax_report_menus.php`
- `[MODIFY]` `database/seeders/MenuSeeder.php`
- `[MODIFY]` `database/seeders/RoleMenuSeeder.php`
- `[MODIFY]` `resources/views/layouts/sidebar.blade.php`

## Action Checklist & Detail Perubahan

- [x] **Buat migration `database/migrations/2026_12_19_113000_add_grouped_tax_report_menus.php`**:
  - Definisikan 2 menu baru secara idempotent:
    - `REPORT_FACTORY_TAX`: `name = 'Factory Tax Report'`, `nama = 'Laporan Pajak Pabrik'`, `parentCode = 'REPORT'`, `url = 'report/factory-tax-report'`, `sort = 15` (atau `max(sort) + 1` bila sudah lebih besar).
    - `REPORT_VENDOR_TAX`: `name = 'Vendor Tax Report'`, `nama = 'Laporan Pajak Vendor'`, `parentCode = 'REPORT'`, `url = 'report/vendor-tax-report'`, `sort = 16`.
  - Untuk masing-masing menu:
    - Ambil semua `roleCode` yang memiliki `FACTORY_TAX_REPORT` (untuk `REPORT_FACTORY_TAX`) dan `VENDOR_TAX_REPORT` (untuk `REPORT_VENDOR_TAX`) di tabel `role_menu` (`whereNull('deleted_at')`), tambahkan `'SPRADMIN'`, lalu deduplikasi.
    - Insert ke `role_menu` memakai `GenerateCode::generateUniqueCode('TRL', 'role_menu')` bila belum ada.
    - Pastikan setiap `roleCode` tersebut juga memiliki akses ke parent `REPORT` di `role_menu` bila belum ada.
  - Implementasikan `down()` yang menghapus `role_menu` dan `menu` untuk `REPORT_FACTORY_TAX` & `REPORT_VENDOR_TAX` (tanpa menyentuh `FACTORY_TAX_REPORT` / `VENDOR_TAX_REPORT` di bawah `TAX`).

  ```php
  private const MENUS = [
      [
          'code' => 'REPORT_FACTORY_TAX',
          'name' => 'Factory Tax Report',
          'nama' => 'Laporan Pajak Pabrik',
          'url' => 'report/factory-tax-report',
          'source_menu' => 'FACTORY_TAX_REPORT',
          'sort' => 15,
      ],
      [
          'code' => 'REPORT_VENDOR_TAX',
          'name' => 'Vendor Tax Report',
          'nama' => 'Laporan Pajak Vendor',
          'url' => 'report/vendor-tax-report',
          'source_menu' => 'VENDOR_TAX_REPORT',
          'sort' => 16,
      ],
  ];
  ```

- [x] **Perbarui `database/seeders/MenuSeeder.php`**:
  - Tambahkan dua entry di akhir blok `// ── REPORT`:
    ```php
    ['code' => 'REPORT_FACTORY_TAX', 'name' => 'Factory Tax Report', 'nama' => 'Laporan Pajak Pabrik', 'parentCode' => 'REPORT', 'url' => 'report/factory-tax-report', 'sort' => 15],
    ['code' => 'REPORT_VENDOR_TAX', 'name' => 'Vendor Tax Report', 'nama' => 'Laporan Pajak Vendor', 'parentCode' => 'REPORT', 'url' => 'report/vendor-tax-report', 'sort' => 16],
    ```

- [x] **Perbarui `database/seeders/RoleMenuSeeder.php`**:
  - Tambahkan mapping di array `$followers` (bagian `3b. Menu turunan`):
    ```php
    'REPORT_FACTORY_TAX' => 'FACTORY_TAX_REPORT',
    'REPORT_VENDOR_TAX' => 'VENDOR_TAX_REPORT',
    ```
  - Pastikan urutan evaluasi `$followers` menaruh dua baris tersebut **setelah** `'FACTORY_TAX_REPORT' => 'RECEIVABLE_AGING'` dan `'VENDOR_TAX_REPORT' => 'VENDOR_PAY_LIST'` agar role yang menerima `FACTORY_TAX_REPORT` / `VENDOR_TAX_REPORT` lewat `$followers` ikut mewarisi `REPORT_FACTORY_TAX` / `REPORT_VENDOR_TAX`.

- [x] **Perbarui `resources/views/layouts/sidebar.blade.php`**:
  - Tambahkan mapping icon di array `$childIcons` pada seksi `// Report`:
    ```php
    'report/factory-tax-report' => 'mdi-file-document-multiple-outline',
    'report/vendor-tax-report' => 'mdi-file-document-check-outline',
    ```

## Kriteria Selesai & Verifikasi Langkah

- Jalankan `php -l database/migrations/2026_12_19_113000_add_grouped_tax_report_menus.php database/seeders/MenuSeeder.php database/seeders/RoleMenuSeeder.php`.
- Jalankan `php artisan migrate` dan verifikasi lewat query/tinker:
  - Kedua menu terdaftar di `menu` dengan `parentCode = 'REPORT'`.
  - Kedua menu lama (`FACTORY_TAX_REPORT`, `VENDOR_TAX_REPORT`) tetap utuh di bawah `TAX`.
  - Seluruh role yang memiliki `FACTORY_TAX_REPORT` kini memiliki `REPORT_FACTORY_TAX` + parent `REPORT`; hal yang sama untuk `VENDOR_TAX_REPORT` → `REPORT_VENDOR_TAX`.
