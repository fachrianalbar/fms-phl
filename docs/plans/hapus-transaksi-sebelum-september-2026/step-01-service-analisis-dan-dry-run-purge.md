# Step 01: Service Analisis & Dry-Run Purge Transaksi

- **Plan Utama:** [hapus-transaksi-sebelum-september-2026.md](../hapus-transaksi-sebelum-september-2026.md)
- **Prasyarat:** Tidak ada
- **Status:** `done`

---

## Tujuan Langkah

Membangun fondasi `App\Services\TransactionPurgeService` dengan method `analyze(string $cutoffDate = '2026-09-01'): array` yang bersifat **100% read-only** untuk memetakan seluruh record yang akan dihapus, direkalkulasi, dan dilindungi secara deterministik tanpa mengubah 1 baris pun di database.

---

## Daftar File yang Disentuh

- `[NEW]` `app/Services/TransactionPurgeService.php`

---

## Action Checklist & Detail Perubahan

- [ ] **1. Buat class `App\Services\TransactionPurgeService` dengan dependency injection `InvoiceService` dan `InvoicePaymentTransactionService`:**
  - Definisikan konstanta transaksi mutasi yang eksplisit:
    - `MUTATION_TYPE_PURCHASE_OR_LEGACY_INV = 'FTT250306114138'` (bedakan `type = 'Out'` = Pembelian **DILINDUNGI**, `type = 'In'` = Legacy Invoice Payment).
    - `MUTATION_TYPE_INVOICE_TX = 'FTT250306113138'`
    - `MUTATION_TYPE_ORDER_PAYMENT = 'FTT250306114178'`
    - `MUTATION_TYPE_VENDOR_PAYMENT = 'FTT251208001130'`
    - `MUTATION_TYPE_EXPENSE = ['FTT250403152955', 'FTT250403153003']`
    - `MUTATION_TYPE_TRANSFER = 'FTT250405160111'`
    - `MUTATION_TYPE_NEW_BALANCE = 'FTT250306114179'`
  - Definisikan daftar tabel terlindungi (`PROTECTED_TABLES`):
    - `purchase`, `purchase_detail`, `purchase_payment_histories`, `supplier_payment_batch`, `maintenance`, `maintenance_detail`, `maintenance_fifo`, `maintenance_purchase`, `stock`, `stock_transaction`.
  - Definisikan daftar `PURGEABLE_ACTIVITY_SUBJECT_TYPES` (hanya log entitas transaksi operasional & finance yang dihapus, agar log `Purchase*`, `Maintenance*`, `Stock*`, dan Master Data/Route/User tidak ikut terhapus).

- [ ] **2. Implementasikan helper query bebas konflik collation:**
  - Gunakan helper internal `pluckInChunks(string $table, string $filterColumn, array $values, string $selectColumn, int $chunkSize = 500): array` dan `countInChunks(...)` sehingga tidak pernah melakukan raw string `JOIN` lintas tabel berbeda collation (`utf8mb4_0900_ai_ci` vs `utf8mb4_unicode_ci`).

- [ ] **3. Implementasikan resolusi target per domain di `analyze(string $cutoffDate)`:**
  - **Order:** ambil seluruh `id` dan `code` dari tabel `order` dengan `orderDate < $cutoffDate` (termasuk baris yang sudah soft-deleted agar hard delete tuntas).
  - **Invoice & Invoice Detail:**
    - Ambil seluruh `invoice_detail` yang `orderCode` termasuk target order.
    - Ambil semua `invoice` dengan `invoiceDate < $cutoffDate` (full delete).
    - Periksa semua `invoice` dengan `invoiceDate >= $cutoffDate` yang memiliki `invoice_detail` menunjuk order target:
      - Jika seluruh `invoice_detail`-nya menunjuk order target (tidak ada order `>= $cutoffDate` tersisa) → masukkan ke daftar **invoice dihapus penuh**.
      - Jika masih memiliki minimal 1 order `>= $cutoffDate` → masukkan ke daftar **mixed invoices (direkalkulasi)**.
  - **Invoice Payment, Claim & Transaction:**
    - `invoice_payment` & `invoice_payment_claim` milik invoice dihapus penuh (atau `paymentDate < $cutoffDate` yang orphan) → target hapus.
    - `invoice_payment_transaction`: klasifikasikan menjadi **hapus penuh** (tidak ada `invoice_payment` maupun `invoice_payment_claim` tersisa) vs **direkalkulasi** (transaksi gabungan atau memuat invoice campuran).
  - **Tax Deduction & Vendor Tax Deduction:**
    - `tax_deduction_detail` milik invoice dihapus penuh → target hapus; induk `tax_deduction` diklasifikasikan hapus penuh (jika `withholding_tax_date < $cutoffDate` atau detail kosong) vs rekalkulasi.
    - `vendor_tax_deduction_detail` milik `vendor_payment` terhapus → target hapus; induk `vendor_tax_deduction` diklasifikasikan hapus penuh vs rekalkulasi.
  - **Direct Payment (`order_payment*`):**
    - `order_payment` & `order_payment_history` milik order target (atau `date < $cutoffDate` tanpa order tersisa) → target hapus.
    - `order_payment_batch` yang terdampak: klasifikasikan **hapus penuh** vs **direkalkulasi** (jika masih ada `order_payment_history` tersisa).
  - **Vendor Payment (`vendor_payment*`):**
    - `vendor_payment` & `vendor_payment_history` milik order target (atau `date < $cutoffDate`) → target hapus.
    - `vendor_payment_batch` yang terdampak: klasifikasikan **hapus penuh** vs **direkalkulasi**.
  - **Driver Salary & Commission:**
    - `order_driver_salary` milik order target atau milik `driver_salary` (`endDate < $cutoffDate`).
    - `driver_salary` (`endDate < $cutoffDate` atau tidak punya `order_driver_salary` tersisa) + seluruh `driver_salary_detail` miliknya.
    - `order_commission` milik order target; `commission_report` (`endDate < $cutoffDate`) + `commission_report_detail`.
  - **Bon UJT & Order Sub-tables:**
    - `order_cost`, `order_material`, `order_driver`, `customer_detail_order`, `order_detail`, `order_log`, `order_tax`, `order_tracking`, `order_tracking_backup`, `bon_ujt_detail`, `bon_ujt`.
  - **Mutation, Expense, Transfer Fund & Cash Old:**
    - **Proteksi mutasi pembelian:** kecualikan secara eksplisit setiap baris `mutation` yang memenuhi `transactionTypeCode = 'FTT250306114138' AND type = 'Out'` ATAU `transactionCode` diawali `FSP` ATAU cocok dengan `purchase.code` / `supplier_payment_batch.code`.
    - Petakan mutasi `FTT250306113138` ke `invoice_payment_transaction` (berdasarkan `userBankCode`, `nominal == tx.amount`, `ABS(TIMESTAMPDIFF(SECOND, m.created_at, tx.created_at)) <= 5`, fallback ke parsing nomor faktur di `description`) → pisahkan mana yang **hapus penuh** vs **update nominal & deskripsi**.
    - Petakan mutasi `FTT250306114138 (In)` ke `invoice_payment` (berdasarkan regex `Invoice Payment (\S+) with amount` + `userBankCode` + `nominal`) → pisahkan mana yang **hapus penuh** vs **update**.
    - Petakan mutasi `FTT250306114178` (`FOPH*` & `DPB*`) dan `FTT251208001130` (`FVB*`) ke order target / history terhapus / `date < $cutoffDate`.
    - Petakan mutasi `expense` (`FTT250403152955`, `FTT250403153003`), `transfer_fund` (`FTT250405160111`), dan `FTT250306114179` (`New Balance`) dengan `date < $cutoffDate`.
    - Petakan `cash_old` (`date < $cutoffDate`) dan `activity_log` (`created_at < $cutoffDate` dan `subject_type` dalam `PURGEABLE_ACTIVITY_SUBJECT_TYPES`).

- [ ] **4. Implementasikan `captureProtectedSnapshot(): array`:**
  - Menghitung jumlah baris pada seluruh `PROTECTED_TABLES` ditambah jumlah & total nominal `mutation` pembelian (`FTT250306114138 Out`), untuk ditampilkan pada output `--dry-run` sekaligus dipakai sebagai invariant guard pada Step 02.

---

## Kriteria Selesai & Verifikasi Langkah

- File `app/Services/TransactionPurgeService.php` lulus syntax check:
  ```bash
  php -l app/Services/TransactionPurgeService.php
  ```
- Uji cepat read-only lewat `php artisan tinker` atau skrip inline memverifikasi `analyze('2026-09-01')` berjalan tanpa error collation dan menghasilkan jumlah target yang cocok dengan hasil audit (`1565` order, `9` mixed invoices, `13` mixed `order_payment_batch`, `5` mixed `vendor_payment_batch`, `0` mutasi pembelian masuk daftar hapus).
