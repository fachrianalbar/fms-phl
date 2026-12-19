# Step 03: Service Laporan Pajak Vendor Tergrouping

- **Plan Utama:** [laporan-pajak-tergrouping.md](../laporan-pajak-tergrouping.md)
- **Prasyarat:** [Step 02](./step-02-service-laporan-pajak-pabrik.md)
- **Status:** `done`

## Tujuan Langkah

Membangun `App\Services\Report\VendorTaxReportService` sebagai *single source of truth* untuk seluruh query, grouping per nomor, agregasi KPI, detail expand row, pencarian global multi-term, dan penyediaan data export pada **Laporan Pajak Vendor** (tab Faktur Pajak & tab Bukti Potong).

## Daftar File yang Disentuh

- `[NEW]` `app/Services/Report/VendorTaxReportService.php`

## Action Checklist & Detail Perubahan

- [x] **Buat `app/Services/Report/VendorTaxReportService.php`** dengan konstanta yang konsisten terhadap `VendorTaxController`:
  - Pakai `VendorTaxController::NOTA_DATE_EXPR`, `VendorTaxController::NOTA_NUMBER_EXPR`, `VendorTaxController::OA_EXPR`.
  - Pertahankan collation join `vendor_payment_history` (`COLLATE utf8mb4_unicode_ci`) sebagaimana `VendorTaxController::filteredQuery()` agar tidak terjadi error *Illegal mix of collations*.

- [x] **Implementasikan metode publik utama (simetris dengan `FactoryTaxReportService`)**:
  - `fakturGroups(array $filters, ?string $search = null): Collection`
  - `fakturDetail(string $number, array $filters): ?array`
  - `fakturGroupsWithDetails(array $filters): Collection`
  - `bupotGroups(array $filters, ?string $search = null): Collection`
  - `bupotDetail(string $number, array $filters): ?array`
  - `bupotGroupsWithDetails(array $filters): Collection`
  - `computeStats(Collection $groups, string $tab): array`

- [x] **Rancangan query & grouping Tab Faktur Pajak Vendor (`faktur`)**:
  - Basis `vendor_payment` (`whereNull('vendor_payment.deleted_at')`) dengan `TRIM(COALESCE(vendor_payment.tax_invoice_number, '')) <> ''`, `leftJoin('order')`, `leftJoin('fleet')`, `leftJoin('fleet_company')`, `leftJoin('material')`, `leftJoinSub($latestPaymentSub, 'vph')`.
  - Filter **sebelum grouping**:
    - `fleetCompanyCode` → `fleet_company.code = ?`
    - `startDate` → `whereRaw('DATE('.VendorTaxController::NOTA_DATE_EXPR.') >= ?', [$startDate])`
    - `endDate` → `whereRaw('DATE('.VendorTaxController::NOTA_DATE_EXPR.') <= ?', [$endDate])`
  - Group murni berdasarkan `mb_strtolower(trim($row->tax_invoice_number))`:
    - `number`, `vendors` unik (`vendor_names`, `is_multi_party`), `npwps` unik (`npwp_display`), `min_date`/`max_date`/`date_range`, `nota_count`, `total_tonase`, `total_dpp` (**tanpa** DPP Lain & PPN sesuai keputusan).
    - `files` unik dari `vendor_payment.tax_invoice_file_name` (`url => route('report.vendor-tax.faktur-file', $row->id)`), `file_count`, `has_file`, `is_multi_file`, `file_status_label`.
    - `nota_numbers`, `out_of_filter_count`.
  - Terapkan filter `fileStatus` (`has_file` / `no_file`) pada level grup.

- [x] **Rancangan query & grouping Tab Bukti Potong Vendor (`bupot`) + Legacy + Anti-*Double-Counting***:
  - **Sumber 1 (terstruktur)**: `vendor_tax_deduction` (`vtd`) + `vendor_tax_deduction_detail` (`vtdd`) -> `vendor_payment` -> `order` -> `fleet` -> `fleet_company` -> `material` + `vph`.
    - Filter sebelum grouping: `fleetCompanyCode` pada `COALESCE(fleet_company.code, vtd.fleetCompanyCode)`; `startDate`/`endDate` pada `vtd.withholding_tax_date`.
    - Terapkan aturan anti-*double-counting* yang sama persis dengan `FactoryTaxReportService`: gunakan `vtdd.pph_amount` per nota bila ada yang terisi; bila semua detail header `NULL` (atau header tanpa detail), hitung `vtd.withholding_tax_amount` tepat 1 kali per header.
    - URL file: `route('report.vendor-tax-deduction.file', $vtd->id)`.
  - **Sumber 2 (legacy)**: `vendor_payment` (`deleted_at IS NULL`) dengan `TRIM(COALESCE(vendor_payment.withholding_tax_number, '')) <> ''` dan `NOT EXISTS` di `vendor_tax_deduction_detail` yang terkait ke `vendor_tax_deduction` aktif.
    - Filter sebelum grouping: `fleetCompanyCode` pada `fleet_company.code`; `startDate`/`endDate` pada `vendor_payment.withholding_tax_date`.
    - Tandai `source = 'legacy'`, `file_name = null`, `pph_amount = (float) ($row->withholding_tax_amount ?? 0)`.
  - Gabungkan Sumber 1 & Sumber 2, group berdasarkan `mb_strtolower(trim($withholdingNumber))`, hitung `vendors`, `npwps`, `date_range`, `nota_count`, `total_dpp`, `total_pph`, `files`, `has_legacy`, `has_header_only_pph`, `out_of_filter_count`.
  - Terapkan filter `fileStatus` (`has_file` / `no_file`) pada level grup.

- [x] **Implementasikan pencarian global multi-term (`applySearch`)** dan `computeStats()` dengan aturan identik terhadap `FactoryTaxReportService` (tanpa kolom DPP Lain/PPN, dan dengan `nota_numbers` + `vendor_names`).

## Kriteria Selesai & Verifikasi Langkah

- Jalankan `php -l app/Services/Report/VendorTaxReportService.php`.
- Pastikan collation join `vendor_payment_history` identik dengan `VendorTaxController`.
- Pastikan tidak ada query di dalam loop (N+1).
