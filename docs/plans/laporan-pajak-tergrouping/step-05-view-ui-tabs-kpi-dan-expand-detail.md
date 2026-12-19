# Step 05: View UI Tabs, Filter Card, KPI & Expand Detail

- **Plan Utama:** [laporan-pajak-tergrouping.md](../laporan-pajak-tergrouping.md)
- **Prasyarat:** [Step 04](./step-04-controller-dan-routes.md)
- **Status:** `done`

## Tujuan Langkah

Membangun antarmuka halaman **Laporan Pajak Pabrik** dan **Laporan Pajak Vendor** yang patuh penuh terhadap standar `phl-table-design` (light mode + dark mode), memiliki 2 tab (`Faktur Pajak` & `Bukti Potong`), filter card collapse 38px per tab, KPI summary cards dinamis, DataTables server-side tanpa `searchable: false` pada kolom data, serta expandable child row (accordion) untuk melihat rincian invoice/nota di dalam grup.

## Daftar File yang Disentuh

- `[NEW]` `resources/views/report/partials/tax-report-style.blade.php`
- `[NEW]` `resources/views/report/factory-tax-report/index.blade.php`
- `[NEW]` `resources/views/report/vendor-tax-report/index.blade.php`

## Action Checklist & Detail Perubahan

- [x] **Buat `resources/views/report/partials/tax-report-style.blade.php`**:
  - Include `@include('report.partials.maintenance-report-style')` agar seluruh standar `.maintenance-report-table`, `.filter-card`, `.summary-card`, dan blok dark mode-nya langsung tersedia.
  - Tambahkan style ter-scope (light + `html[data-bs-theme="dark"]`) untuk:
    - `.tax-report-tabs` (pill/underline tab header rapi di dalam card body).
    - `.btn-expand-group` (tombol kotak kecil `28×28`, radius `7px`, ikon `mdi-plus` bertransisi menjadi `mdi-minus` saat terbuka).
    - `.tax-child-container` & `.tax-detail-table` (sub-tabel di dalam child row DataTables dengan border halus, header lembut, angka `tabular-nums text-end`, serta override dark mode memakai `var(--bs-secondary-bg)`, `var(--bs-tertiary-bg)`, `var(--bs-border-color)`, `var(--bs-body-color)`).
    - Jangan menulis `border ... !important` inline di elemen blade.

- [x] **Buat `resources/views/report/factory-tax-report/index.blade.php`**:
  - Extend `layouts.main` dengan `firstSegment => 'Laporan'`, `secondSegment => $title`.
  - **Card Header**: Judul `Laporan Pajak Pabrik`, deskripsi singkat, serta tombol `#export-excel` & `#export-pdf` (disinkronkan dinamis mengikuti tab aktif + filter tab aktif).
  - **Nav Tabs**:
    - Tab 1 (aktif default): `Faktur Pajak` (`#pane-faktur`)
    - Tab 2: `Bukti Potong` (`#pane-bupot`)
  - **Isi Tab Faktur Pajak (`#pane-faktur`)**:
    - `.filter-card` (collapse tertutup default, `#fakturFilterCollapse`, `#fakturFilterForm` sebagai `<div>`, bukan `<form>`):
      - `Pabrik` (Select2 `#fakturCustomerCode`), `Status Dokumen` (Select2 `#fakturFileStatus`: Semua / Ada File / Belum Upload), `Tgl Invoice Dari` (Flatpickr `#fakturStartDate`), `Tgl Invoice Sampai` (Flatpickr `#fakturEndDate`), tombol `.btn-filter-primary` (`#btnFakturFilter`) & `.btn-filter-reset` (`#btnFakturReset`).
    - 4 KPI summary cards (`col-xl-3 col-md-6`): Total No Faktur Pajak (+ jumlah invoice), Total DPP (+ DPP Lain), Total PPN (+ tonase), Belum Ada File (+ rasio Ada File).
    - Tabel `#dt-factory-faktur` (`.maintenance-report-table`):
      - Kolom: `expand` (`orderable: false, searchable: false`), `DT_RowIndex` (`orderable: false, searchable: false`), `tax_invoice_number`, `customer_names`, `npwps`, `invoice_date_range`, `invoice_count`, `total_tonase`, `total_dpp`, `total_dpp_lain`, `total_ppn`, `file_column`.
      - Semua kolom data tetap `searchable: true`!
  - **Isi Tab Bukti Potong (`#pane-bupot`)**:
    - `.filter-card` (collapse tertutup default, `#bupotFilterCollapse`, `#bupotFilterForm`):
      - `Pabrik` (`#bupotCustomerCode`), `Status Dokumen` (`#bupotFileStatus`), `Tgl Bukti Potong Dari` (`#bupotStartDate`), `Tgl Bukti Potong Sampai` (`#bupotEndDate`), tombol Terapkan & Reset.
    - 4 KPI summary cards: Total No Bukti Potong (+ jumlah invoice), Total DPP, Total PPh Dipotong, Belum Ada File (+ rasio Ada File).
    - Tabel `#dt-factory-bupot`:
      - Kolom: `expand`, `DT_RowIndex`, `withholding_tax_number`, `withholding_tax_date`, `customer_names`, `npwps`, `invoice_count`, `total_dpp`, `total_pph`, `file_column`.
  - **JavaScript behavior**:
    - Inisialisasi Select2 & Flatpickr 2-arah (`minDate`/`maxDate`) untuk kedua tab.
    - Tab `Faktur Pajak` langsung init DataTables saat ready; tab `Bukti Potong` lazy-init saat event `shown.bs.tab` pertama kali (dan `columns.adjust()` saat pindah tab kembali).
    - Event `xhr.dt` membaca `json.stats` untuk memperbarui angka KPI summary cards di tab terkait secara otomatis saat load, filter, reset, maupun pencarian global.
    - `syncExportUrls()` memperbarui `#export-excel` & `#export-pdf` berdasarkan tab aktif dan filter tab aktif saat init, saat pindah tab, saat Terapkan Filter, dan saat Reset Filter.
    - **Expandable child row handler**:
      - Klik tombol `.btn-expand-group`: jika `row.child.isShown()` → `row.child.hide()` dan ganti ikon ke `+`; jika belum → tampilkan state loading lalu `$.getJSON(detailUrl, { number, ...getTabFilters(tab) })`, render sub-tabel detail lengkap dengan escape HTML (mencegah XSS), banner catatan bila `out_of_filter_count > 0` atau `has_header_only_pph`, link preview PDF per baris/header, serta baris subtotal footer.

- [x] **Buat `resources/views/report/vendor-tax-report/index.blade.php`**:
  - Pola struktur, dark mode, filter card, KPI summary cards, lazy-init tab, sync export, dan expandable child row yang simetris dengan versi pabrik:
    - Filter `Vendor` (`#fakturVendorCode` / `#bupotVendorCode`), `Status Dokumen`, `Tgl Nota Dari/Sampai` (tab Faktur Pajak) & `Tgl Bukti Potong Dari/Sampai` (tab Bukti Potong).
    - Tab Faktur Pajak Vendor menampilkan kolom `No Faktur Pajak`, `Nama Vendor`, `NPWP`, `Periode Tgl Nota`, `Jml Nota`, `Total Tonase`, `Total DPP`, `Dokumen` (tanpa DPP Lain & PPN).
    - Tab Bukti Potong Vendor menampilkan kolom `No Bukti Potong`, `Tgl Bukti Potong`, `Nama Vendor`, `NPWP`, `Jml Nota`, `Total DPP`, `Total PPh Dipotong`, `Dokumen`.

## Kriteria Selesai & Verifikasi Langkah

- Pastikan Blade ter-render tanpa error sintaks (`php artisan view:clear` lalu akses/test route index).
- Verifikasi checklist `phl-table-design` §3 (panel collapse default tertutup, kontrol seragam 38px, blok `html[data-bs-theme="dark"]` lengkap, tidak ada `border ... !important` inline).
- Verifikasi tidak ada `'searchable' => false` pada kolom data apa pun.
