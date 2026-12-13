# Step 02: Tooltip UI, Global Search Kolom Pajak & Konsistensi Export

- **Plan Utama:** [order-detail-fallback-pph-customer.md](../order-detail-fallback-pph-customer.md)
- **Prasyarat:** [Step 01](./step-01-fallback-pph-service-dan-unit-test.md) selesai
- **Status:** `done`

---

## Tujuan Langkah

Menyempurnakan tampilan kolom `POTONGAN PAJAK (PPH)` dan pencarian global (`filterColumn('tax')`) pada `OrderDetailController::datatable()` agar mendukung PPh estimasi dari master pelanggan, sekaligus memastikan Export Excel dan PDF tetap sinkron.

---

## Daftar File yang Disentuh

- `[MODIFY]` `app/Http/Controllers/Report/OrderDetailController.php`

---

## Action Checklist & Detail Perubahan

- [ ] **1. Perbarui `addColumn('tax')` di `app/Http/Controllers/Report/OrderDetailController.php`:**
  - Ambil `$breakdown = $getBreakdown($row)` (`tax`, `tax_source`, `tax_rate`).
  - Bila `$tax <= 0`, tetap kembalikan `<span class="text-muted small">-</span>`.
  - Bila `$breakdown['tax_source'] === 'customer_estimate'`, tampilkan nominal PPh dengan tooltip keterangan:
    ```php
    $rateLabel = rtrim(rtrim(number_format((float) ($breakdown['tax_rate'] ?? 0), 2, ',', '.'), '0'), ',');
    $titleAttr = ' title="Estimasi PPh '.$rateLabel.'% dari data pelanggan (belum ada invoice/nota)"';
    ```
  - Bila berasal dari Invoice atau Nota Pembayaran Langsung, tampilkan nominal seperti semula.

- [ ] **2. Perbarui `filterColumn('tax')` di `app/Http/Controllers/Report/OrderDetailController.php`:**
  - Tambahkan cabang `orWhere(...)` untuk order yang belum punya invoice (`whereDoesntHave('invoiceDetail.invoice')`) dan belum punya `orderPayment.pph` (`whereDoesntHave('orderPayment', fn ($pq) => $pq->whereNotNull('pph'))`) yang memiliki relasi `customer` dengan `pph > 0`:
    - Cocokkan nilai hasil kalkulasi SQL `ROUND(dpp * (customer.pph / 100), 0)` atau `ROUND(dpp * (customer.pph / 100), 2)` terhadap `$digits` menggunakan `CAST(... AS CHAR) LIKE ?`, di mana `dpp` memperhitungkan `customer.pphBaseType` (`route` vs `subtotal` + `on charge`).
  - Pastikan query SQL kompatibel penuh dengan MySQL dan SQLite (untuk test in-memory).

- [ ] **3. Verifikasi Export Excel & PDF (Read-only check):**
  - Pastikan `App\Exports\OrderDetailReport`, `resources/views/report/order-detail/report/order-detail-excel.blade.php`, dan `order-detail-pdf-*.blade.php` seluruhnya membaca `$row['tax']`, `$row['net_profit']`, dan `$totals` dari `OrderDetailReportService::prepareExportRows()` & `computeGrandTotals()` sehingga otomatis mencerminkan PPh fallback tanpa perlu perubahan template tambahan.

---

## Kriteria Selesai & Verifikasi Langkah

- [ ] Lint syntax PHP:
  ```bash
  php -l app/Http/Controllers/Report/OrderDetailController.php
  ```
- [ ] Uji route & kompilasi view tidak error:
  ```bash
  php artisan test --filter=OrderDetailReportTest
  ```
