# Step 02: Service Laporan Pajak Pabrik Tergrouping

- **Plan Utama:** [laporan-pajak-tergrouping.md](../laporan-pajak-tergrouping.md)
- **Prasyarat:** [Step 01](./step-01-menu-migration-seeder-dan-sidebar.md)
- **Status:** `done`

## Tujuan Langkah

Membangun `App\Services\Report\FactoryTaxReportService` sebagai *single source of truth* untuk seluruh query, grouping per nomor, agregasi KPI, pengambilan detail expand row, pencarian global multi-term, dan penyediaan data export (Excel & PDF) pada **Laporan Pajak Pabrik** (tab Faktur Pajak & tab Bukti Potong).

## Daftar File yang Disentuh

- `[NEW]` `app/Services/Report/FactoryTaxReportService.php`

## Action Checklist & Detail Perubahan

- [x] **Buat `app/Services/Report/FactoryTaxReportService.php`** dengan konstanta rumus yang konsisten terhadap `FactoryTaxController`:
  - Pakai `FactoryTaxController::ADDRESS_EXPR`, `FactoryTaxController::DPP_EXPR`, `FactoryTaxController::DPP_LAIN_EXPR`, `FactoryTaxController::PPN_EXPR`, dan `FactoryTaxController::formatOrderDateRange()`.

- [x] **Implementasikan metode publik utama**:
  - `fakturGroups(array $filters, ?string $search = null): Collection`
  - `fakturDetail(string $number, array $filters): ?array`
  - `fakturGroupsWithDetails(array $filters): Collection` (untuk Export Excel & PDF ter-grouping)
  - `bupotGroups(array $filters, ?string $search = null): Collection`
  - `bupotDetail(string $number, array $filters): ?array`
  - `bupotGroupsWithDetails(array $filters): Collection` (untuk Export Excel & PDF ter-grouping)
  - `computeStats(Collection $groups, string $tab): array`

- [x] **Rancangan query & grouping Tab Faktur Pajak (`faktur`)**:
  - Query baris mentah dari `invoice` (`whereNull('invoice.deleted_at')`) dengan `TRIM(COALESCE(invoice.tax_invoice_number, '')) <> ''`, `leftJoin('customer')`, `leftJoinSub($orderAggSub, 'inv_ord')`, `leftJoinSub($paymentAggSub, 'inv_pay')`.
  - Terapkan filter **sebelum grouping**:
    - `customerCode` → `invoice.customerCode = ?`
    - `startDate` → `whereDate('invoice.invoiceDate', '>=', $startDate)`
    - `endDate` → `whereDate('invoice.invoiceDate', '<=', $endDate)`
  - Hitung peta `allCountsByKey` (jumlah total invoice aktif per `LOWER(TRIM(tax_invoice_number))` tanpa filter tanggal/pabrik) **hanya bila** ada filter aktif, untuk menghasilkan `out_of_filter_count = max(0, $totalInDb - $filteredCount)`.
  - Group di PHP berdasarkan kunci normalisasi `mb_strtolower(trim($row->tax_invoice_number))`:
    - `number` (nomor tampilan dari `trim($row->tax_invoice_number)` baris pertama).
    - `customers` (daftar nama unik) & `customer_names`, `is_multi_party` (`count($customers) > 1`).
    - `npwps` (daftar NPWP unik) & `npwp_display`.
    - `min_date`, `max_date`, `date_range` (`dd-mm-yyyy` atau `dd-mm-yyyy s/d dd-mm-yyyy`).
    - `invoice_count` = jumlah baris invoice di grup.
    - `total_tonase`, `total_dpp`, `total_dpp_lain` (`SUM(ROUND(dpp * 11 / 12, 2))`), `total_ppn` (`SUM(ROUND(dpp_lain * 0.12, 2))`).
    - `files`: kumpulkan file unik dari baris yang `filled($row->tax_invoice_file_name)` → `['file_name', 'url' => route('report.factory-tax.faktur-file', $row->id), 'label' => $row->invoiceNumber ?: $row->code]`.
    - `file_count`, `has_file` (`$fileCount > 0`), `is_multi_file` (`$fileCount > 1`), `file_status_label` (`$hasFile ? 'Ada File' : 'Belum Upload'`).
    - `invoice_numbers`: array nomor invoice di dalam grup (untuk pencarian global).
    - `out_of_filter_count`: selisih terhadap total DB.
  - Terapkan filter `fileStatus` (`has_file` / `no_file`) pada level grup.
  - Urutkan default berdasarkan `max_date DESC`, lalu `number ASC`.

- [x] **Rancangan query & grouping Tab Bukti Potong (`bupot`) + Legacy + Anti-*Double-Counting***:
  - **Sumber 1 (terstruktur)**: query semua `tax_deduction` (`td`, `deleted_at IS NULL`) dengan `TRIM(COALESCE(td.withholding_tax_number, '')) <> ''`:
    - Filter sebelum grouping: `startDate`/`endDate` pada `td.withholding_tax_date`; `customerCode` pada `COALESCE(invoice.customerCode, td.customerCode)` (atau ambil header + detail yang lolos filter).
    - Ambil seluruh baris detail aktif (`tax_deduction_detail` `tdd` join `invoice`, `customer`, `inv_ord`, `inv_pay`) yang terkait.
    - Hitung PPh per header `td`:
      - Jika ada minimal 1 detail dengan `tdd.pph_amount !== null`: tiap baris detail pakai `(float) ($tdd->pph_amount ?? 0)`, dan total PPh header = jumlah `pph_amount` baris detail yang lolos filter.
      - Jika **semua** detail header tersebut memiliki `tdd.pph_amount === null` (atau header tanpa detail): setiap baris detail ditandai `pph_from_header = true` (`pph_amount = null`), dan total PPh header dihitung **1 kali** sebesar `(float) ($td->withholding_tax_amount ?? 0)` (tidak dikali jumlah invoice).
  - **Sumber 2 (legacy)**: query `invoice` (`deleted_at IS NULL`) dengan `TRIM(COALESCE(invoice.withholding_tax_number, '')) <> ''` dan `NOT EXISTS` record aktif di `tax_deduction_detail` yang menunjuk ke `tax_deduction` aktif.
    - Filter sebelum grouping: `customerCode` pada `invoice.customerCode`; `startDate`/`endDate` pada `invoice.withholding_tax_date`.
    - Tandai `source = 'legacy'`, `file_name = null`, `pph_amount = (float) ($invoice->withholding_tax_amount ?? 0)`.
  - Gabungkan Sumber 1 & Sumber 2 lalu group murni berdasarkan `mb_strtolower(trim($withholdingNumber))`:
    - Kumpulkan `customers` unik, `npwps` unik, `is_multi_party`, rentang `withholding_tax_date` (`min_date`..`max_date`), `invoice_count` (jumlah invoice unik di grup), `total_dpp`, `total_pph` (jumlah kontribusi PPh per header + baris legacy, bebas *double-count*), `files` unik dari `td.file_name` (`url => route('report.tax-deduction.file', $td->id)`), `has_legacy` (flag bila grup memiliki item legacy), `has_header_only_pph` (flag untuk catatan di sub-tabel detail), `out_of_filter_count`.
  - Terapkan filter `fileStatus` (`has_file` / `no_file`) pada level grup.
  - Urutkan default berdasarkan `max_date DESC`, lalu `number ASC`.

- [x] **Implementasikan pencarian global multi-term (`applySearch`)** sesuai standar `datatable-search-standard`:
  - Pisahkan keyword berdasarkan spasi (`preg_split('/\s+/', trim($search))`), semua token wajib cocok (`AND`).
  - Setiap token cocok bila ditemukan (case-insensitive) pada salah satu:
    - Nomor faktur / bukti potong
    - Nama pabrik / NPWP
    - Nomor invoice di dalam grup (`invoice_numbers`)
    - Rentang tanggal terformat (`dd-mm-yyyy`)
    - Angka terformat & angka mentah (jumlah invoice, tonase, DPP, DPP Lain, PPN / PPh) — normalisasi titik/koma/Rp agar pencarian `"1.500.000"` maupun `"1500000"` cocok
    - Status file (`"ada file"` vs `"belum upload"` — hati-hati multi-term: `"belum"` dan `"upload"` keduanya cocok hanya dengan grup `has_file === false`; `"ada"` dan `"file"` cocok hanya dengan grup `has_file === true`, kecuali kata `"file"` sendiri jika user mengetik `"ada file"` → pastikan mencocokkan string label lengkap `"ada file"` vs `"belum upload"`, sehingga `"belum"` tidak cocok ke `"ada file"` dan `"ada"` tidak cocok ke `"belum upload"`!)
    - Kata `"multi"` untuk grup multi-pabrik / multi-file, atau `"legacy"` untuk grup ber-item legacy.
  - Keyword yang tidak cocok dengan apa pun (mis. `'TIDAK-ADA'`) mengembalikan collection kosong.

- [x] **Implementasikan `computeStats(Collection $groups, string $tab): array`**:
  - Mengembalikan:
    - `group_count` (int)
    - `item_count` (int — total invoice)
    - `total_tonase` (float)
    - `total_dpp` (float)
    - `total_dpp_lain` (float — untuk `faktur`)
    - `total_ppn` (float — untuk `faktur`)
    - `total_pph` (float — untuk `bupot`)
    - `with_file_count` (int)
    - `without_file_count` (int)

## Kriteria Selesai & Verifikasi Langkah

- Jalankan `php -l app/Services/Report/FactoryTaxReportService.php`.
- Pastikan tidak ada duplikasi konstanta SQL yang menyimpang dari `FactoryTaxController`.
- Pastikan tidak ada risiko N+1 query saat membangun daftar grup (detail diambil dalam 1–2 batch query, bukan query di dalam loop).
