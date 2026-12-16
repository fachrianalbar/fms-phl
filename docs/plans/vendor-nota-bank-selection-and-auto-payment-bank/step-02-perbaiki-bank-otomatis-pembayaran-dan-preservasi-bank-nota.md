# Step 02: Perbaiki Bank Otomatis Pembayaran & Preservasi Bank Nota

- **Plan Utama:** [vendor-nota-bank-selection-and-auto-payment-bank.md](../vendor-nota-bank-selection-and-auto-payment-bank.md)
- **Prasyarat:** [Step 01](./step-01-buka-pilihan-bank-generate-nota.md)
- **Status:** `done`

## Tujuan Langkah

1. Memastikan mekanisme **sumber dana otomatis & terkunci** saat membayar nota di `/vendor/invoice/unpaid` dan `/vendor/invoice/partial` bekerja akurat tanpa bug teks status tertimpa, tanpa stale `disabled`, dan mendukung alias format `'WT'` → `'WTMS'`.
2. Menegakkan validasi server-side di `VendorPaymentService::store()` agar 1 batch pembayaran tidak mencampur perusahaan berbeda dan menggunakan rekening sumber dana internal yang sesuai perusahaan order.
3. Menjaga `vendor_payment.user_bank_code` agar tetap menyimpan rekening tujuan nota (tidak tertimpa saat bayar dan tidak jadi `NULL` saat batal bayar).

## Daftar File yang Disentuh

- `[MODIFY]` `app/Http/Controllers/Bank/UserBankController.php`
- `[MODIFY]` `resources/views/vendor/invoice/partials/unpaid-payment-script.blade.php`
- `[MODIFY]` `resources/views/vendor/invoice/unpaid.blade.php`
- `[MODIFY]` `app/Services/Finance/VendorPaymentService.php`

## Action Checklist & Detail Perubahan

- [ ] **1. Sertakan `rekening_type` pada response `UserBankController::getCompanyBanks()`**
  - File: `app/Http/Controllers/Bank/UserBankController.php` (sekitar baris 285–292).
  - Tambahkan key `'rekening_type' => strtolower(trim((string) ($bank->rekening_type ?? '')))` ke array item agar frontend dapat memastikan pilihan otomatis selalu mengutamakan rekening internal.

- [ ] **2. Perbaiki auto-select, status teks, dan normalisasi format di `resources/views/vendor/invoice/partials/unpaid-payment-script.blade.php`**
  - Tambahkan helper normalisasi format perusahaan agar `'WT'` dan `'WTMS'` konsisten dengan backend:
    ```javascript
    function normalizeOrderFormat(format) {
        const normalized = String(format || '').toUpperCase().trim();
        return normalized === 'WT' ? 'WTMS' : normalized;
    }
    ```
  - Gunakan `normalizeOrderFormat(...)` pada `readPaymentCheckbox()`, `autoSelectPaymentBank()`, dan validasi campuran perusahaan `selectedFormats` di `#openPaymentModalBtn`.
  - Simpan `option.dataset.rekeningType = String(bank.rekening_type || '').toLowerCase().trim();` saat memuat opsi `#userBankCode`.
  - Di `findBankOptionByAccountName(selectEl, accountName)`: prioritaskan opsi dengan `rekeningType === 'internal'` (fallback ke match nama persis bila `rekeningType` kosong).
  - Tambah variabel state `let paymentBankLockedFormat = '';`.
  - Perbaiki `autoSelectPaymentBank()`:
    - Reset `paymentBankLocked = false; paymentBankLockedFormat = '';`.
    - Jika `formats.length === 1 && COMPANY_BANK_BY_FORMAT[formats[0]]` dan `code !== ''`:
      - Set `bankSelect.val(code)`, `paymentBankLocked = true`, `paymentBankLockedFormat = formats[0]`, `bankSelect.prop('disabled', true).trigger('change')`.
    - Selain itu: pastikan `bankSelect.prop('disabled', false).trigger('change')` agar dropdown tidak macet terkunci dari modal sebelumnya.
  - Perbaiki `loadBankData()`:
    - Jangan timpa status teks setelah `autoSelectPaymentBank()`! Hanya tampilkan `response.length + ' rekening tersedia.'` bila `!paymentBankLocked`.
  - Perbaiki `updatePaymentSummary()` (sekitar baris 436–446):
    - Jika `bankSelected && paymentBankLocked`: tampilkan `'Rekening otomatis sesuai perusahaan order (' + paymentBankLockedFormat + ').'` dengan `text-success`.
    - Jika `bankSelected && !paymentBankLocked`: tampilkan `'Rekening siap digunakan.'` dengan `text-success`.
  - Perbaiki `#openPaymentModalBtn` (sekitar baris 902–915):
    - Reset `paymentBankLocked = false; paymentBankLockedFormat = '';` sebelum `setPaymentSubmitting(false)` dan `loadBankData(false)`.

- [ ] **3. Hapus inisialisasi Select2 duplikat di `resources/views/vendor/invoice/unpaid.blade.php`**
  - File: `resources/views/vendor/invoice/unpaid.blade.php` (sekitar baris 738–749).
  - `#userBankCode` dan `#notaUserBankCode` sudah diinisialisasi di `unpaid-payment-script.blade.php` (baris 805–815). Menghapus blok duplikat mencegah Select2 di-reinit dan mengembalikan state `disabled`/event yang tak terduga.

- [ ] **4. Validasi server-side & preservasi `vendor_payment.user_bank_code` di `app/Services/Finance/VendorPaymentService.php`**
  - Tambahkan konstanta & helper privat pemetaan perusahaan → nama rekening internal:
    ```php
    private const COMPANY_FUND_SOURCE_BANK_BY_FORMAT = [
        'PHL' => 'PT PUTRI HOKI LOGISTIK',
        'WTMS' => 'PT WIJAYA TRANS MAKMUR SEJAHTERA',
        'P' => 'HENDRI WIJAYA',
    ];

    private function normalizeCompanyFormat(?string $format): string
    {
        $normalized = strtoupper(trim((string) $format));

        return $normalized === 'WT' ? 'WTMS' : $normalized;
    }
    ```
  - Di `store()` (setelah load `$vendorPayments` dan cek `isEligibleVendorOrder`, sebelum `$batchCode`):
    1. Kumpulkan format perusahaan unik dari seluruh `$vendorPayments` menggunakan `normalizeCompanyFormat($vp->order?->customer?->company?->format)`.
    2. Jika jumlah format unik `> 1`: lempar `DomainException('Nota yang dipilih berasal dari perusahaan berbeda (...). Satu pembayaran hanya dapat memakai satu rekening sumber dana, silakan bayar terpisah per perusahaan.', 422)`.
    3. Jika format tunggal ada di `COMPANY_FUND_SOURCE_BANK_BY_FORMAT`:
       - Cek apakah rekening sumber dana internal yang cocok (nama `accountName` match case-insensitive, `type = 2`, dan jika `rekening_type` ada maka `'internal'`) tersedia di tabel `user_bank`.
       - Bila tersedia, pastikan `$userBank->code` sama dengan rekening internal tersebut (atau memiliki `accountName` & `rekening_type` yang sesuai); bila tidak cocok, lempar `DomainException('Rekening sumber dana harus menggunakan rekening internal perusahaan '.$expectedBankName.' untuk nota '.$format.'.', 422)`.
  - Di `store()` (baris 777–785): hapus `'user_bank_code' => $userBank->code,` dari `$vendorPayment->update([...])` dengan komentar jelas (mengikuti `DirectPaymentService.php:1704`):
    ```php
    // user_bank_code pada vendor_payment menyimpan rekening tujuan nota (cetak PDF)
    // sehingga TIDAK ditimpa saat pembayaran; sumber dana hidup di history, batch & mutation.
    $vendorPayment->update([
        'date' => $request->date,
        'code' => $batchCode,
        'description' => $request->description,
        'paid_amount' => $newPaidAmount,
        'remaining_amount' => $newRemainingAmount,
        'payment_status' => $paymentStatus,
    ]);
    ```
  - Di `cancelPayment()` (baris 1122–1130): hapus `'user_bank_code' => $lastHistory?->user_bank_code,` dari `$payment->update([...])` agar pembatalan pembayaran tidak mengosongkan rekening tujuan nota.
  - Di `assignNota()` (baris 1218): perjelas pesan exception menjadi `'Rekening tujuan pembayaran nota tidak valid.'`.

## Kriteria Selesai & Verifikasi Langkah

- Syntax check lolos:
  ```bash
  php -l app/Http/Controllers/Bank/UserBankController.php
  php -l app/Services/Finance/VendorPaymentService.php
  php artisan view:clear && php artisan view:cache
  ```
- Seluruh test lama tetap hijau:
  ```bash
  php artisan test --filter="VendorInternalCompanyInvoiceTest|VendorFilterAndExportTest|NotReturnDoVendorNotaSyncTest"
  ```
