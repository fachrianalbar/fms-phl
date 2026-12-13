# Step 01: Fallback PPh Master Customer di Service & Unit Test

- **Plan Utama:** [order-detail-fallback-pph-customer.md](../order-detail-fallback-pph-customer.md)
- **Prasyarat:** Konfirmasi user atas rencana implementasi
- **Status:** `done`

---

## Tujuan Langkah

Menambahkan lapisan fallback estimasi PPh dari master `customer` (`customer.pph` dan `customer.pphBaseType`) pada `ProfitLossService` (baik jalur Eloquent `resolveOrderTax()` maupun jalur SQL `calculateFilteredOrderTaxByFleet()`) dan mengekspos sumber pajak pada `OrderDetailReportService::calculateOrderBreakdown()`, disertai unit test untuk seluruh skenario.

---

## Daftar File yang Disentuh

- `[MODIFY]` `app/Services/Report/ProfitLossService.php`
- `[MODIFY]` `app/Services/Report/OrderDetailReportService.php`
- `[MODIFY]` `tests/Unit/ProfitLossCalculationTest.php`
- `[MODIFY]` `tests/Unit/OrderDetailReportCalculationTest.php`

---

## Action Checklist & Detail Perubahan

- [ ] **1. Perbarui `app/Services/Report/ProfitLossService.php`:**
  - Tambahkan `'orders.customer'` ke array relasi pada `fleetReportRelations()` agar export Excel/PDF Laporan Laba & Rugi tidak memicu N+1 query saat membaca `customer.pph` & `customer.pphBaseType`.
  - Perbarui `resolveOrderTax(Order $order, array &$invoiceWeightCache = []): float` menjadi 3 lapis prioritas:
    ```php
    public function resolveOrderTax(Order $order, array &$invoiceWeightCache = []): float
    {
        $invoice = $order->invoiceDetail?->invoice;
        if ($invoice) {
            // ... logika eksisting (prorata invoice.pphAmount, hormati 0 jika invoice tanpa PPh) ...
        }

        if ($order->orderPayment && $order->orderPayment->pph !== null) {
            return (float) $order->orderPayment->pph;
        }

        return $this->resolveEstimatedCustomerTax($order);
    }
    ```
  - Tambahkan helper `resolveEstimatedCustomerTax(Order $order): float`:
    ```php
    public function resolveEstimatedCustomerTax(Order $order): float
    {
        $customer = $order->customer;
        $pphRate = (float) ($customer?->pph ?? 0);
        if ($pphRate <= 0) {
            return 0.0;
        }

        $baseType = $customer?->pphBaseType === 'route' ? 'route' : 'subtotal';
        $dpp = $this->resolveOrderInvoiceWeight($order, $baseType);
        if ($dpp <= 0) {
            return 0.0;
        }

        return round($dpp * ($pphRate / 100), 2);
    }
    ```
  - Perbarui `resolveOrderInvoiceWeight(Order $order, string $baseType): float` agar bila `routeAmount <= 0`, fallback ke `(float) ($order->qty ?? 0) * (float) ($order->price ?? 0)` (selaras dengan `OverallReportService`), lalu tambahkan total `On Charge` bila `$baseType === 'subtotal'`.
  - Perbarui `calculateFilteredOrderTaxByFleet(callable $orderBaseQuery): array`:
    - Pada query direct payment (Query 1), tambahkan `->whereNotNull('op.pph')`.
    - Tambahkan Query 3 untuk order tanpa invoice (`inv.id IS NULL`) dan tanpa `order_payment.pph` (`op.id IS NULL OR op.pph IS NULL`) dengan `customer.pph > 0`:
      - Ambil `o.code`, `o.fleetCode`, `o.routeAmount`, `o.qty`, `o.price`, `c.pph`, `c.pphBaseType`.
      - Untuk customer dengan `pphBaseType !== 'route'`, agregasikan `order_cost` tipe `on charge` dalam satu query `whereIn('orderCode', ...)`.
      - Tambahkan `round($dpp * ((float) $row->pph / 100), 2)` ke `$taxByFleet[$row->fleetCode]`.

- [ ] **2. Perbarui `app/Services/Report/OrderDetailReportService.php`:**
  - Di `calculateOrderBreakdown()`, tambahkan metadata `tax_source` (`'invoice' | 'direct_payment' | 'customer_estimate' | 'none'`) dan `tax_rate` (persentase customer saat `'customer_estimate'`) ke array hasil breakdown tanpa mengubah key eksisting (`gross_profit`, `tax`, `net_profit`, dll).

- [ ] **3. Tambahkan Unit Test di `tests/Unit/ProfitLossCalculationTest.php`:**
  - Order tanpa invoice & tanpa `orderPayment`, customer `pph = 2`, `pphBaseType = 'subtotal'` (route + On Charge) → menghitung 2% × DPP total.
  - Order tanpa invoice & tanpa `orderPayment`, customer `pph = 2`, `pphBaseType = 'route'` → menghitung 2% × tarif rute saja (abaikan On Charge).
  - Order tanpa invoice & `orderPayment` dengan `pph = null`, customer `pph = 2` → fallback ke 2% master customer.
  - Order tanpa invoice & `orderPayment` dengan `pph = 0`, customer `pph = 2` → tetap `0.0` (hormati nilai nota).
  - Order ber-invoice dengan `pphAmount = 0`, customer `pph = 2` → tetap `0.0` (hormati nilai invoice).
  - Order tanpa invoice & customer `pph = 0` atau `null` → tetap `0.0`.

- [ ] **4. Tambahkan Unit Test di `tests/Unit/OrderDetailReportCalculationTest.php`:**
  - Order non-invoice (belum punya invoice & belum punya `orderPayment`) dari customer ber-PPh 2% menghasilkan `tax > 0`, `tax_source === 'customer_estimate'`, dan `net_profit = gross_profit - tax`, serta tercermin pada `prepareExportRows()` dan `computeGrandTotals()`.

---

## Kriteria Selesai & Verifikasi Langkah

- [ ] Lint syntax PHP:
  ```bash
  php -l app/Services/Report/ProfitLossService.php && php -l app/Services/Report/OrderDetailReportService.php
  ```
- [ ] Jalankan unit test:
  ```bash
  php artisan test --filter="ProfitLossCalculationTest|OrderDetailReportCalculationTest"
  ```
