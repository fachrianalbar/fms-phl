# Step 06: Export Excel & PDF Ter-grouping (Pabrik & Vendor)

- **Plan Utama:** [laporan-pajak-tergrouping.md](../laporan-pajak-tergrouping.md)
- **Prasyarat:** [Step 04](./step-04-controller-dan-routes.md)
- **Status:** `done`

## Tujuan Langkah

Menyediakan fitur **Export Excel** dan **Export PDF** untuk kedua halaman laporan pajak (masing-masing untuk tab Faktur Pajak dan tab Bukti Potong) dengan format **ter-grouping** — baris header grup diikuti baris detail invoice/nota di bawahnya — mengikuti filter yang sedang aktif.

## Daftar File yang Disentuh

- `[NEW]` `app/Exports/FactoryTaxGroupedReportExport.php`
- `[NEW]` `app/Exports/VendorTaxGroupedReportExport.php`
- `[NEW]` `resources/views/report/factory-tax-report/pdf/faktur.blade.php`
- `[NEW]` `resources/views/report/factory-tax-report/pdf/bupot.blade.php`
- `[NEW]` `resources/views/report/vendor-tax-report/pdf/faktur.blade.php`
- `[NEW]` `resources/views/report/vendor-tax-report/pdf/bupot.blade.php`

## Action Checklist & Detail Perubahan

- [x] **Buat `app/Exports/FactoryTaxGroupedReportExport.php`**:
  - Menerima `string $tab` (`'faktur'` | `'bupot'`) dan `array $filters` (`customerCode`, `fileStatus`, `startDate`, `endDate`).
  - Memanggil `FactoryTaxReportService::fakturGroupsWithDetails($filters)` atau `bupotGroupsWithDetails($filters)`.
  - Membangun baris datar terstruktur dengan penanda jenis baris (`group` vs `detail`) agar `AfterSheet` dapat menata gaya berbeda:
    - **Baris Heading (Row 1)**: latar `#4F46E5`, teks putih bold.
    - **Baris Header Grup**: latar `#EEF2FF`, teks bold — memuat Nomor Grup (`No Faktur Pajak` / `No Bukti Potong`), tanggal/periode, nama pabrik, NPWP, jumlah invoice, status dokumen (`Ada File (N)` / `Belum Upload`), total tonase, total DPP, (total DPP Lain & PPN untuk `faktur` / total PPh untuk `bupot`).
    - **Baris Detail di bawah grup**: kolom pertama `"  ↳ 1"`, `"  ↳ 2"`, dst. — memuat No Invoice, Tgl Invoice, Nama Pabrik, Tgl Pesanan, Jenis Muatan, Tonase, OA (untuk faktur) / No Faktur Pajak (untuk bupot), DPP, (DPP Lain & PPN / Nominal PPh), Tgl Bayar.
    - **Baris GRAND TOTAL** di akhir: latar `#E2E8F0`, teks bold — total seluruh grup, invoice, tonase, DPP, (DPP Lain & PPN / PPh).
  - Gunakan `WithCustomValueBinder` (`DefaultValueBinder`) untuk memaksa kolom `No Faktur Pajak`, `No Bukti Potong`, `NPWP`, dan `No Invoice` disimpan sebagai `DataType::TYPE_STRING` agar tidak berubah menjadi notasi ilmiah di Excel.
  - Format angka konsisten (`#,##0.00` untuk tonase/DPP Lain/PPN, `#,##0` untuk OA/DPP/PPh).

- [x] **Buat `app/Exports/VendorTaxGroupedReportExport.php`**:
  - Pola simetris terhadap `FactoryTaxGroupedReportExport` memakai `VendorTaxReportService::fakturGroupsWithDetails()` / `bupotGroupsWithDetails()`.
  - Pada tab `faktur`: kolom tanpa DPP Lain & PPN (mengikuti `VendorTaxController`).
  - Pada tab `bupot`: menampilkan Total DPP & Total PPh Dipotong + rincian per nota.
  - Bind kolom `No Faktur Pajak`, `No Bukti Potong`, `NPWP`, dan `No Nota` sebagai `DataType::TYPE_STRING`.

- [x] **Buat 4 template PDF Mpdf (Landscape `[215, 330]`)**:
  - `resources/views/report/factory-tax-report/pdf/faktur.blade.php`
  - `resources/views/report/factory-tax-report/pdf/bupot.blade.php`
  - `resources/views/report/vendor-tax-report/pdf/faktur.blade.php`
  - `resources/views/report/vendor-tax-report/pdf/bupot.blade.php`
  - Setiap template memuat:
    - Header judul (`LAPORAN PAJAK PABRIK — FAKTUR PAJAK`, dst.).
    - Blok info filter aktif (Pabrik/Vendor, Status Dokumen, Periode).
    - Ringkasan singkat (Total Grup, Total Invoice/Nota, Total DPP, Total PPN/PPh, Belum Ada File).
    - Tabel ter-grouping: baris header grup dengan latar `#eef2ff` & bold diikuti baris-baris detail invoice/nota berindentasi di bawahnya, ditutup baris `GRAND TOTAL`.
    - Keempat template menangani kasus kosong (`@empty`) dengan rapi.

## Kriteria Selesai & Verifikasi Langkah

- Jalankan `php -l app/Exports/FactoryTaxGroupedReportExport.php app/Exports/VendorTaxGroupedReportExport.php`.
- Pastikan seluruh 4 route Excel & 4 route PDF merespons HTTP 200 dengan file `.xlsx` valid dan `Content-Type: application/pdf`.
