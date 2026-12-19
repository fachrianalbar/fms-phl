# Step 04: Controller & Routes Laporan Pajak Baru

- **Plan Utama:** [laporan-pajak-tergrouping.md](../laporan-pajak-tergrouping.md)
- **Prasyarat:** [Step 02](./step-02-service-laporan-pajak-pabrik.md), [Step 03](./step-03-service-laporan-pajak-vendor.md)
- **Status:** `done`

## Tujuan Langkah

Membuat dua controller read-only (`FactoryTaxReportController` dan `VendorTaxReportController`) yang menyajikan halaman index 2-tab, endpoint DataTables server-side per tab (termasuk payload `stats` KPI), endpoint AJAX detail child row, serta endpoint Export Excel & PDF, lalu mendaftarkan seluruh route-nya di `routes/report.php`.

## Daftar File yang Disentuh

- `[NEW]` `app/Http/Controllers/Report/FactoryTaxReportController.php`
- `[NEW]` `app/Http/Controllers/Report/VendorTaxReportController.php`
- `[MODIFY]` `routes/report.php`

## Action Checklist & Detail Perubahan

- [x] **Buat `app/Http/Controllers/Report/FactoryTaxReportController.php`**:
  - Inject `FactoryTaxReportService`.
  - Properti `$title = 'Laporan Pajak Pabrik'`, `$view = 'report.factory-tax-report.'`.
  - `index()`: kirim daftar `$customers` (`Customer::query()->orderBy('name')->get(['code', 'name'])`) ke view `report.factory-tax-report.index`.
  - `datatableFaktur(Request $request)`:
    - Wajib `$request->ajax()` (selain itu `abort(404)`).
    - Ambil `$filters = $this->extractFilters($request)` (`customerCode`, `fileStatus`, `startDate`, `endDate`) dan `$search = trim((string) $request->input('search.value', ''))`.
    - Ambil `$groups = $this->service->fakturGroups($filters, $search)` dan `$stats = $this->service->computeStats($groups, 'faktur')`.
    - Bangun `DataTables::of($groups)` dengan `->filter(fn () => null)` (karena global search multi-term sudah ditangani eksplisit oleh service), `->addIndexColumn()`, kolom `expand` (tombol `+` dengan `data-number` & `data-tab="faktur"`), formatting kolom angka (`Rp ...`, tonase 2 desimal), badge jumlah invoice, badge `Multi Pabrik` / `+N di luar filter`, kolom `file_column` (badge `Ada File` / `Belum Upload` + tombol/link buka PDF untuk setiap file unik), dan `->with(['stats' => $stats])`.
    - Pastikan semua kolom data dapat di-order secara numerik/kronologis (pakai raw numeric/date key pada object grup agar sorting DataTables akurat, bukan sorting string `"Rp ..."`!).
  - `datatableBupot(Request $request)`:
    - Pola identik untuk tab Bukti Potong (`$this->service->bupotGroups($filters, $search)`), `data-tab="bupot"`, tampilkan badge `Legacy` bila `$row->has_legacy`, kolom `withholding_tax_date`, `total_dpp`, `total_pph`, `file_column`, serta `->with(['stats' => $stats])`.
  - `detail(Request $request, string $tab): JsonResponse`:
    - Validasi `$number = trim((string) $request->query('number', ''))`; jika kosong return 422.
    - Panggil `$this->service->fakturDetail($number, $filters)` atau `bupotDetail($number, $filters)`.
    - Jika `null`, return 404 JSON.
    - Return JSON terstruktur (`group`, `items`, `totals`, `out_of_filter_count`, `has_header_only_pph`, `files`) agar frontend dapat merender sub-tabel detail rapi (dengan escaping aman).
  - `exportExcel(Request $request, string $tab)` & `exportPdf(Request $request, string $tab)`:
    - Delegasikan ke `FactoryTaxGroupedReportExport($tab, $filters)` dan Mpdf landscape `[215, 330]` menggunakan view `report.factory-tax-report.pdf.{faktur|bupot}`.

- [x] **Buat `app/Http/Controllers/Report/VendorTaxReportController.php`**:
  - Pola identik dengan `FactoryTaxReportController` menggunakan `VendorTaxReportService`, `$title = 'Laporan Pajak Vendor'`, `$view = 'report.vendor-tax-report.'`, filter `fleetCompanyCode` (`FleetCompany::query()->orderBy('name')->get(['code', 'name', 'type'])`), tanpa kolom DPP Lain & PPN di tab Faktur Pajak.

- [x] **Daftarkan routes di `routes/report.php`**:
  - Import `FactoryTaxReportController` & `VendorTaxReportController`.
  - Di dalam `Route::prefix('report')->name('report.')->group(...)`:
    ```php
    Route::prefix('factory-tax-report')->name('factory-tax-report.')->group(function () {
        Route::get('/', [FactoryTaxReportController::class, 'index'])->name('index');
        Route::get('detail/{tab}', [FactoryTaxReportController::class, 'detail'])->whereIn('tab', ['faktur', 'bupot'])->name('detail');
        Route::get('excel/{tab}', [FactoryTaxReportController::class, 'exportExcel'])->whereIn('tab', ['faktur', 'bupot'])->name('excel');
        Route::get('pdf/{tab}', [FactoryTaxReportController::class, 'exportPdf'])->whereIn('tab', ['faktur', 'bupot'])->name('pdf');
    });

    Route::prefix('vendor-tax-report')->name('vendor-tax-report.')->group(function () {
        Route::get('/', [VendorTaxReportController::class, 'index'])->name('index');
        Route::get('detail/{tab}', [VendorTaxReportController::class, 'detail'])->whereIn('tab', ['faktur', 'bupot'])->name('detail');
        Route::get('excel/{tab}', [VendorTaxReportController::class, 'exportExcel'])->whereIn('tab', ['faktur', 'bupot'])->name('excel');
        Route::get('pdf/{tab}', [VendorTaxReportController::class, 'exportPdf'])->whereIn('tab', ['faktur', 'bupot'])->name('pdf');
    });
    ```
  - Di dalam `Route::prefix('datatable')->name('dt.')->group(...)`:
    ```php
    Route::get('report-factory-tax-faktur', [FactoryTaxReportController::class, 'datatableFaktur'])->name('report-factory-tax-faktur');
    Route::get('report-factory-tax-bupot', [FactoryTaxReportController::class, 'datatableBupot'])->name('report-factory-tax-bupot');
    Route::get('report-vendor-tax-faktur', [VendorTaxReportController::class, 'datatableFaktur'])->name('report-vendor-tax-faktur');
    Route::get('report-vendor-tax-bupot', [VendorTaxReportController::class, 'datatableBupot'])->name('report-vendor-tax-bupot');
    ```

## Kriteria Selesai & Verifikasi Langkah

- Jalankan `php -l app/Http/Controllers/Report/FactoryTaxReportController.php app/Http/Controllers/Report/VendorTaxReportController.php routes/report.php`.
- Jalankan `php artisan route:list --path=report` dan `php artisan route:list --path=datatable` lalu pastikan seluruh 12 route baru terdaftar dengan nama dan method yang tepat.
