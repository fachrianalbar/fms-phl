# Plan Utama: Laporan Pajak Pabrik & Vendor Tergrouping (Faktur Pajak & Bukti Potong)

## Goal Description

Membangun dua halaman laporan pajak baru yang sifatnya **read-only** di bawah menu **Laporan** (`parentCode = 'REPORT'`) bersumber dari data pajak yang diinput di menu **Pajak** (`report/factory-tax` dan `report/vendor-tax`):

1. **Laporan Pajak Pabrik** (`report/factory-tax-report`, kode menu `REPORT_FACTORY_TAX`)
2. **Laporan Pajak Vendor** (`report/vendor-tax-report`, kode menu `REPORT_VENDOR_TAX`)

Masing-masing laporan memiliki **2 tab** — **Faktur Pajak** (default aktif) dan **Bukti Potong** — yang **dikelompokkan murni berdasarkan nomor dokumen** (`TRIM(tax_invoice_number)` dan `TRIM(withholding_tax_number)`), lengkap dengan:
- **KPI summary cards** di atas tabel yang otomatis mengikuti filter & pencarian aktif.
- **Expandable child row (accordion)** di dalam DataTables untuk memuat sub-tabel rincian invoice/nota dalam grup via AJAX.
- **Badge status dokumen** (`Ada File` / `Belum Upload`), filter status file, dukungan multi-file & multi-pabrik/vendor dalam satu nomor, serta penanda bila ada invoice/nota lain dengan nomor yang sama di luar periode filter.
- **Fallback data bukti potong lama (legacy)** di kolom `invoice.withholding_tax_*` & `vendor_payment.withholding_tax_*` yang belum masuk tabel `tax_deduction` / `vendor_tax_deduction`, dengan mekanisme **anti-*double-counting*** nominal PPh header.
- **Export Excel & PDF ter-grouping** per tab (baris header grup diikuti baris detail invoice/nota di bawahnya) yang disinkronkan dengan filter & tab aktif.

```mermaid
flowchart TD
    A["Menu Pajak (Input Existing)<br/>report/factory-tax & report/vendor-tax"] --> B["Sumber Data DB<br/>invoice & vendor_payment (Faktur Pajak + Legacy Bupot)<br/>tax_deduction & vendor_tax_deduction (+ detail)"]
    B --> C["Service Layer<br/>FactoryTaxReportService & VendorTaxReportService"]
    C --> D["Filter Sebelum Grouping<br/>Pabrik/Vendor & Periode Tanggal<br/>(Faktur: tgl invoice/nota | Bupot: withholding_tax_date)"]
    D --> E["Grouping per Nomor<br/>TRIM(tax_invoice_number) / TRIM(withholding_tax_number)<br/>+ Hitung KPI, Status File, Multi-Party/File, Out-of-Filter"]
    E --> F["Tab Faktur Pajak & Tab Bukti Potong<br/>report/factory-tax-report & report/vendor-tax-report"]
    F --> G["DataTables + KPI Cards"]
    F --> H["Expand Row (+) -> AJAX Detail<br/>?number=...&filters..."]
    F --> I["Export Excel & PDF Ter-grouping<br/>Header Grup + Detail Invoice/Nota"]
```

---

## User Review Required & Open Questions

Seluruh keputusan desain utama sudah diklarifikasi melalui sesi `/grill-me`. Mohon konfirmasi poin teknis berikut sebelum eksekusi dimulai:

> [!IMPORTANT]
> **Kode Menu Baru & Sinkronisasi Seeder**
> Kode menu `FACTORY_TAX_REPORT` dan `VENDOR_TAX_REPORT` sudah dipakai oleh dua menu input di bawah parent `TAX` (`Potongan Pajak Pabrik` & `Potongan Pajak Vendor`). Oleh karena itu, dua menu laporan baru di bawah `REPORT` akan memakai kode `REPORT_FACTORY_TAX` dan `REPORT_VENDOR_TAX`, serta ikut didaftarkan di `MenuSeeder.php` dan `RoleMenuSeeder.php` agar tidak terhapus saat seeder dijalankan ulang.

> [!IMPORTANT]
> **Perhitungan PPh Anti-*Double-Counting***
> Pada `tax_deduction` / `vendor_tax_deduction`, apabila satu dokumen bukti potong mencakup beberapa invoice/nota dengan `pph_amount` detail terisi, total PPh grup menjumlahkan `pph_amount` per detail. Apabila seluruh baris detail pada satu header memiliki `pph_amount = NULL` (input lama level header), nominal `withholding_tax_amount` header dihitung **tepat 1 kali per header** (bukan per baris detail).

> [!NOTE]
> **Parameter Nomor Grup via Query String**
> Karena No Faktur Pajak / No Bukti Potong dapat mengandung tanda `/` (mis. `BP/2026/12/001`), endpoint detail expand mengirimkan nomor lewat query string `?number=...` (bukan path parameter) agar aman terhadap karakter khusus dan slash.

---

## Daftar & Tautan Action Step-by-Step

| Step | Judul | Target File Utama | Status | Action File |
| :---: | :--- | :--- | :---: | :--- |
| 01 | Migration Menu, Seeder, Role Akses & Icon Sidebar | `2026_12_19_113000_add_grouped_tax_report_menus.php`, `MenuSeeder.php`, `RoleMenuSeeder.php`, `sidebar.blade.php` | `done` | [step-01-menu-migration-seeder-dan-sidebar.md](./laporan-pajak-tergrouping/step-01-menu-migration-seeder-dan-sidebar.md) |
| 02 | Service Laporan Pajak Pabrik Tergrouping | `app/Services/Report/FactoryTaxReportService.php` | `done` | [step-02-service-laporan-pajak-pabrik.md](./laporan-pajak-tergrouping/step-02-service-laporan-pajak-pabrik.md) |
| 03 | Service Laporan Pajak Vendor Tergrouping | `app/Services/Report/VendorTaxReportService.php` | `done` | [step-03-service-laporan-pajak-vendor.md](./laporan-pajak-tergrouping/step-03-service-laporan-pajak-vendor.md) |
| 04 | Controller & Routes Laporan Pajak Baru | `FactoryTaxReportController.php`, `VendorTaxReportController.php`, `routes/report.php` | `done` | [step-04-controller-dan-routes.md](./laporan-pajak-tergrouping/step-04-controller-dan-routes.md) |
| 05 | View UI Tabs, Filter Card, KPI & Expand Detail | `tax-report-style.blade.php`, `factory-tax-report/index.blade.php`, `vendor-tax-report/index.blade.php` | `done` | [step-05-view-ui-tabs-kpi-dan-expand-detail.md](./laporan-pajak-tergrouping/step-05-view-ui-tabs-kpi-dan-expand-detail.md) |
| 06 | Export Excel & PDF Ter-grouping (Pabrik & Vendor) | `FactoryTaxGroupedReportExport.php`, `VendorTaxGroupedReportExport.php`, 4 template PDF | `done` | [step-06-export-excel-dan-pdf-tergrouping.md](./laporan-pajak-tergrouping/step-06-export-excel-dan-pdf-tergrouping.md) |
| 07 | Feature Test End-to-End, Code Style & Verifikasi Akhir | `tests/Feature/Report/GroupedTaxReportsTest.php` | `done` | [step-07-feature-test-dan-verifikasi-akhir.md](./laporan-pajak-tergrouping/step-07-feature-test-dan-verifikasi-akhir.md) |

---

## Verification Plan (Akhir)

1. **Migration Check:** Jalankan `php artisan migrate` dan pastikan menu `REPORT_FACTORY_TAX` & `REPORT_VENDOR_TAX` muncul di bawah `REPORT` dengan akses `role_menu` yang benar.
2. **Syntax & Route Check:** Jalankan `php -l` pada seluruh file PHP baru/diubah dan `php artisan route:list --path=report`.
3. **Automated Tests:**
   ```bash
   php artisan test --filter="GroupedTaxReportsTest|CompleteReportsTest"
   ```
4. **Code Style:** Jalankan `vendor/bin/pint --dirty --test` (atau `vendor/bin/pint --dirty`).
5. **Verifikasi Manual di Browser (Light Mode & Dark Mode):**
   - Buka menu **Laporan → Laporan Pajak Pabrik** (`/report/factory-tax-report`) dan **Laporan → Laporan Pajak Vendor** (`/report/vendor-tax-report`).
   - Pastikan tab **Faktur Pajak** (default) dan **Bukti Potong** berfungsi, filter card collapse 38px rapi di light & dark mode, KPI summary cards ter-update saat filter/search berubah.
   - Uji klik tombol `+` pada beberapa baris grup (termasuk nomor yang memiliki >1 invoice/nota, multi-file, atau mengandung karakter `/`) dan pastikan subtotal detail cocok 100% dengan baris grup.
   - Uji global search (No Faktur/Bupot, nama pabrik/vendor, NPWP, No Invoice/Nota di dalam grup, `"Ada File"`, `"Belum Upload"`, dan keyword tak ada).
   - Uji Export Excel & PDF di kedua tab dan pastikan format ter-grouping (header grup + detail invoice/nota + GRAND TOTAL) mengikuti filter aktif.
