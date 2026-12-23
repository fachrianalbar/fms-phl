<?php

namespace Tests\Feature\Purchasing;

use App\Models\Purchasing\Purchase;
use App\Models\Purchasing\SupplierPaymentNota;
use App\Services\Purchasing\PurchasePaymentService;
use App\Services\Purchasing\SupplierPaymentNotaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class SupplierPaymentNotaTest extends TestCase
{
    private string $supplierCode;

    private string $bankCode;

    protected function setUp(): void
    {
        parent::setUp();

        $this->supplierCode = DB::table('supplier')->whereNull('deleted_at')->value('code');
        $this->bankCode = DB::table('user_bank')
            ->where('type', 2)
            ->where('rekening_type', 'internal')
            ->whereNull('deleted_at')
            ->value('code');
    }

    private function makePurchase(int $amount, ?string $date = null): Purchase
    {
        $code = 'PO-TEST-'.Str::upper(Str::random(8));

        $purchase = Purchase::create([
            'code' => $code,
            'supplierCode' => $this->supplierCode,
            'date' => $date ?? now()->format('Y-m-d'),
            'time' => '10:00:00',
            'dueDate' => now()->addDays(14)->format('Y-m-d'),
            'status' => 1,
            'paymentStatus' => 'Unpaid',
            'paidAmount' => 0,
            'totalPrice' => $amount,
            'ppn' => 0,
            'is_direct' => 0,
        ]);

        DB::table('purchase_detail')->insert([
            'id' => (string) Str::uuid(),
            'code' => 'PD-TEST-'.Str::upper(Str::random(8)),
            'purchaseCode' => $code,
            'itemCode' => DB::table('item')->value('code'),
            'qty' => 1,
            'receivedQty' => 1,
            'price' => $amount,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $purchase->fresh('details');
    }

    private function notaService(): SupplierPaymentNotaService
    {
        return app(SupplierPaymentNotaService::class);
    }

    private function payAllGroups(SupplierPaymentNota $nota, ?string $paidDate = null): void
    {
        $service = $this->notaService();
        $payments = [];
        foreach (array_keys($service->payGroups($nota->fresh())) as $groupKey) {
            $payments[$groupKey] = [
                'paidDate' => $paidDate ?? now()->format('Y-m-d'),
                'userBankCode' => $this->bankCode,
            ];
        }
        $service->pay($nota->fresh(), $payments, 'kasir');
    }

    public function test_nota_locks_purchase_until_paid(): void
    {
        $purchase = $this->makePurchase(150000);
        $service = $this->notaService();

        $nota = $service->create($this->supplierCode, [
            ['purchase_code' => $purchase->code, 'amount' => 150000],
        ], 'Tes nota', 'tester');

        $this->assertSame('pending', $nota->status);
        $this->assertSame(150000, $nota->totalAmount);
        $this->assertMatchesRegularExpression('#^NPS/\d{4}/\d{4}$#', $nota->code);

        // Pembayaran langsung ditolak karena PO terkunci nota.
        $directRequest = new Request([
            'requestKey' => (string) Str::uuid(),
            'payments' => [[
                'purchase_code' => $purchase->code,
                'amount' => 150000,
                'expected_remaining' => 150000,
            ]],
            'date' => now()->format('Y-m-d'),
            'userBankCode' => $this->bankCode,
        ]);

        $locked = false;
        try {
            DB::transaction(fn () => app(PurchasePaymentService::class)->storeBatch($directRequest, 'Tes'));
        } catch (\DomainException $exception) {
            $locked = str_contains($exception->getMessage(), $nota->code);
        }
        $this->assertTrue($locked, 'Pembayaran langsung harus ditolak saat PO masuk nota aktif.');

        // Bayar melalui nota.
        $this->payAllGroups($nota);

        $nota->refresh();
        $purchase->refresh();

        $this->assertSame('paid', $nota->status);
        $this->assertNotEmpty($nota->batchCode);
        $this->assertSame('Paid', $purchase->paymentStatus);
        $this->assertSame(150000, (int) $purchase->paidAmount);
        $this->assertDatabaseHas('purchase_payment_histories', [
            'purchaseCode' => $purchase->code,
            'batch_code' => $nota->batchCode,
            'amount' => 150000,
        ]);
    }

    public function test_cancel_releases_lock_and_partial_payment_works(): void
    {
        $purchase = $this->makePurchase(200000);
        $service = $this->notaService();

        $nota = $service->create($this->supplierCode, [
            ['purchase_code' => $purchase->code, 'amount' => 200000],
        ], null, 'tester');

        $service->cancel($nota->fresh());
        $this->assertSame('cancelled', $nota->fresh()->status);

        // Setelah batal, nota baru dengan nominal sebagian dapat dibuat dan dibayar.
        $nota2 = $service->create($this->supplierCode, [
            ['purchase_code' => $purchase->code, 'amount' => 50000],
        ], null, 'tester');

        $this->payAllGroups($nota2);

        $purchase->refresh();
        $this->assertSame('Partial', $purchase->paymentStatus);
        $this->assertSame(50000, (int) $purchase->paidAmount);
    }

    public function test_pay_records_payment_per_company_group(): void
    {
        $purchase = $this->makePurchase(175000);
        $service = $this->notaService();

        $nota = $service->create($this->supplierCode, [
            ['purchase_code' => $purchase->code, 'amount' => 175000],
        ], null, 'tester');

        $this->payAllGroups($nota, '2026-12-20');

        $nota->refresh();
        $this->assertSame('paid', $nota->status);
        $this->assertSame('2026-12-20', $nota->paidDate->format('Y-m-d'));
        $this->assertDatabaseHas('supplier_payment_nota_payment', [
            'notaCode' => $nota->code,
            'amount' => 175000,
            'batchCode' => $nota->batchCode,
        ]);
    }

    public function test_unpaid_purchases_date_filter(): void
    {
        $purchase = $this->makePurchase(90000);
        $service = $this->notaService();

        $today = now()->format('Y-m-d');
        $inRange = $service->unpaidPurchases($this->supplierCode, $today, $today)
            ->pluck('code')
            ->contains($purchase->code);
        $this->assertTrue($inRange);

        $yesterday = now()->subDay()->format('Y-m-d');
        $outOfRange = $service->unpaidPurchases($this->supplierCode, $yesterday, $yesterday)
            ->pluck('code')
            ->contains($purchase->code);
        $this->assertFalse($outOfRange);
    }

    public function test_create_rejects_other_supplier_purchase(): void
    {
        $otherSupplier = DB::table('supplier')
            ->whereNull('deleted_at')
            ->where('code', '!=', $this->supplierCode)
            ->value('code');

        if (! $otherSupplier) {
            $this->markTestSkipped('Hanya satu supplier di database.');
        }

        $purchase = $this->makePurchase(100000);

        $this->expectException(\DomainException::class);
        $this->notaService()->create($otherSupplier, [
            ['purchase_code' => $purchase->code, 'amount' => 100000],
        ], null, 'tester');
    }

    public function test_grouped_detail_totals_match_nota_total(): void
    {
        $first = $this->makePurchase(120000);
        $second = $this->makePurchase(80000);
        $service = $this->notaService();

        $nota = $service->create($this->supplierCode, [
            ['purchase_code' => $first->code, 'amount' => 120000],
            ['purchase_code' => $second->code, 'amount' => 80000],
        ], null, 'tester');

        $grouped = $service->groupedDetail($nota->fresh());
        $blockSum = collect($grouped['blocks'])->sum('total');

        $this->assertSame(200000, $grouped['grandTotal']);
        $this->assertSame(200000, $blockSum);
    }

    public function test_show_page_loads_sweetalert_css_and_cancel_endpoint_works(): void
    {
        $purchase = $this->makePurchase(90000);
        $nota = $this->notaService()->create($this->supplierCode, [
            ['purchase_code' => $purchase->code, 'amount' => 90000],
        ], null, 'tester');

        $user = \App\Models\User::query()->firstOrFail();

        // Popup konfirmasi SweetAlert2 tidak tampil tanpa CSS-nya; halaman
        // detail nota wajib memuat sweetalert2.css dan fallback confirm().
        $this->actingAs($user)
            ->get('/purchasing/supplier-payment-nota/'.$nota->code)
            ->assertOk()
            ->assertSee('assets/css/vendors/sweetalert2.css', false)
            ->assertSee('confirmNotaSubmit', false)
            ->assertSee('Batalkan Nota');

        $this->actingAs($user)
            ->post('/purchasing/supplier-payment-nota/'.$nota->code.'/cancel')
            ->assertRedirect();

        $this->assertSame('cancelled', $nota->fresh()->status);

        DB::table('supplier_payment_nota_detail')->where('notaCode', $nota->code)->delete();
        DB::table('supplier_payment_nota')->where('code', $nota->code)->delete();
        DB::table('purchase_detail')->where('purchaseCode', $purchase->code)->delete();
        DB::table('purchase')->where('code', $purchase->code)->delete();
    }

    public function test_excel_and_show_page_include_supplier_bank_destination(): void
    {
        $purchase = $this->makePurchase(75000);
        $nota = $this->notaService()->create($this->supplierCode, [
            ['purchase_code' => $purchase->code, 'amount' => 75000],
        ], null, 'tester');
        $nota->load('supplier', 'payments');
        $grouped = $this->notaService()->groupedDetail($nota->fresh());

        // Rekening tujuan terisi: Excel memuat bank, nomor rekening, atas nama.
        $nota->supplier->bank_name = 'BCA';
        $nota->supplier->bank_account_number = '0123456789';
        $nota->supplier->bank_account_name = 'SUPPLIER UJI';
        $html = view('purchasing.supplier-payment-nota.excel', [
            'nota' => $nota,
            'blocks' => $grouped['blocks'],
            'grandTotal' => $grouped['grandTotal'],
        ])->render();
        $this->assertStringContainsString('Tujuan Bayar (Supplier)', $html);
        $this->assertStringContainsString('Bank Tujuan', $html);
        $this->assertStringContainsString('No Rekening Tujuan', $html);
        $this->assertStringContainsString('0123456789', $html);
        $this->assertStringContainsString('SUPPLIER UJI', $html);

        // Rekening kosong: penanda jelas, bukan diam kosong.
        $nota->supplier->bank_name = null;
        $nota->supplier->bank_account_number = null;
        $nota->supplier->bank_account_name = null;
        $htmlEmpty = view('purchasing.supplier-payment-nota.excel', [
            'nota' => $nota,
            'blocks' => $grouped['blocks'],
            'grandTotal' => $grouped['grandTotal'],
        ])->render();
        $this->assertStringContainsString('- belum diisi di Data Supplier -', $htmlEmpty);

        // Halaman detail web menampilkan tujuan bayar yang sama.
        $user = \App\Models\User::query()->firstOrFail();
        $this->actingAs($user)
            ->get('/purchasing/supplier-payment-nota/'.$nota->code)
            ->assertOk()
            ->assertSee('Tujuan Bayar (Supplier)')
            ->assertSee('No Rekening Tujuan');

        DB::table('supplier_payment_nota_detail')->where('notaCode', $nota->code)->delete();
        DB::table('supplier_payment_nota')->where('code', $nota->code)->delete();
        DB::table('purchase_detail')->where('purchaseCode', $purchase->code)->delete();
        DB::table('purchase')->where('code', $purchase->code)->delete();
    }

    public function test_excel_nota_rapi_rekening_rata_kiri_teks_dan_nominal_format_ribuan(): void
    {
        $purchase = $this->makePurchase(75000);
        $nota = $this->notaService()->create($this->supplierCode, [
            ['purchase_code' => $purchase->code, 'amount' => 75000],
        ], null, 'tester');
        $nota->load('supplier', 'payments');
        $nota->supplier->bank_name = 'BCA';
        $nota->supplier->bank_account_number = '0123456789';
        $nota->supplier->bank_account_name = 'SUPPLIER UJI';
        $grouped = $this->notaService()->groupedDetail($nota->fresh());

        $path = 'nota-uji-rapi.xlsx';
        \Maatwebsite\Excel\Facades\Excel::store(
            new \App\Exports\SupplierPaymentNotaExport($nota, $grouped['blocks'], $grouped['grandTotal']),
            $path
        );
        $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load(
            \Illuminate\Support\Facades\Storage::path($path)
        )->getActiveSheet();

        $accountRow = null;
        $grandTotalRow = null;
        for ($r = 1; $r <= $sheet->getHighestRow(); $r++) {
            $a = trim((string) $sheet->getCell('A'.$r)->getValue());
            if ($a === 'No Rekening Tujuan') {
                $accountRow = $r;
            }
            if ($a === 'Grand Total') {
                $grandTotalRow = $r;
            }
        }

        $this->assertNotNull($accountRow);
        // Rekening: teks persis (0 di depan utuh), rata kiri sejajar nilai lain.
        $this->assertSame('0123456789', (string) $sheet->getCell('B'.$accountRow)->getValue());
        $this->assertSame('s', $sheet->getCell('B'.$accountRow)->getDataType());
        $this->assertSame('left', $sheet->getStyle('B'.$accountRow)->getAlignment()->getHorizontal());
        // Lebar kolom tetap, bukan autosize melebar.
        $this->assertEqualsWithDelta(22, $sheet->getColumnDimension('A')->getWidth(), 0.1);
        $this->assertEqualsWithDelta(17, $sheet->getColumnDimension('E')->getWidth(), 0.1);
        // Grand total: angka asli format ribuan, rata kanan, bold.
        $this->assertNotNull($grandTotalRow);
        $this->assertSame('#,##0', $sheet->getStyle('E'.$grandTotalRow)->getNumberFormat()->getFormatCode());
        $this->assertSame('right', $sheet->getStyle('E'.$grandTotalRow)->getAlignment()->getHorizontal());
        $this->assertTrue($sheet->getStyle('E'.$grandTotalRow)->getFont()->getBold());

        \Illuminate\Support\Facades\Storage::delete($path);
        DB::table('supplier_payment_nota_detail')->where('notaCode', $nota->code)->delete();
        DB::table('supplier_payment_nota')->where('code', $nota->code)->delete();
        DB::table('purchase_detail')->where('purchaseCode', $purchase->code)->delete();
        DB::table('purchase')->where('code', $purchase->code)->delete();
    }

    public function test_filter_nota_berdasarkan_tanggal_nota_pembelian_bukan_tanggal_bayar(): void
    {
        // PO 28 Nov, nota dibuat sekarang dan dibayar 10 Des:
        // tetap masuk filter periode November.
        $novPurchase = $this->makePurchase(110000, '2026-11-28');
        $novNota = $this->notaService()->create($this->supplierCode, [
            ['purchase_code' => $novPurchase->code, 'amount' => 110000],
        ], null, 'tester');
        $this->payAllGroups($novNota, '2026-12-10');

        // PO Desember tidak masuk filter November.
        $decPurchase = $this->makePurchase(120000, '2026-12-05');
        $decNota = $this->notaService()->create($this->supplierCode, [
            ['purchase_code' => $decPurchase->code, 'amount' => 120000],
        ], null, 'tester');

        // Nota campuran Nov+Des muncul di kedua periode.
        $mixNov = $this->makePurchase(60000, '2026-11-20');
        $mixDec = $this->makePurchase(70000, '2026-12-02');
        $mixNota = $this->notaService()->create($this->supplierCode, [
            ['purchase_code' => $mixNov->code, 'amount' => 60000],
            ['purchase_code' => $mixDec->code, 'amount' => 70000],
        ], null, 'tester');

        $user = \App\Models\User::query()->firstOrFail();
        $november = $this->actingAs($user)->get(
            '/purchasing/supplier-payment-nota?status=all&purchaseStartDate=2026-11-01&purchaseEndDate=2026-11-30'
        )->assertOk()
            ->assertSee('Dari Tgl Nota Pembelian')
            ->assertSee('Dari Tgl Buat Nota')
            ->assertSee('Periode Tgl Nota Pembelian');
        $novCodes = collect($november->viewData('notas'))->pluck('code');
        $this->assertTrue($novCodes->contains($novNota->code), 'Nota PO 28 Nov dibayar 10 Des harus masuk filter November.');
        $this->assertFalse($novCodes->contains($decNota->code), 'Nota PO Desember tidak boleh masuk filter November.');
        $this->assertTrue($novCodes->contains($mixNota->code), 'Nota campuran harus muncul di periode November.');

        $december = $this->actingAs($user)->get(
            '/purchasing/supplier-payment-nota?status=all&purchaseStartDate=2026-12-01&purchaseEndDate=2026-12-31'
        )->assertOk();
        $decCodes = collect($december->viewData('notas'))->pluck('code');
        $this->assertFalse($decCodes->contains($novNota->code), 'Nota PO November tidak boleh masuk filter Desember.');
        $this->assertTrue($decCodes->contains($decNota->code));
        $this->assertTrue($decCodes->contains($mixNota->code), 'Nota campuran harus muncul di periode Desember.');

        foreach ([$novNota, $decNota, $mixNota] as $nota) {
            DB::table('supplier_payment_nota_payment')->where('notaCode', $nota->code)->delete();
            DB::table('supplier_payment_nota_detail')->where('notaCode', $nota->code)->delete();
            DB::table('supplier_payment_nota')->where('code', $nota->code)->delete();
        }
        foreach ([$novPurchase, $decPurchase, $mixNov, $mixDec] as $purchase) {
            DB::table('purchase_payment_histories')->where('purchaseCode', $purchase->code)->delete();
            DB::table('purchase_detail')->where('purchaseCode', $purchase->code)->delete();
            DB::table('purchase')->where('code', $purchase->code)->delete();
        }
    }
}
