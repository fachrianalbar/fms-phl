# Step 03: Artisan Command Interaktif, Auto-Backup SQL & Safety Guard

- **Plan Utama:** [hapus-transaksi-sebelum-september-2026.md](../hapus-transaksi-sebelum-september-2026.md)
- **Prasyarat:** [Step 01](./step-01-service-analisis-dan-dry-run-purge.md), [Step 02](./step-02-service-eksekusi-hard-delete-dan-rekalkulasi.md)
- **Status:** `done`

---

## Tujuan Langkah

Membuat Artisan Command `php artisan data:purge-transactions` yang ramah operator dan aman dipakai baik di lokal maupun di server production, lengkap dengan mode `--dry-run`, tampilan tabel ringkasan rinci, konfirmasi interaktif ketat, serta backup dump SQL otomatis (`mysqldump`) sebelum menghapus data.

---

## Daftar File yang Disentuh

- `[NEW]` `app/Console/Commands/PurgePreSeptemberTransactions.php`

---

## Action Checklist & Detail Perubahan

- [ ] **1. Buat class `App\Console\Commands\PurgePreSeptemberTransactions`:**
  - Signature command:
    ```php
    protected $signature = 'data:purge-transactions
        {--before=2026-09-01 : Tanggal batas (YYYY-MM-DD); transaksi di bawah tanggal ini akan dihapus}
        {--dry-run : Hanya jalankan simulasi dan tampilkan ringkasan tanpa mengubah database}
        {--backup-path= : Path tujuan file backup SQL (default: storage/app/backups/purge-backup-YYYYMMDD-His.sql)}
        {--skip-backup : Lewati backup mysqldump (tidak disarankan untuk production)}
        {--force : Lewati prompt konfirmasi interaktif}';
    ```
  - Validasi `--before` dengan regex `^\d{4}-\d{2}-\d{2}$` dan `Carbon::createFromFormat('Y-m-d', ...)`. Bila tidak valid, tampilkan error dan return `Command::INVALID`.

- [ ] **2. Tampilkan Laporan Analisis Lengkap (`analyze()`):**
  - Tampilkan banner informasi: database aktif (`DB::connection()->getDatabaseName()`), environment (`app()->environment()`), tanggal batas (`< $cutoffDate`), dan mode (`DRY-RUN` vs `EKSEKUSI PERMANEN`).
  - Render 3 tabel CLI menggunakan `$this->table(...)`:
    1. **Ringkasan Baris yang Akan Dihapus** (per tabel).
    2. **Ringkasan Transaksi Lintas Batas `>= $cutoffDate` yang Akan Direkalkulasi** (mixed invoices, mixed payment transactions, mixed order/vendor payment batches, `live_mutation`).
    3. **Snapshot Modul Terlindungi (TIDAK Disentuh)**: `purchase`, `purchase_detail`, `purchase_payment_histories`, `supplier_payment_batch`, `maintenance`, `maintenance_detail`, `maintenance_fifo`, `maintenance_purchase`, `stock`, `stock_transaction`, dan `mutation` pembelian (`FTT250306114138 Out`).
  - Jika `--dry-run` aktif: tampilkan pesan bahwa tidak ada data yang diubah, lalu return `Command::SUCCESS`.

- [ ] **3. Implementasikan Konfirmasi Interaktif & Auto-Backup SQL (`mysqldump`):**
  - Bila bukan `--force`:
    - Tampilkan peringatan bahwa operasi bersifat **hard delete permanen**.
    - Minta user mengetik frasa konfirmasi persis: `HAPUS SEBELUM {$cutoffDate}` menggunakan `$this->ask(...)`. Jika tidak cocok → batalkan dengan aman (`Command::FAILURE`).
  - Bila bukan `--skip-backup`:
    - Tentukan path backup (default: `storage_path('app/backups/purge-backup-'.now()->format('Ymd-His').'.sql')`), buat direktori bila belum ada.
    - Jalankan `mysqldump` melalui `Symfony\Component\Process\Process` dengan argumen aman (kirim password via environment `MYSQL_PWD`, bukan argumen CLI agar tidak bocor di `ps`), opsi `--single-transaction --routines --triggers --quick`.
    - Verifikasi proses sukses (`exitCode === 0`) dan ukuran file backup `> 0` byte. Jika gagal → **HENTIKAN** command sebelum menyentuh database!

- [ ] **4. Eksekusi Service & Tampilkan Hasil Akhir:**
  - Panggil `$result = $this->purgeService->execute($cutoffDate)`.
  - Tampilkan tabel hasil akhir: total baris terhapus per tabel, jumlah transaksi campuran yang berhasil direkalkulasi, status `PASS` untuk invariant check modul pembelian & maintenance, lokasi file backup SQL, serta waktu eksekusi.
  - Tangani `\Throwable`: bila gagal, pastikan pesan error jelas dan informasikan bahwa seluruh transaksi telah otomatis di-`ROLLBACK`.

---

## Kriteria Selesai & Verifikasi Langkah

- Command terdaftar di Artisan dan lulus syntax check:
  ```bash
  php -l app/Console/Commands/PurgePreSeptemberTransactions.php
  php artisan list data
  php artisan data:purge-transactions --before=2026-09-01 --dry-run
  ```
