# Step 03: Feature Test End-to-End & Verifikasi Akhir

- **Plan Utama:** [order-detail-fallback-pph-customer.md](../order-detail-fallback-pph-customer.md)
- **Prasyarat:** [Step 02](./step-02-datatable-search-tooltip-dan-export.md) selesai
- **Status:** `done`

---

## Tujuan Langkah

Memastikan seluruh skenario end-to-end (DataTable Web, global search, Export Excel direct & chunked, Export PDF, serta Laporan Laba & Rugi SQL vs Eloquent) teruji secara otomatis dan bebas regresi.

---

## Daftar File yang Disentuh

- `[MODIFY]` `tests/Feature/OrderDetailReportTest.php`
- `[MODIFY]` `tests/Feature/ProfitLossReportTest.php`
- `[MODIFY]` `tests/Feature/MasterReportSystemFilterExportTest.php`

---

## Action Checklist & Detail Perubahan

- [ ] **1. Selaraskan skema minimal tabel `customer` pada test SQLite:**
  - Tambahkan kolom `$table->decimal('pph', 8, 2)->default(0);` dan `$table->string('pphBaseType', 20)->default('subtotal');` pada `Schema::create('customer', ...)` di:
    - `tests/Feature/OrderDetailReportTest.php`
    - `tests/Feature/ProfitLossReportTest.php`
    - `tests/Feature/MasterReportSystemFilterExportTest.php`

- [ ] **2. Tambahkan feature test di `tests/Feature/OrderDetailReportTest.php`:**
  - Buat skenario order tanpa invoice & tanpa `order_payment` milik customer dengan `pph = 2` (baik `subtotal` maupun `route`):
    - Pastikan response AJAX `dt.order-detail` menampilkan nominal PPh 2% (bukan `-`) dan `Laba Bersih = Laba Kotor - PPh`.
    - Pastikan global search DataTable dengan kata kunci nominal PPh menemukan baris order tersebut.
    - Pastikan `OrderDetailReport` (Excel) dan `pdfOrderDetail` (PDF) mencantumkan nominal PPh dan `Laba Bersih` yang sama persis.
  - Uji juga order dengan `invoice.pphAmount = 0` pada customer `pph = 2` agar tetap tampil `-` (tidak di-override).

- [ ] **3. Tambahkan feature test di `tests/Feature/ProfitLossReportTest.php`:**
  - Tambahkan skenario order tanpa invoice & tanpa `order_payment` milik customer `pph = 2%`, lalu verifikasi bahwa:
    - Hasil SQL (`calculatePerFleetSummaries()` / DataTable Web & KPI cards) identik dengan hasil Eloquent (`calculateFleetSummary()` / Export Excel & PDF).

- [ ] **4. Jalankan seluruh verifikasi akhir:**
  - Lint syntax PHP pada seluruh file yang disentuh.
  - Jalankan PHPUnit untuk seluruh test laporan terkait.
  - Cek gaya kode dengan `vendor/bin/pint --dirty`.

---

## Kriteria Selesai & Verifikasi Langkah

- [ ] Jalankan seluruh test suite terkait:
  ```bash
  php artisan test --filter="OrderDetailReport|ProfitLoss|CompleteReportsTest|MasterReportSystemFilterExportTest"
  ```
- [ ] Jalankan Pint:
  ```bash
  vendor/bin/pint --dirty --test
  ```
- [ ] Update status seluruh step di `docs/plans/order-detail-fallback-pph-customer.md` dan file step menjadi `done`.
