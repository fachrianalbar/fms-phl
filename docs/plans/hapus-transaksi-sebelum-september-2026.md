# Plan Utama: Penghapusan Transaksi di Bawah Bulan 9 2026 (Kecuali Pembelian & Maintenance)

## Goal Description

Menyediakan mekanisme penghapusan permanen (*hard delete*) yang aman, terukur, transaksional, dan dapat diaudit melalui Artisan Command (`php artisan data:purge-transactions`) untuk membersihkan seluruh data transaksi dengan tanggal di bawah **1 September 2026** (`< 2026-09-01`), **kecuali** seluruh transaksi **Pembelian (Purchasing)**, **Maintenance (Perawatan)**, **Stok Inventori**, serta **Master Data**.

Karena hasil audit database `fms_phl` menemukan transaksi **lintas batas** (order/invoice `< 2026-09-01` yang ditagih atau dibayar pada `>= 2026-09-01`), penghapusan dirancang dengan strategi **cascade penuh + rekalkulasi transaksi campuran** agar seluruh laporan keuangan (Laba Rugi, AR Aging, Buku Bank, Omset, Hutang Vendor, Gaji Supir) tetap konsisten tanpa *orphan record* maupun selisih saldo `live_mutation`.

```mermaid
flowchart LR
    S1["Step 01<br/>TransactionPurgeService:<br/>Analisis & Dry-Run"]
    S2["Step 02<br/>TransactionPurgeService:<br/>Hard Delete, Rekalkulasi & Guard"]
    S3["Step 03<br/>Artisan Command:<br/>Interaktif, Backup SQL & Dry-Run"]
    S4["Step 04<br/>Feature Test &<br/>Verifikasi Dry-Run Lokal"]

    S1 --> S2 --> S3 --> S4
```

---

## User Review Required & Keputusan Terkonfirmasi

> [!IMPORTANT]
> **Keputusan Terkonfirmasi oleh User:**
> 1. **Strategi Lintas Batas (Cascade Penuh + Rekalkulasi):** Semua `order` dan `invoice` `< 2026-09-01` dihapus beserta seluruh pembayaran & mutasi turunannya (meskipun pembayaran terjadi di `>= 2026-09-01`). Invoice campuran (9 faktur), transaksi pembayaran invoice gabungan (15 transaksi), batch direct payment gabungan (13 batch), dan batch vendor payment gabungan (5 batch) pada `>= 2026-09-01` **direkalkulasi ulang** hanya dari transaksi `>= 2026-09-01`, lalu saldo `live_mutation` seluruh rekening bank dihitung ulang dari `mutation` aktif.
> 2. **Mekanisme Eksekusi:** Artisan Command interaktif (`php artisan data:purge-transactions`) dengan dukungan `--dry-run`, prompt konfirmasi eksplisit, dan backup dump SQL otomatis sebelum eksekusi — agar aman dipakai di lokal maupun production.
> 3. **Mode & Cakupan Tambahan:**
>    - **Hard delete** permanen (wajib untuk kebersihan penuh karena sebagian tabel tidak memiliki `deleted_at`, didahului backup `.sql` otomatis).
>    - Ikut menghapus `activity_log` `< 2026-09-01` untuk modul transaksi yang dihapus (log `Purchase*`, `Maintenance*`, `Stock*`, dan Master Data/Konfigurasi tetap dipertahankan).
>    - Ikut menghapus `cash_old` (6 baris dummy TEST Januari 2025).
>    - Ikut menghapus 2 baris `mutation` saldo awal (`FTT250306114179` / `New Balance`, 15 Des 2025) karena `< 2026-09-01` dan bukan transaksi pembelian/maintenance.

> [!CAUTION]
> **Daftar Tabel yang DILINDUNGI 100% (TIDAK Disentuh Sama Sekali):**
> - **Pembelian:** `purchase` (3.313), `purchase_detail` (7.700), `purchase_payment_histories` (121), `supplier_payment_batch` (94), serta `mutation` pembayaran pembelian (`transactionTypeCode = 'FTT250306114138'` dengan `type = 'Out'`, termasuk 5 baris `< 2026-09-01`).
> - **Maintenance & Stok:** `maintenance` (3.553), `maintenance_detail` (8.005), `maintenance_fifo` (8.525), `maintenance_purchase` (1.291), `stock` (713), `stock_transaction` (15.307).
> - **Master Data, Sequence & Konfigurasi:** `users`, `role`, `role_menu`, `menu`, `company`, `company_setting`, `settings`, `customer*`, `employee`, `fleet*`, `route*`, `item*`, `supplier`, `warehouse`, `material`, `unit`, `cost_component*`, `user_bank`, `bank_account`, `transaction_type`, `order_payment_nota_sequence`, `vendor_nota_sequence`, `migrations`.
>
> Service akan menjalankan **invariant check otomatis** di dalam transaksi sebelum `COMMIT`: bila jumlah baris atau total nominal tabel yang dilindungi berubah 1 baris pun, seluruh transaksi otomatis di-`ROLLBACK`.

> [!WARNING]
> **Catatan Teknis Collation & Transaksi MySQL:**
> - Beberapa tabel di `fms_phl` memiliki perbedaan collation (`utf8mb4_0900_ai_ci` vs `utf8mb4_unicode_ci`, mis. `vendor_payment` vs `vendor_payment_history`). Semua query relasi dalam service **wajib** memakai daftar ID/kode hasil `pluck()` + chunked `whereIn(..., 500)` agar kebal terhadap error `Illegal mix of collations`.
> - Dilarang menggunakan `TRUNCATE` atau DDL di dalam `DB::transaction(...)` karena DDL memicu implicit commit di MySQL. Seluruh penghapusan wajib memakai `DELETE` ter-chunk.

---

## Ringkasan Dampak Data di Database Lokal (`fms_phl`)

| Kelompok | Tabel Utama | Estimasi Dihapus (`< 2026-09-01` / Cascade) | Direkalkulasi (`>= 2026-09-01`) |
| :--- | :--- | ---: | ---: |
| **Order & Anak** | `order`, `order_cost`, `order_material`, `order_driver`, `customer_detail_order`, `order_driver_salary`, `order_commission` | 1.565 order + 14.876 baris anak | 0 |
| **Gaji Supir** | `driver_salary`, `driver_salary_detail` | 230 slip + 366 detail (seluruh `endDate < 2026-09-01`) | 0 |
| **Invoice & Piutang** | `invoice`, `invoice_detail`, `invoice_payment`, `invoice_payment_claim`, `invoice_payment_transaction` | ~627 invoice (586 `< cut` + 41 `>= cut` isi 100% order lama) + pembayaran terkait | 9 invoice campuran + 15+ transaksi bayar gabungan |
| **Direct Payment** | `order_payment`, `order_payment_history`, `order_payment_batch` | ~326 `order_payment` + history & batch khusus order lama | 13 batch gabungan |
| **Vendor Payment** | `vendor_payment`, `vendor_payment_history`, `vendor_payment_batch` | 193 `vendor_payment` + history & batch khusus order lama | 5 batch gabungan |
| **Bank & Ledger** | `mutation`, `live_mutation`, `cash_old`, `expense`, `transfer_fund` | Mutasi non-pembelian `< cut` & mutasi pembayaran yang dihapus + 6 `cash_old` | Mutasi transaksi gabungan + 21 rekening `live_mutation` |
| **Lainnya (Ready Prod)** | `bon_ujt*`, `commission_report*`, `tax_deduction*`, `vendor_tax_deduction*`, `order_detail/log/tax/tracking*` | 0 di lokal (tetap didukung penuh untuk production) | Jika ada batch pajak campuran di production |
| **Audit Log** | `activity_log` (`< 2026-09-01`, khusus entitas transaksi terhapus) | ~24.540 baris (Purchase, Maintenance, Stock & Master tetap aman) | 0 |

---

## Daftar & Tautan Action Step-by-Step

| Step | Judul | Target File Utama | Status | Action File |
| :---: | :--- | :--- | :---: | :--- |
| 01 | Service Analisis & Dry-Run Purge | `app/Services/TransactionPurgeService.php` | `done` | [step-01-service-analisis-dan-dry-run-purge.md](./hapus-transaksi-sebelum-september-2026/step-01-service-analisis-dan-dry-run-purge.md) |
| 02 | Service Eksekusi Hard Delete, Rekalkulasi & Invariant Guard | `app/Services/TransactionPurgeService.php` | `done` | [step-02-service-eksekusi-hard-delete-dan-rekalkulasi.md](./hapus-transaksi-sebelum-september-2026/step-02-service-eksekusi-hard-delete-dan-rekalkulasi.md) |
| 03 | Artisan Command Interaktif, Auto-Backup SQL & Safety Guard | `app/Console/Commands/PurgePreSeptemberTransactions.php` | `done` | [step-03-artisan-command-backup-dan-safety-guard.md](./hapus-transaksi-sebelum-september-2026/step-03-artisan-command-backup-dan-safety-guard.md) |
| 04 | Pengujian Otomatis (`DatabaseTransactions`) & Verifikasi Dry-Run | `tests/Feature/PurgePreSeptemberTransactionsTest.php` | `done` | [step-04-pengujian-otomatis-dan-verifikasi-dry-run.md](./hapus-transaksi-sebelum-september-2026/step-04-pengujian-otomatis-dan-verifikasi-dry-run.md) |

---

## Verification Plan (Akhir)

1. **Syntax & Style Check:**
   - `php -l app/Services/TransactionPurgeService.php app/Console/Commands/PurgePreSeptemberTransactions.php tests/Feature/PurgePreSeptemberTransactionsTest.php`
   - `vendor/bin/pint --dirty --test`
2. **Automated Tests (Otomatis Rollback via `DatabaseTransactions` — DB Lokal Tetap Utuh):**
   - `php artisan test --filter=PurgePreSeptemberTransactionsTest`
   - Memverifikasi:
     - `--dry-run` tanpa mutasi DB.
     - Eksekusi purge penuh pada data riil `fms_phl` (di dalam transaksi yang otomatis rollback): 0 perubahan pada seluruh tabel `purchase*`, `maintenance*`, `stock*`, & mutasi pembelian; 0 orphan; 9 mixed invoice + seluruh batch gabungan ter-rekalkulasi akurat; `live_mutation` 100% sinkron dengan `SUM(mutation)`.
     - Skenario sintetis untuk tabel kosong di lokal (`expense`, `transfer_fund`, `bon_ujt*`, `commission_report*`, `tax_deduction*`, `vendor_tax_deduction*`) agar siap dijalankan di production.
3. **Manual Dry-Run Verification:**
   - Jalankan `php artisan data:purge-transactions --before=2026-09-01 --dry-run` dan tinjau tabel ringkasan bersama user.
   - Eksekusi aktual (`php artisan data:purge-transactions --before=2026-09-01`) baru dijalankan oleh user (atau atas instruksi eksplisit terpisah) setelah hasil `--dry-run` dikonfirmasi.
