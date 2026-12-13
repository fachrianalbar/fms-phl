# Plan Utama: Fallback PPh Master Pelanggan pada Laporan Detail Order (dan Laba & Rugi)

## Goal Description

Memperbaiki perhitungan kolom **Potongan Pajak (PPh)** dan **Laba Bersih** pada **Laporan Detail Order (`/report/order-detail`)** — serta menyelaraskannya dengan **Laporan Laba & Rugi (`/report/profit-loss`)** — agar order yang **tidak memakai invoice** (customer non-DO / Pembayaran Langsung) maupun order yang **belum dibuatkan invoice atau nota pembayaran langsung** tetap menghitung estimasi PPh dari pengaturan **Data Pelanggan (`customer.pph` & `customer.pphBaseType`)**, konsisten dengan `OverallReportService` (commit `c543448f`) dan `DirectPaymentService`.

### Akar Penyebab Saat Ini

- `OrderDetailReportService::calculateOrderBreakdown()` menghitung PPh lewat `ProfitLossService::resolveOrderTax($order)`.
- Saat ini `ProfitLossService::resolveOrderTax()` hanya mengecek 2 sumber:
  1. `invoiceDetail->invoice->pphAmount` (prorata jika multi-order), atau
  2. `orderPayment->pph` (jika sudah dibuat nota Pembayaran Langsung).
- Jika order **belum punya invoice dan belum punya `orderPayment`** (atau `orderPayment->pph` masih `null`), method langsung mengembalikan `0.0` tanpa membaca `customer.pph` (mis. `2%`) dan `customer.pphBaseType`. Akibatnya, di `/report/order-detail` kolom `POTONGAN PAJAK (PPH)` tampil `-` dan `LABA BERSIH` sama dengan `LABA KOTOR`.

```mermaid
flowchart TD
    A["Order di Laporan Detail Order / Laba & Rugi"] --> B{"Sudah ada Invoice?"}
    B -- "Ya" --> C["Pakai invoice.pphAmount<br/>(prorata sesuai invoice.pphBaseType)<br/>Hormati 0 jika invoice tanpa PPh"]
    B -- "Tidak" --> D{"Sudah ada Nota<br/>Pembayaran Langsung<br/>(order_payment.pph !== null)?"}
    D -- "Ya" --> E["Pakai order_payment.pph<br/>Hormati 0 jika nota diset 0"]
    D -- "Tidak" --> F{"Master Customer punya<br/>customer.pph > 0?"}
    F -- "Ya" --> G["Hitung Estimasi PPh:<br/>DPP × (customer.pph / 100)<br/>Basis DPP ikut customer.pphBaseType<br/>(route vs subtotal)"]
    F -- "Tidak" --> H["PPh = 0"]
```

---

## User Review Required & Open Questions

> [!IMPORTANT]
> **Keputusan 1 — Cakupan Laporan (Rekomendasi: Kedua Laporan Konsisten)**
> Karena `OrderDetailReportService` memanggil `ProfitLossService::resolveOrderTax()`, meletakkan fallback `customer.pph` di `ProfitLossService` (beserta query SQL `calculateFilteredOrderTaxByFleet()`) membuat **Laporan Detail Order (`/report/order-detail`)** dan **Laporan Laba & Rugi (`/report/profit-loss`)** otomatis konsisten dengan **Laporan Keseluruhan (`/report/overall`)**.
> - **Opsi A (Direkomendasikan):** Terapkan di `ProfitLossService` agar `/report/order-detail` dan `/report/profit-loss` sama-sama konsisten (Web, Excel, PDF).
> - **Opsi B:** Terapkan hanya di `OrderDetailReportService` (tidak mengubah perhitungan `/report/profit-loss`).

> [!IMPORTANT]
> **Keputusan 2 — Basis DPP Fallback PPh Pelanggan**
> Master `customer` memiliki `pph` (%) dan `pphBaseType` (`'route'` = Tarif Rute Saja, `'subtotal'` = Tarif Rute + Biaya Ditagihkan / On Charge; default `'subtotal'`).
> - **Rekomendasi:** Hormati `customer.pphBaseType` saat menghitung estimasi PPh (selaras dengan `InvoiceService::calculateInvoiceAmount()` dan `ProfitLossService::resolveOrderInvoiceWeight()`), dengan fallback `routeAmount` → `qty * price` bila `routeAmount <= 0`.
> - Jika order sudah memiliki Invoice atau Nota Pembayaran Langsung dengan PPh explicitly `0`, nilai `0` dari dokumen tersebut **tetap dihormati** (tidak di-override oleh master customer).

> [!NOTE]
> **Keputusan 3 — Indikator Estimasi di UI Web `/report/order-detail`**
> Di tabel Web `/report/order-detail`, nominal PPh hasil fallback master pelanggan akan diberi tooltip ringan (atribut `title="Estimasi PPh X% dari master pelanggan"`) dan badge/catatan opsional agar operator dapat membedakan PPh aktual (dari Invoice/Nota) dengan estimasi. Di Excel dan PDF tetap berupa angka murni agar formula penjumlahan tetap valid.

---

## Daftar & Tautan Action Step-by-Step

| Step | Judul | Target File Utama | Status | Action File |
| :---: | :--- | :--- | :---: | :--- |
| 01 | Fallback PPh Master Customer di Service & Unit Test | `ProfitLossService.php`, `OrderDetailReportService.php`, `ProfitLossCalculationTest.php`, `OrderDetailReportCalculationTest.php` | `done` | [step-01-fallback-pph-service-dan-unit-test.md](./order-detail-fallback-pph-customer/step-01-fallback-pph-service-dan-unit-test.md) |
| 02 | Tooltip UI, Global Search Kolom Pajak & Konsistensi Export | `OrderDetailController.php` | `done` | [step-02-datatable-search-tooltip-dan-export.md](./order-detail-fallback-pph-customer/step-02-datatable-search-tooltip-dan-export.md) |
| 03 | Feature Test End-to-End & Verifikasi Akhir | `OrderDetailReportTest.php`, `ProfitLossReportTest.php`, `MasterReportSystemFilterExportTest.php` | `done` | [step-03-feature-test-dan-verifikasi-akhir.md](./order-detail-fallback-pph-customer/step-03-feature-test-dan-verifikasi-akhir.md) |

---

## Verification Plan (Akhir)

1. **Syntax Check:** Jalankan `php -l` pada seluruh file PHP yang diubah.
2. **Unit & Feature Tests:**
   ```bash
   php artisan test --filter="OrderDetailReport|ProfitLoss|CompleteReportsTest|MasterReportSystemFilterExportTest"
   ```
3. **Code Style:** Jalankan `vendor/bin/pint --dirty --test` (atau `vendor/bin/pint --dirty`).
4. **Verifikasi Manual:** Buka `/report/order-detail` untuk order non-invoice / belum ber-invoice dari pelanggan yang memiliki setting PPh 2% (mis. PT. LOGISLY), pastikan kolom `POTONGAN PAJAK (PPH)` menampilkan 2% sesuai basis DPP dan `LABA BERSIH = LABA KOTOR - PPH`, lalu cek kesamaan angka di Export Excel dan PDF.
