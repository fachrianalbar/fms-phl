<?php

namespace App\Services\Master;

use App\Helpers\GenerateCode;
use App\Models\Finance\Invoice;
use App\Models\Master\Customer;
use App\Models\Master\CustomerDetail;
use App\Models\Master\CustomerPic;
use App\Models\Operational\CustomerDetailOrder;
use App\Services\Finance\InvoiceService;
use App\Services\UniqueCodeService;
use App\Traits\LogActivity;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class CustomerService
{
    use LogActivity;

    protected $service;

    protected $customerDetail;

    protected $customerDetailOrder;

    protected $customerPic;

    public function __construct(Customer $customer, CustomerDetail $customerDetail, CustomerDetailOrder $customerDetailOrder, CustomerPic $customerPic, private UniqueCodeService $uniqueCode, private InvoiceService $invoiceService)
    {
        $this->service = $customer;
        $this->customerDetail = $customerDetail;
        $this->customerDetailOrder = $customerDetailOrder;
        $this->customerPic = $customerPic;
    }

    public function findAll()
    {
        return $this->service->with(['company'])
            ->orderBy('name')
            ->get()
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }

    /**
     * Query builder customer (dengan relasi company) untuk server-side DataTables.
     */
    public function findAllQuery()
    {
        return $this->service->with(['company'])->orderBy('name');
    }

    /**
     * Customer yang boleh membuat faktur (menu Faktur): hanya isDo = 1
     * (tidak langsung dicetak). Customer isDo = 0 (langsung cetak) ditangani
     * menu Pembayaran Langsung.
     */
    public function findAllInvoicable()
    {
        return $this->service->with(['company'])
            ->where('isDo', 1)
            ->orderBy('name')
            ->get()
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }

    /**
     * Customer untuk menu pembayaran faktur: customer isDo = 1, ditambah
     * customer isDo = 0 yang masih memiliki faktur terbuka (belum lunas)
     * dari data lama agar tetap bisa ditagih. Setelah faktur lama lunas,
     * customer tsb otomatis tidak muncul lagi di menu Faktur.
     */
    public function findAllInvoicePayable()
    {
        $openInvoice = fn ($q) => $q->whereNull('status')
            ->orWhere('status', '!=', Invoice::STATUS_FULL);

        return $this->service->with(['company'])
            ->where(function ($q) use ($openInvoice) {
                $q->where('isDo', 1)
                    ->orWhereHas('invoices', $openInvoice);
            })
            ->orderBy('name')
            ->get()
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }

    public function getById($id)
    {
        return $this->service->where('id', $id)->with(['details', 'pic'])->first();
    }

    public function getByCode($code)
    {
        return $this->service->where('code', $code)->with(['pic'])->first();
    }

    public function store($request, $title)
    {
        $code = $this->uniqueCode->resolve(
            model: Customer::class,
            field: 'code',
            requestedCode: $request->input('code'),
        );

        $data = $this->service->create([
            'name' => $request->name,
            'code' => $code->resolvedCode,
            // 'picName' => $request->picName,
            // 'nickname' => $request->nickname,
            'email' => $request->email,
            // 'phone' => $request->phone,
            'officeAddress' => $request->officeAddress,
            'billingAddress' => $request->billingAddress,
            'npwp' => $request->npwp,
            'accountNumber' => $request->accountNumber,
            'ppn' => $request->ppn ?? 0,
            'pph' => $request->pph ?? 0,
            'pphBaseType' => $request->pphBaseType,
            'companyCode' => $request->companyCode,
            'dueDateDuration' => $request->filled('dueDateDuration') ? (int) $request->dueDateDuration : null,
            'type' => $request->type,
            'isDo' => $request->isDo,
            // 'telegramUsername' => $request->telegramUsername
        ]);

        if (isset($request->picName)) {
            $this->storeCustomerPic($request, $data->code);
        }

        $this->logActivity($title, $data, 'Create');

        return $code;
    }

    public function update($request, $id, $title)
    {
        return DB::transaction(function () use ($request, $id, $title) {
            return $this->updateCustomer($request, $id, $title);
        });
    }

    private function updateCustomer($request, $id, $title)
    {
        $this->logActivity($title, $this->getById($id), 'Before Update');
        $current = $this->getById($id);
        $oldCode = $current?->code;
        $code = $this->uniqueCode->resolve(
            model: Customer::class,
            field: 'code',
            requestedCode: $request->input('code'),
            ignoreId: $current?->id,
        );

        $this->service->where('id', $id)->update([
            'code' => $code->resolvedCode,
            'name' => $request->name,
            // 'picName' => $request->picName,
            // 'nickname' => $request->nickname,
            'email' => $request->email,
            // 'phone' => $request->phone,
            'officeAddress' => $request->officeAddress,
            'billingAddress' => $request->billingAddress,
            'npwp' => $request->npwp,
            'accountNumber' => $request->accountNumber,
            'ppn' => $request->ppn ?? 0,
            'pph' => $request->pph ?? 0,
            'pphBaseType' => $request->pphBaseType,
            'companyCode' => $request->companyCode,
            'dueDateDuration' => $request->filled('dueDateDuration') ? (int) $request->dueDateDuration : null,
            'type' => $request->type,
            'isDo' => $request->isDo,
            // 'telegramUsername' => $request->telegramUsername
        ]);

        // Jika kode customer berubah, seluruh data yang berelasi lewat
        // customerCode ikut berpindah ke kode baru agar transaksi lama
        // tidak yatim (relasi di aplikasi ini berbasis kode, bukan ID).
        if ($oldCode && $code->resolvedCode !== $oldCode) {
            foreach (['order', 'invoice', 'invoice_payment_transaction', 'route', 'customer_detail', 'customer_pic', 'commission_report'] as $table) {
                DB::table($table)
                    ->where('customerCode', $oldCode)
                    ->update(['customerCode' => $code->resolvedCode]);
            }
        }

        $data = $this->getById($id);

        // Tarif dan basis pajak customer juga berlaku untuk invoice terbuka
        // yang belum memiliki pembayaran maupun claim.
        $this->invoiceService->synchronizeCustomerTaxSettings($data);

        // Jatuh tempo invoice belum lunas mengikuti durasi master terbaru.
        $this->invoiceService->synchronizeCustomerDueDates($data);

        if (isset($request->picName)) {
            $data->pic()->delete();
            $this->storeCustomerPic($request, $data->code);
        }

        if (isset($request->nameDetail)) {
            $nameDetails = $request->nameDetail;
            $codeDetails = $request->codeDetail ?? [];
            $existingDetails = $this->customerDetail->where('customerCode', $data->code)->get()->keyBy('code');
            $keptCodes = [];

            for ($i = 0; $i < count($nameDetails); $i++) {
                $name = trim($nameDetails[$i] ?? '');
                if ($name === '') {
                    continue;
                }

                $detailCode = $codeDetails[$i] ?? null;

                if ($detailCode && $existingDetails->has($detailCode)) {
                    $detail = $existingDetails->get($detailCode);
                    $detail->update(['name' => $name]);
                    $keptCodes[] = $detailCode;
                    $this->logActivity('Customer Detail', $detail, 'Update');
                } else {
                    $dataDetail = $this->customerDetail->create([
                        'code' => GenerateCode::generateCode('FCD', true),
                        'name' => $name,
                        'customerCode' => $data->code,
                    ]);
                    $keptCodes[] = $dataDetail->code;
                    $this->logActivity('Customer Detail', $dataDetail, 'Create');
                }
            }

            $this->customerDetail->where('customerCode', $data->code)
                ->whereNotIn('code', $keptCodes)
                ->delete();
        }
        $this->logActivity($title, $this->getById($id), 'After Update');

        return $code;
    }

    public function destroy($id, $title)
    {
        $data = $this->getById($id);

        if (! $data) {
            return;
        }

        // Pengaman integritas data: Jika customer sudah memiliki transaksi apapun
        // (order operasional, faktur tagihan, atau transaksi pembayaran), data master customer tidak boleh dihapus.
        $summary = $data->getTransactionSummary();
        if ($summary['has_transactions']) {
            $details = [];
            if ($summary['orders'] > 0) {
                $details[] = $summary['orders'].' Order';
            }
            if ($summary['invoices'] > 0) {
                $details[] = $summary['invoices'].' Faktur';
            }
            if ($summary['payments'] > 0) {
                $details[] = $summary['payments'].' Transaksi Pembayaran';
            }
            if ($summary['routes'] > 0) {
                $details[] = $summary['routes'].' Rute';
            }
            if ($summary['commission_reports'] > 0) {
                $details[] = $summary['commission_reports'].' Laporan Komisi';
            }
            if ($summary['details'] > 0) {
                $details[] = $summary['details'].' Detail Pelanggan';
            }
            if ($summary['pics'] > 0) {
                $details[] = $summary['pics'].' PIC';
            }
            $breakdown = implode(', ', $details);

            throw new \DomainException("Customer \"{$data->name}\" ({$data->code}) tidak dapat dihapus karena sudah memiliki riwayat transaksi ({$breakdown}). Data master dilindungi demi integritas operasional dan laporan keuangan.");
        }

        $this->logActivity($title, $data, 'Delete');

        $this->service->where('id', $id)->delete();
    }


    public function deleteCustomerDetail($id)
    {
        $dataDetail = $this->customerDetail->where('id', $id)->with(['customerDetailOrders'])->first();

        $this->logActivity('Customer Detail', $dataDetail, 'Delete');

        $this->customerDetailOrder->where('customerDetailCode', $dataDetail->code)->delete();

        $dataDetail->delete();
    }

    public function deleteCustomerPic($id)
    {
        $dataPic = $this->customerPic->where('id', $id)->first();

        $this->logActivity('Customer Pic', $dataPic, 'Delete');

        $dataPic->delete();
    }

    public function customerDetail($customerId)
    {
        $customer = $this->service->where('id', $customerId)->first();

        return $this->customerDetail->where('customerCode', $customer->code)->get();
    }

    public function customerCompanyFormat($code)
    {
        return $this->service->where('code', $code)->with(['company'])->first();
    }

    public function storeCustomerPic($request, string $customerCode)
    {
        $filtered = Arr::only($request->all(), ['picName', 'phone']);

        for ($i = 0; $i < count($request->picName); $i++) {

            $customerPic = $this->customerPic->create([
                'code' => GenerateCode::generateCode('FCP', true),
                'picName' => $filtered['picName'][$i],
                'phone' => $filtered['phone'][$i],
                'customerCode' => $customerCode,
            ]);

            $this->logActivity('Customer Pic', $customerPic, 'Create');
        }
    }
}
