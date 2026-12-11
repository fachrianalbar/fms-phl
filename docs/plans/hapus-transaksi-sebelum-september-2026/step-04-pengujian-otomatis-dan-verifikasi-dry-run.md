# Step 04: Pengujian Otomatis (`DatabaseTransactions`) & Verifikasi Dry-Run

- **Plan Utama:** [hapus-transaksi-sebelum-september-2026.md](../hapus-transaksi-sebelum-september-2026.md)
- **Prasyarat:** [Step 01](./step-01-service-analisis-dan-dry-run-purge.md), [Step 02](./step-02-service-eksekusi-hard-delete-dan-rekalkulasi.md), [Step 03](./step-03-artisan-command-backup-dan-safety-guard.md)
- **Status:** `done`

---

## Tujuan Langkah

Memastikan seluruh logika penghapusan, rekalkulasi transaksi campuran, sinkronisasi `live_mutation`, dan proteksi modul Pembelian & Maintenance teruji otomatis secara menyeluruh menggunakan `DatabaseTransactions` (sehingga database lokal `fms_phl` tetap utuh 100% selama testing), sekaligus memverifikasi hasil `--dry-run` command secara langsung.

---

## Daftar File yang Disentuh

- `[NEW]` `tests/Feature/PurgePreSeptemberTransactionsTest.php`

---

## Action Checklist & Detail Perubahan

- [ ] **1. Buat `tests/Feature/PurgePreSeptemberTransactionsTest.php` menggunakan `Illuminate\Foundation\Testing\DatabaseTransactions`:**
  - **Test 1 — `test_dry_run_command_does_not_modify_any_data`:**
    - Ambil snapshot jumlah baris `order`, `invoice`, `mutation`, `purchase`, `maintenance`.
    - Jalankan `$this->artisan('data:purge-transactions', ['--before' => '2026-09-01', '--dry-run' => true])->assertExitCode(0)`.
    - Assert seluruh jumlah baris 100% tidak berubah.
  - **Test 2 — `test_execute_purge_on_live_dataset_preserves_purchasing_and_maintenance_and_recalculates_mixed_records`:**
    - Ambil snapshot awal seluruh tabel terlindungi (`purchase`, `purchase_detail`, `purchase_payment_histories`, `supplier_payment_batch`, `maintenance`, `maintenance_detail`, `maintenance_fifo`, `maintenance_purchase`, `stock`, `stock_transaction`, dan `mutation` `FTT250306114138 Out`).
    - Jalankan `app(TransactionPurgeService::class)->execute('2026-09-01')` (berjalan di dalam `DatabaseTransactions` sehingga otomatis rollback saat test selesai!).
    - Assert:
      - Seluruh snapshot tabel terlindungi & mutasi pembelian **100% identik** (jumlah baris dan total nominal).
      - `order` dengan `orderDate < '2026-09-01'` = `0`, dan seluruh `order` `>= '2026-09-01'` tetap utuh (`1564` baris).
      - `invoice` dengan `invoiceDate < '2026-09-01'` = `0`.
      - `driver_salary` dengan `endDate < '2026-09-01'` = `0`, `driver_salary_detail` = `0`.
      - `cash_old` dengan `date < '2026-09-01'` = `0`.
      - `activity_log` `< '2026-09-01'` untuk `Purchase` & `Maintenance` tetap 100% utuh, sedangkan untuk `Order`/`Invoice`/`Mutation` = `0`.
      - 0 orphan `invoice_detail`, 0 orphan `invoice_payment`, 0 orphan `order_cost`, 0 orphan `order_payment_history`, 0 orphan `vendor_payment_history`.
      - Untuk 9 mixed `invoice`: `invoiceAmount` sesuai hasil `InvoiceService::calculateInvoiceAmount()`, dan `(paid + claim) <= billing + 1`.
      - Untuk seluruh `live_mutation`: `ABS(debit - calc_in) < 0.01`, `ABS(credit - calc_out) < 0.01`, dan `ABS(balance - (debit - credit)) < 0.01`.
      - Verifikasi `ProfitLossService` / `ReceivableAgingService` (jika tersedia) tetap berjalan tanpa exception setelah purge.
  - **Test 3 — `test_execute_purge_handles_optional_production_tables`:**
    - Insert data sintetis sebelum & sesudah `2026-09-01` untuk tabel yang kosong di lokal (`expense`, `transfer_fund`, `bon_ujt`, `bon_ujt_detail`, `commission_report`, `commission_report_detail`, `tax_deduction`, `tax_deduction_detail`, `vendor_tax_deduction`, `vendor_tax_deduction_detail`).
    - Jalankan `execute('2026-09-01')`.
    - Assert seluruh baris `< 2026-09-01` terhapus dan baris `>= 2026-09-01` tetap utuh.
  - **Test 4 — `test_command_rejects_invalid_date_format`:**
    - Jalankan `--before=09-2026` → assert exit code gagal dan tidak menyentuh DB.

- [ ] **2. Jalankan seluruh verifikasi & code formatting:**
  - `php -l app/Services/TransactionPurgeService.php app/Console/Commands/PurgePreSeptemberTransactions.php tests/Feature/PurgePreSeptemberTransactionsTest.php`
  - `php artisan test --filter=PurgePreSeptemberTransactionsTest`
  - `php artisan data:purge-transactions --before=2026-09-01 --dry-run`
  - `vendor/bin/pint --dirty --test` (atau `vendor/bin/pint --dirty` bila perlu rapikan formatting).

---

## Kriteria Selesai & Verifikasi Langkah

- Seluruh test pada `PurgePreSeptemberTransactionsTest` **PASS (hijau)**.
- Database lokal `fms_phl` tetap bersih / belum berubah setelah seluruh test & `--dry-run`.
- Siap dijalankan kapan saja oleh user dengan:
  ```bash
  # 1. Cek simulasi terlebih dahulu
  php artisan data:purge-transactions --before=2026-09-01 --dry-run

  # 2. Eksekusi permanen (otomatis backup SQL + minta konfirmasi)
  php artisan data:purge-transactions --before=2026-09-01
  ```
