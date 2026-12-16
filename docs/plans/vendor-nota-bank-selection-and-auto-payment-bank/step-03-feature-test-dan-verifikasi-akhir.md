# Step 03: Feature Test End-to-End & Verifikasi Akhir

- **Plan Utama:** [vendor-nota-bank-selection-and-auto-payment-bank.md](../vendor-nota-bank-selection-and-auto-payment-bank.md)
- **Prasyarat:** [Step 01](./step-01-buka-pilihan-bank-generate-nota.md), [Step 02](./step-02-perbaiki-bank-otomatis-pembayaran-dan-preservasi-bank-nota.md)
- **Status:** `done`

## Tujuan Langkah

Menambahkan feature test otomatis untuk memastikan seluruh aturan pemilihan bank pada Generate Nota dan auto-select/validasi sumber dana pada Pembayaran Vendor terlindungi dari regresi, serta menjalankan seluruh rangkaian validasi akhir.

## Daftar File yang Disentuh

- `[NEW]` `tests/Feature/VendorNotaAndPaymentBankTest.php`

## Action Checklist & Detail Perubahan

- [ ] **1. Buat `tests/Feature/VendorNotaAndPaymentBankTest.php` dengan skema in-memory SQLite (mengikuti pola `VendorInternalCompanyInvoiceTest.php`)**
  - Seed 3 perusahaan (`PHL`, `WTMS`, `P`), 3 rekening internal (`PT PUTRI HOKI LOGISTIK`, `PT WIJAYA TRANS MAKMUR SEJAHTERA`, `HENDRI WIJAYA` dengan `rekening_type = 'internal'`), dan minimal 1 rekening eksternal vendor (mis. `Wiwin Wahyudi` dengan `rekening_type = 'external'`).
  - Uji skenario berikut:
    1. `test_generate_nota_allows_selecting_vendor_external_bank_and_prints_it_on_pdf`:
       - `assignNota()` dengan rekening eksternal vendor (`Wiwin Wahyudi`) berhasil untuk order `P` / `PHL`.
       - `vendor_payment.user_bank_code` tersimpan ke rekening eksternal vendor.
       - Template PDF Nota (`pribadi-multi` / `general-phl-multi`) menampilkan *"Pembayaran ke Rek :"* dengan nama & nomor rekening vendor.
    2. `test_payment_preserves_nota_destination_bank_and_records_internal_fund_source`:
       - Bayar DP lalu pelunasan memakai rekening internal sesuai perusahaan (`HENDRI WIJAYA` untuk `P`, `PT PUTRI HOKI LOGISTIK` untuk `PHL`).
       - `vendor_payment_history.user_bank_code`, `vendor_payment_batch.user_bank_code`, dan `mutation.userBankCode` tercatat pada rekening internal perusahaan.
       - `vendor_payment.user_bank_code` **tetap** pada rekening eksternal vendor (tidak tertimpa).
    3. `test_cancel_payment_preserves_nota_destination_bank`:
       - Batalkan pembayaran via `cancelPayment()`.
       - Status nota kembali `pending`, mutasi & saldo bank internal dikembalikan, dan `vendor_payment.user_bank_code` **tetap** berisi rekening eksternal vendor (tidak berubah menjadi `NULL`).
    4. `test_payment_rejects_mixed_company_notas_in_single_batch`:
       - Kirim batch pembayaran berisi 1 nota `PHL` + 1 nota `WTMS` → ditolak dengan `DomainException` kode 422.
    5. `test_payment_rejects_wrong_or_external_fund_source_bank`:
       - Bayar nota `PHL` memakai rekening eksternal vendor (`Wiwin Wahyudi`) atau memakai rekening internal perusahaan lain (`HENDRI WIJAYA`) → ditolak dengan `DomainException` kode 422.
    6. `test_waiting_view_keeps_nota_bank_select_unlocked_and_unpaid_script_locks_payment_bank`:
       - Pastikan `resources/views/vendor/order/waiting.blade.php` tidak mengunci `#notaUserBankCode` dengan `disabled`, sedangkan `unpaid-payment-script.blade.php` tetap mengunci `#userBankCode` berdasarkan `COMPANY_BANK_BY_FORMAT` + `normalizeOrderFormat`.

- [ ] **2. Jalankan rangkaian verifikasi akhir**
  - Jalankan seluruh test suite terkait Vendor.
  - Jalankan Laravel Pint untuk code style.
  - Perbarui status seluruh step pada `docs/plans/vendor-nota-bank-selection-and-auto-payment-bank.md` dan setiap file step menjadi `done` saat eksekusi selesai.

## Kriteria Selesai & Verifikasi Langkah

```bash
php artisan test --filter="VendorNotaAndPaymentBankTest|VendorInternalCompanyInvoiceTest|VendorFilterAndExportTest|NotReturnDoVendorNotaSyncTest"
vendor/bin/pint --dirty --test
```

Semua test wajib lulus (`PASS`) tanpa error maupun warning baru, dan Pint bersih.
