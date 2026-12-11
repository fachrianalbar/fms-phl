# Step 02: Service Eksekusi Hard Delete, Rekalkulasi & Invariant Guard

- **Plan Utama:** [hapus-transaksi-sebelum-september-2026.md](../hapus-transaksi-sebelum-september-2026.md)
- **Prasyarat:** [Step 01](./step-01-service-analisis-dan-dry-run-purge.md)
- **Status:** `done`

---

## Tujuan Langkah

Melengkapi `App\Services\TransactionPurgeService` dengan method `execute(string $cutoffDate = '2026-09-01'): array` yang mengeksekusi penghapusan permanen, rekalkulasi seluruh invoice & batch pembayaran campuran, sinkronisasi `mutation` & `live_mutation`, serta verifikasi integritas & invariant guard di dalam satu `DB::transaction(...)` atomik.

---

## Daftar File yang Disentuh

- `[MODIFY]` `app/Services/TransactionPurgeService.php`

---

## Action Checklist & Detail Perubahan

- [ ] **1. Bungkus seluruh eksekusi di dalam `DB::transaction(...)` dengan snapshot sebelum eksekusi:**
  - Ambil `$beforeProtected = $this->captureProtectedSnapshot()` sebelum melakukan mutasi apa pun.
  - Jalankan `$plan = $this->analyze($cutoffDate)` di dalam transaksi (untuk konsistensi snapshot data).
  - Gunakan helper `deleteByColumnInChunks(string $table, string $column, array $values, int $chunkSize = 500): int` yang hanya menggunakan `DELETE` (tanpa `TRUNCATE` atau DDL agar aman di MySQL & mendukung `DatabaseTransactions`).

- [ ] **2. Urutan Hard Delete (Aman Foreign Key & Relasi Logis):**
  1. **Gaji Supir & Komisi:**
     - `order_driver_salary` (target IDs)
     - `driver_salary_detail` (milik `driver_salary` target) → `driver_salary`
     - `order_commission` (target IDs)
     - `commission_report_detail` → `commission_report`
  2. **Bukti Potong Pajak:**
     - `tax_deduction_detail` (target IDs) → `tax_deduction` (yang dihapus penuh)
     - `vendor_tax_deduction_detail` (target IDs) → `vendor_tax_deduction` (yang dihapus penuh)
  3. **Invoice & Pembayaran Invoice:**
     - `invoice_payment_claim` (milik invoice dihapus penuh)
     - `invoice_payment` (milik invoice dihapus penuh)
     - `invoice_detail` (milik invoice dihapus penuh + detail order `< cutoff` pada 9 mixed invoices)
     - `invoice` (yang dihapus penuh)
     - `invoice_payment_transaction` (yang dihapus penuh)
  4. **Direct Payment (`order_payment*`):**
     - `order_payment_history` (milik order target / `< cutoff`)
     - `order_payment` (milik order target)
     - `order_payment_batch` (yang dihapus penuh)
  5. **Vendor Payment (`vendor_payment*`):**
     - `vendor_payment_history` (milik order target / `< cutoff`)
     - `vendor_payment` (milik order target)
     - `vendor_payment_batch` (yang dihapus penuh)
  6. **Anak Order & Order Utama:**
     - `order_cost`, `order_material`, `order_driver`, `customer_detail_order`, `order_detail`, `order_log`, `order_tax`, `order_tracking`, `order_tracking_backup`
     - `bon_ujt_detail` → `bon_ujt`
     - `order` (`orderDate < $cutoffDate`)
  7. **Bank, Mutasi, Cash Old & Activity Log:**
     - `expense` & `transfer_fund` (target `< cutoff`)
     - `mutation` (target hapus penuh — **dijamin tidak menyentuh `FTT250306114138 Out` / pembelian**)
     - `cash_old` (`date < $cutoffDate`)
     - `activity_log` (`created_at < $cutoffDate` dan `subject_type` dalam `PURGEABLE_ACTIVITY_SUBJECT_TYPES`)

- [ ] **3. Rekalkulasi Transaksi Campuran `>= 2026-09-01`:**
  - **a) Mixed Invoices (9 faktur di DB lokal):**
    - Load `Invoice::with(['details.order.cost', 'customer'])`.
    - Hitung ulang via `$totals = $this->invoiceService->calculateInvoiceAmount($invoice)` dan update kolom `invoiceAmount`, `routeAmount`, `onChargeAmount`, `ppnAmount`, `pphAmount`, `pphBaseAmount`.
    - Hitung `$newBilling = max(0, (int) round($totals['total']))`.
    - Periksa total `invoice_payment` + `invoice_payment_claim` aktif pada invoice tersebut:
      - Jika `(paid + claim) > $newBilling`, kurangi pembayaran (urut terbaru dulu) agar `paid + claim === $newBilling`:
        - Jika ada `invoice_payment` yang berkurang menjadi `0`, hapus baris `invoice_payment` tersebut; jika berkurang sebagian, update `amount`, `ppnAmount`, `pphAmount`.
        - Jika `claim` sendiri masih melebihi `$newBilling`, potong `claim.amount` agar tidak melebihi `$newBilling`.
        - Catat `transactionCode` terdampak ke daftar transaksi yang wajib direkalkulasi ulang!
      - Jika `(paid + claim) <= $newBilling`, cukup sinkronkan snapshot `ppnAmount` / `pphAmount` pada `invoice_payment` jika perlu.
    - Panggil `$this->invoicePaymentTransactionService->recalculateInvoiceStatus($invoice->code)` untuk menyinkronkan `invoice.status`.
  - **b) Mixed / Adjusted `invoice_payment_transaction` + Sinkronisasi `mutation`:**
    - Untuk setiap `invoice_payment_transaction` terdampak (baik dari campuran invoice `< cut` & `>= cut`, maupun dari penyesuaian mixed invoice di langkah 3a):
      - Hitung ulang `$newAmount = (int) SUM(invoice_payment.amount)` dan `$newClaim = (int) SUM(invoice_payment_claim.amount)`.
      - Jika `$newAmount === 0 && $newClaim === 0` → hapus `invoice_payment_transaction` dan hapus `mutation` yang terpetakan padanya.
      - Jika masih ada nilai → update `invoice_payment_transaction.amount` & `totalClaim`, lalu update `mutation` yang terpetakan (`nominal = $newAmount`, dan perbarui `description` dengan daftar nomor faktur yang masih aktif + nominal baru; jika `$newAmount === 0` hapus `mutation`-nya).
    - Demikian pula untuk `mutation` legacy (`FTT250306114138 In`) yang nominal `invoice_payment`-nya berubah karena mixed invoice: update `nominal` & `description` (atau hapus bila `0`).
  - **c) Mixed `order_payment_batch` (13 batch di DB lokal):**
    - Hitung ulang dari sisa `order_payment_history` pada `batch_code`:
      - Jika 0 baris → hapus `order_payment_batch`.
      - Jika > 0 baris → update `amount = SUM(total)`, `order_count = COUNT(DISTINCT orderCode)`, `nota_count` (jumlah unik `order_payment.nota_number`), `fully_paid_count`, dan `partial_count`.
  - **d) Mixed `vendor_payment_batch` (5 batch di DB lokal):**
    - Hitung ulang dari sisa `vendor_payment_history` pada `batch_code`:
      - Jika 0 baris → hapus `vendor_payment_batch`.
      - Jika > 0 baris → update `amount = SUM(amount)`, `order_count`, `nota_count`, `fully_paid_count`, `partial_count`.
  - **e) Mixed `tax_deduction` / `vendor_tax_deduction` (jika ada di production):**
    - Hitung ulang `withholding_tax_amount = SUM(detail.pph_amount)` atau hapus header bila detail kosong.

- [ ] **4. Rekalkulasi `live_mutation` Seluruh Rekening Bank:**
  - Agregasi ulang seluruh baris `mutation` aktif (`deleted_at IS NULL`) per `userBankCode`:
    - `debit = SUM(CASE WHEN type = 'In' THEN nominal ELSE 0 END)`
    - `credit = SUM(CASE WHEN type = 'Out' THEN nominal ELSE 0 END)`
    - `balance = debit - credit`
  - Perbarui setiap baris `live_mutation` (`deleted_at IS NULL`) agar `debit`, `credit`, dan `balance` 100% cocok dengan buku besar `mutation` (rekening tanpa mutasi tersisa di-set `0.00`).

- [ ] **5. Post-Condition Invariant Guard (Sebelum Commit):**
  - Bandingkan `$afterProtected = $this->captureProtectedSnapshot()` dengan `$beforeProtected`: bila ada selisih sekecil apa pun → `throw new \RuntimeException(...)` agar transaksi otomatis di-`ROLLBACK`.
  - Verifikasi 0 orphan pada: `invoice_detail` (tanpa `order` atau `invoice`), `invoice_payment` (tanpa `invoice`), `order_cost` (tanpa `order`), `order_payment_history` (tanpa `order`), `vendor_payment_history` (tanpa `vendor_payment`), dan 0 `invoice` dengan `paid + claim > billing + 1`.
  - Catat ringkasan eksekusi lengkap ke `Log::info('[purge-transactions] ...')`.

---

## Kriteria Selesai & Verifikasi Langkah

- Syntax check lulus:
  ```bash
  php -l app/Services/TransactionPurgeService.php
  ```
- Seluruh invariant check terpasang di dalam transaksi sebelum `COMMIT`.
