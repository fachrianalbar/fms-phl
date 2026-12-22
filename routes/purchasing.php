<?php

use App\Http\Controllers\Purchasing\DirectPurchaseController;
use App\Http\Controllers\Purchasing\PurchaseController;
use App\Http\Controllers\Purchasing\PurchasePaymentController;
use App\Http\Controllers\Purchasing\SupplierPaymentNotaController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Menu Purchasing
|--------------------------------------------------------------------------
| 1. Purchase           : pembelian (PO) + stok masuk.
| 2. Purchase Payment   : Hutang Supplier Belum Lunas — bayar satu/banyak PO.
| 3. Purchase Paid      : Hutang Supplier Lunas — arsip + batal pembayaran.
|
| Catatan: halaman "paid" sengaja memakai path terpisah (purchase-paid),
| bukan di bawah purchase-payment, agar tidak bentrok dengan logika
| penanda menu aktif di sidebar (prefix match).
*/

Route::prefix('purchasing')->name('purchasing.')->group(function () {
    Route::get('purchase/export-excel', [PurchaseController::class, 'exportExcel'])->name('purchase.export-excel');
    Route::get('purchase/export-pdf', [PurchaseController::class, 'exportPdf'])->name('purchase.export-pdf');
    Route::resource('purchase', PurchaseController::class);
    Route::delete('purchase-detail/{id}', [PurchaseController::class, 'deletePurchaseDetail'])->name('purchase-detail.destroy');

    Route::get('direct-purchase/export-excel', [DirectPurchaseController::class, 'exportExcel'])->name('direct-purchase.export-excel');
    Route::get('direct-purchase/export-pdf', [DirectPurchaseController::class, 'exportPdf'])->name('direct-purchase.export-pdf');
    Route::resource('direct-purchase', DirectPurchaseController::class);

    Route::prefix('purchase-payment')->name('purchase-payment.')->group(function () {
        // Hutang Supplier Belum Lunas — rekap per supplier (bayar tunggal / batch
        // dilakukan di halaman detail PO per supplier).
        Route::get('/', [PurchasePaymentController::class, 'index'])->name('index');
        Route::get('export-excel', [PurchasePaymentController::class, 'exportSummaryExcel'])->name('export-excel');
        Route::get('export-pdf', [PurchasePaymentController::class, 'exportSummaryPdf'])->name('export-pdf');
        Route::get('unpaid/export-excel', [PurchasePaymentController::class, 'exportUnpaidExcel'])->name('unpaid.export-excel');
        Route::get('unpaid/export-pdf', [PurchasePaymentController::class, 'exportUnpaidPdf'])->name('unpaid.export-pdf');

        // Daftar PO hutang milik satu supplier (dari rekap)
        Route::get('supplier/{supplierCode}', [PurchasePaymentController::class, 'supplierDetail'])->name('supplier');

        // Operasi pembayaran
        Route::post('batch', [PurchasePaymentController::class, 'storeBatch'])->name('batch.store');
        Route::delete('batch/{batchCode}', [PurchasePaymentController::class, 'cancelPayment'])->name('batch.cancel');

        // Detail pembelian + riwayat pembayaran (ajax)
        Route::get('detail/{purchaseCode}', [PurchasePaymentController::class, 'detail'])->name('detail');
    });

    // Nota Pembayaran Supplier (pengajuan ke kasir)
    Route::prefix('supplier-payment-nota')->name('supplier-payment-nota.')->group(function () {
        Route::get('/', [SupplierPaymentNotaController::class, 'index'])->name('index');
        Route::get('create', [SupplierPaymentNotaController::class, 'create'])->name('create');
        Route::post('/', [SupplierPaymentNotaController::class, 'store'])->name('store');
        Route::get('unpaid/{supplierCode}', [SupplierPaymentNotaController::class, 'unpaidPurchases'])->name('unpaid');
        Route::get('{code}/pdf', [SupplierPaymentNotaController::class, 'pdf'])->name('pdf')->where('code', '.*');
        Route::get('{code}/excel', [SupplierPaymentNotaController::class, 'excel'])->name('excel')->where('code', '.*');
        Route::post('{code}/pay', [SupplierPaymentNotaController::class, 'pay'])->name('pay')->where('code', '.*');
        Route::post('{code}/cancel', [SupplierPaymentNotaController::class, 'cancel'])->name('cancel')->where('code', '.*');
        Route::get('{code}', [SupplierPaymentNotaController::class, 'show'])->name('show')->where('code', '.*');
    });

    // Hutang Supplier Lunas (arsip)
    Route::get('purchase-paid', [PurchasePaymentController::class, 'paid'])->name('purchase-payment.paid');
    Route::get('purchase-paid/export-excel', [PurchasePaymentController::class, 'exportPaidExcel'])->name('purchase-payment.paid.export-excel');
    Route::get('purchase-paid/export-pdf', [PurchasePaymentController::class, 'exportPaidPdf'])->name('purchase-payment.paid.export-pdf');
});

Route::prefix('datatable')->name('dt.')->group(function () {
    Route::get('purchase', [PurchaseController::class, 'datatable'])->name('purchase');
    Route::get('direct-purchase', [DirectPurchaseController::class, 'datatable'])->name('direct-purchase');
    Route::get('purchase-payment/unpaid', [PurchasePaymentController::class, 'datatableUnpaid'])->name('purchase-payment.unpaid');
    Route::get('purchase-payment/unpaid-supplier', [PurchasePaymentController::class, 'datatableSupplierSummary'])->name('purchase-payment.unpaid-supplier');
    Route::get('purchase-payment/paid', [PurchasePaymentController::class, 'datatablePaid'])->name('purchase-payment.paid');
});

Route::prefix('ajax')->name('ajax.')->group(function () {
    Route::get('item-by-supplier/{supplierCode}', [PurchaseController::class, 'itemBySupplier'])->name('item-by-supplier');
    Route::get('purchase-generate-code', [PurchaseController::class, 'generateCode'])->name('purchase-generate-code');
    Route::get('direct-purchase-generate-code', [DirectPurchaseController::class, 'generateCode'])->name('direct-purchase-generate-code');
});
