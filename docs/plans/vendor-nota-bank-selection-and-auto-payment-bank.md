# Plan Utama: Buka Pilihan Akun Bank pada Generate Nota Vendor & Perbaikan Bank Otomatis Pembayaran

## Goal Description

Memperbaiki alur pemilihan rekening bank pada modul **Hutang (Vendor)** agar sesuai dengan alur bisnis:

1. **Generate Nota Pembayaran (`/vendor/order/waiting` → modal `#nota-modal`)**: dropdown **Akun Bank Pembayaran** (`#notaUserBankCode`) **wajib bisa dipilih secara bebas oleh user** untuk menentukan rekening tujuan pembayaran ke vendor (*"mau dibayar ke mana"*) yang dicetak di PDF Nota pada bagian *"Pembayaran ke Rek :"*.
2. **Bayar Nota (`/vendor/invoice/unpaid` & `/vendor/invoice/partial` → modal `#payment-modal`)**: dropdown **Sumber dana** (`#userBankCode`) **otomatis terpilih dan terkunci (read-only)** sesuai perusahaan order (`PHL` → `PT PUTRI HOKI LOGISTIK`, `WTMS`/`WT` → `PT WIJAYA TRANS MAKMUR SEJAHTERA`, `P` → `HENDRI WIJAYA`), lengkap dengan teks status yang jelas dan validasi server-side.
3. **Preservasi Rekening Tujuan Nota (`vendor_payment.user_bank_code`)**: saat nota dibayar (`store()`) atau dibatalkan pembayarannya (`cancelPayment()`), kolom `vendor_payment.user_bank_code` tidak lagi ditimpa oleh rekening sumber dana internal atau di-reset menjadi `NULL`, sehingga cetak ulang PDF Nota (termasuk setelah DP/lunas) tetap menampilkan rekening tujuan vendor.

### Akar Penyebab Saat Ini

Commit `c900a7c9` menerapkan auto-select + penguncian `disabled` rekening sumber dana perusahaan (`PHL`/`WTMS`/`P`) di **dua** modal sekaligus:
- `resources/views/vendor/invoice/partials/unpaid-payment-script.blade.php` (modal **Review Pembayaran Vendor** — memang seharusnya otomatis), **dan**
- `resources/views/vendor/order/waiting.blade.php` baris 815–837 (modal **Generate Nota Pembayaran** — **keliru ikut dikunci**).

Selain itu ditemukan bug ikutan di alur yang sama:
- Di `unpaid-payment-script.blade.php`: status *"Rekening otomatis sesuai perusahaan order (...)"* langsung tertimpa oleh baris 255 & `updatePaymentSummary()`, state `disabled` bisa macet saat membuka modal ulang untuk format tak dikenal, serta alias format `'WT'` belum dinormalisasi ke `'WTMS'`.
- Di `VendorPaymentService::store()` (baris 780) & `cancelPayment()` (baris 1125): `vendor_payment.user_bank_code` ditimpa oleh rekening sumber dana internal saat pembayaran dan di-reset ke `NULL` saat seluruh pembayaran dibatalkan — berbeda dengan `DirectPaymentService.php` baris 1704 yang menjaga `user_bank_code` nota tetap utuh.
- Validasi anti-campuran perusahaan & kecocokan rekening sumber dana internal saat pembayaran baru berjalan di sisi JavaScript, belum ditegakkan di backend `VendorPaymentService::store()`.

```mermaid
flowchart TD
    A["Order di /vendor/order/waiting"] --> B["Klik Generate Nota (#nota-modal)"]
    B --> C["User PILIH MANUAL Akun Bank Pembayaran<br/>(Rekening tujuan transfer ke vendor / antar PT)"]
    C --> D["Simpan ke vendor_payment.user_bank_code<br/>(dipakai cetak PDF Nota: Pembayaran ke Rek)"]
    D --> E["Nota muncul di /vendor/invoice/unpaid<br/>atau /vendor/invoice/partial"]
    E --> F["Klik Bayar Nota (#payment-modal)"]
    F --> G{"Perusahaan order sama?<br/>(PHL / WTMS / P)"}
    G -- "Campuran" --> H["Blokir di UI & Server<br/>(Bayar terpisah per perusahaan)"]
    G -- "Sama" --> I["Sumber Dana OTOMATIS & Terkunci<br/>PHL -> PT PUTRI HOKI LOGISTIK<br/>WTMS/WT -> PT WIJAYA TRANS MAKMUR SEJAHTERA<br/>P -> HENDRI WIJAYA"]
    I --> J["VendorPaymentService::store()"]
    J --> K["Catat sumber dana di:<br/>vendor_payment_history, vendor_payment_batch, mutation<br/>(vendor_payment.user_bank_code TETAP utuh)"]
```

---

## User Review Required & Open Questions

> [!IMPORTANT]
> **Keputusan 1 — Daftar Rekening di Dropdown Generate Nota (`#notaUserBankCode`)**
> Dropdown saat ini memuat semua rekening dari `api.user-bank.company` (`type = 2`, mencakup rekening eksternal vendor maupun 3 rekening internal PT).
> - **Rekomendasi:** Pertahankan semua rekening `type = 2` (eksternal + internal) karena modul Hutang (Vendor) juga mencakup order **antar PT internal** (mis. order PHL memakai armada WTMS, sehingga rekening tujuannya bisa berupa rekening internal PT).
> - Konfirmasi: apakah sudah sesuai semua rekening `type = 2` tetap muncul (dengan pilihan bebas), atau ingin dikelompokkan/disortir tertentu?

> [!IMPORTANT]
> **Keputusan 2 — Menjaga `vendor_payment.user_bank_code` Tetap Berisi Rekening Tujuan Nota**
> Saat ini `VendorPaymentService::store()` menimpa `vendor_payment.user_bank_code` dengan rekening sumber dana internal, dan `cancelPayment()` mengosongkannya menjadi `NULL`. Padahal cetak PDF Nota (`buildNotaPdf()`) membaca kolom tersebut untuk menampilkan **"Pembayaran ke Rek : ..."**.
> - **Rekomendasi:** Jangan menimpa `vendor_payment.user_bank_code` saat `store()` maupun `cancelPayment()` (menyamai pola `DirectPaymentService`). Sumber dana transaksi tetap tercatat lengkap di `vendor_payment_history`, `vendor_payment_batch`, `mutation`, modal Detail (`#detail-bank`), dan halaman Daftar Pembayaran Vendor.

> [!NOTE]
> **Keputusan 3 — Validasi Server-Side pada Pembayaran Vendor**
> Backend `VendorPaymentService::store()` akan memvalidasi agar:
> 1. Satu batch pembayaran hanya berisi nota dari perusahaan (`PHL`/`WTMS`/`P`) yang sama.
> 2. Rekening sumber dana (`userBankCode`) cocok dengan rekening internal perusahaan order (jika rekening internal pemetaan tersedia di tabel `user_bank`).

---

## Daftar & Tautan Action Step-by-Step

| Step | Judul | Target File Utama | Status | Action File |
| :---: | :--- | :--- | :---: | :--- |
| 01 | Buka Pilihan Bank di Modal Generate Nota Vendor | `waiting.blade.php`, `modals.blade.php` | `done` | [step-01-buka-pilihan-bank-generate-nota.md](./vendor-nota-bank-selection-and-auto-payment-bank/step-01-buka-pilihan-bank-generate-nota.md) |
| 02 | Perbaiki Bank Otomatis Pembayaran & Preservasi Bank Nota | `UserBankController.php`, `unpaid-payment-script.blade.php`, `unpaid.blade.php`, `VendorPaymentService.php` | `done` | [step-02-perbaiki-bank-otomatis-pembayaran-dan-preservasi-bank-nota.md](./vendor-nota-bank-selection-and-auto-payment-bank/step-02-perbaiki-bank-otomatis-pembayaran-dan-preservasi-bank-nota.md) |
| 03 | Feature Test End-to-End & Verifikasi Akhir | `VendorNotaAndPaymentBankTest.php` | `done` | [step-03-feature-test-dan-verifikasi-akhir.md](./vendor-nota-bank-selection-and-auto-payment-bank/step-03-feature-test-dan-verifikasi-akhir.md) |

---

## Verification Plan (Akhir)

1. **Syntax Check:** Jalankan `php -l` pada seluruh file PHP yang diubah.
2. **Automated Tests:**
   ```bash
   php artisan test --filter="VendorNotaAndPaymentBankTest|VendorInternalCompanyInvoiceTest|VendorFilterAndExportTest|NotReturnDoVendorNotaSyncTest"
   ```
3. **Code Style:** Jalankan `vendor/bin/pint --dirty --test` (atau `vendor/bin/pint --dirty`).
4. **Verifikasi Manual di Browser:**
   - Buka `/vendor/order/waiting`, centang 1 atau beberapa order dari vendor dan perusahaan yang sama, klik **Generate Nota**:
     - Pastikan dropdown **Akun Bank Pembayaran** aktif (tidak abu-abu/terkunci), default `Pilih Bank`, dan dapat memilih rekening tujuan (mis. rekening BCA vendor).
     - Submit Generate Nota lalu buka cetak PDF Nota di `/vendor/invoice/unpaid` — pastikan bagian **"Pembayaran ke Rek :"** menampilkan rekening tujuan yang dipilih.
   - Di `/vendor/invoice/unpaid` (dan `/vendor/invoice/partial`), centang nota lalu klik **Bayar**:
     - Pastikan dropdown **Sumber dana** otomatis terisi sesuai perusahaan order (`PHL` / `WTMS` / `P`), terkunci read-only, dan teks status di bawahnya menampilkan *"Rekening otomatis sesuai perusahaan order (...)"*.
     - Coba centang 2 nota dari perusahaan berbeda (`PHL` + `WTMS`) → pastikan muncul peringatan blokir.
     - Proses bayar DP / lunas → cek cetak PDF Nota tetap menampilkan rekening tujuan vendor, sementara mutasi & riwayat pembayaran tercatat dari rekening internal perusahaan.
