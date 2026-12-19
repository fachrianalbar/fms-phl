# Step 07: Feature Test End-to-End, Code Style & Verifikasi Akhir

- **Plan Utama:** [laporan-pajak-tergrouping.md](../laporan-pajak-tergrouping.md)
- **Prasyarat:** [Step 01](./step-01-menu-migration-seeder-dan-sidebar.md) s/d [Step 06](./step-06-export-excel-dan-pdf-tergrouping.md)
- **Status:** `done`

## Tujuan Langkah

Menulis feature test komprehensif yang mencakup seluruh aturan bisnis, edge case grouping, anti-*double-counting*, global search DataTable, endpoint detail AJAX, serta Export Excel & PDF untuk kedua laporan pajak baru, lalu menjalankan uji regresi dan pemeriksaan code style.

## Daftar File yang Disentuh

- `[NEW]` `tests/Feature/Report/GroupedTaxReportsTest.php`
- `[NEW]` `database/migrations/2026_12_19_114500_widen_vendor_tax_deduction_detail_payment_id.php` (perbaikan bug kolom eksisting `vendorPaymentId` dari `varchar(30)` ke `varchar(36)` agar sesuai UUID `vendor_payment.id`)

## Action Checklist & Detail Perubahan

- [x] **Buat `tests/Feature/Report/GroupedTaxReportsTest.php`** (`use DatabaseTransactions`):
  - `test_grouped_tax_report_menus_and_role_permissions_are_registered()`:
    - Verifikasi `REPORT_FACTORY_TAX` & `REPORT_VENDOR_TAX` terdaftar di bawah `REPORT` dengan URL & nama benar.
    - Verifikasi `FACTORY_TAX_REPORT` & `VENDOR_TAX_REPORT` tetap utuh di bawah `TAX`.
    - Verifikasi role yang punya akses menu input pajak ikut mendapat akses laporan pajak baru + parent `REPORT`.
  - `test_factory_and_vendor_tax_report_index_pages_return_200()`:
    - Akses `report.factory-tax-report.index` & `report.vendor-tax-report.index`, pastikan HTTP 200 dan memuat kedua tab (`Faktur Pajak`, `Bukti Potong`).
  - `test_factory_faktur_groups_by_trimmed_number_handles_multi_file_filter_and_out_of_range()`:
    - Buat 2 invoice dengan nomor faktur pajak sama (termasuk spasi ekstra di ujung) di tanggal berbeda, 1 invoice tanpa nomor faktur pajak (tidak boleh muncul), dan 1 invoice nomor lain tanpa file.
    - Uji datatable tab Faktur Pajak: 2 invoice tergabung jadi 1 grup dengan total DPP, DPP Lain, PPN, tonase, dan `invoice_count = 2`; `stats` KPI akurat.
    - Uji filter `fileStatus=has_file` dan `fileStatus=no_file`.
    - Uji filter tanggal yang hanya mencakup 1 dari 2 invoice: pastikan total grup & endpoint `detail/faktur?number=...` sinkron pada 1 invoice tersebut, dan `out_of_filter_count === 1`.
  - `test_factory_bupot_groups_structured_and_legacy_without_double_counting()`:
    - Buat 1 `tax_deduction` mencakup 2 invoice dengan `pph_amount` terisi di detail + 1 `tax_deduction` lain mencakup 2 invoice dengan `pph_amount = NULL` (nominal hanya di header `withholding_tax_amount`) + 1 invoice legacy (kolom `invoice.withholding_tax_number` tanpa record `tax_deduction`).
    - Verifikasi total PPh pada kasus header-only dihitung **tepat 1 kali** (tidak dikali 2).
    - Verifikasi baris legacy ikut tampil (tergabung bila nomor sama, atau grup sendiri bila nomor berbeda) dengan status `Belum Upload`.
    - Verifikasi endpoint `detail/bupot?number=...` berhasil untuk nomor yang mengandung `/` (mis. `BP/2026/12/001`).
  - `test_vendor_faktur_and_bupot_grouping_and_detail()`:
    - Skenario lengkap untuk Vendor (`vendor_payment` + `vendor_tax_deduction` + legacy `vendor_payment.withholding_tax_*`), pastikan tab Faktur Pajak Vendor menghitung DPP tanpa DPP Lain/PPN, dan tab Bukti Potong bebas *double-count*.
  - `test_datatable_global_search_covers_group_nested_numbers_and_status_badges()`:
    - Uji pencarian string nomor faktur/bupot, nama pabrik/vendor, NPWP, no invoice/nota di dalam grup, multi-term `"Belum Upload"` & `"Ada File"`, serta keyword tidak ada (`'TIDAK-ADA-XYZ'`) → 0 baris.
  - `test_grouped_excel_and_pdf_exports_succeed_for_all_tabs()`:
    - Uji ke-4 endpoint Excel (`factory-tax-report.excel` & `vendor-tax-report.excel` untuk `faktur` & `bupot`) → parse via `IOFactory::load()` dan verifikasi heading, nomor grup, baris detail, dan `GRAND TOTAL`.
    - Uji ke-4 endpoint PDF → HTTP 200 dengan `Content-Type: application/pdf`.

- [x] **Jalankan verifikasi lengkap**:
  - `php artisan test --filter="GroupedTaxReportsTest|CompleteReportsTest"`
  - `vendor/bin/pint --dirty --test` (dan `vendor/bin/pint --dirty` bila ada temuan)
  - Perbarui status semua step di `docs/plans/laporan-pajak-tergrouping.md` dan masing-masing file step menjadi `done`.

## Kriteria Selesai & Verifikasi Langkah

- Seluruh test di `GroupedTaxReportsTest` dan `CompleteReportsTest` **PASS** tanpa error/warning.
- `vendor/bin/pint --dirty --test` lolos tanpa pelanggaran formatting.
- Semua halaman diverifikasi rapi di mode terang & mode gelap.
