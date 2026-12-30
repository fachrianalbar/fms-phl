<?php

namespace App\Services\Finance;

use App\Helpers\GenerateCode;
use App\Http\Controllers\Report\VendorTaxController;
use App\Models\Finance\VendorPayment;
use App\Models\Finance\VendorTaxDeduction;
use App\Models\Finance\VendorTaxDeductionDetail;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class VendorTaxDeductionService
{
    /**
     * @param  array{fleetCompanyCode: string, withholding_tax_number: ?string, withholding_tax_amount: ?int, withholding_tax_date: ?string, description: ?string, notaCodes: array<int, string>, pph_amounts: array<string, mixed>}  $data
     */
    public function store(array $data, ?UploadedFile $file): VendorTaxDeduction
    {
        return DB::transaction(function () use ($data, $file) {
            $deduction = VendorTaxDeduction::create([
                'code' => GenerateCode::generateUniqueCode('PV', 'vendor_tax_deduction'),
                'fleetCompanyCode' => $data['fleetCompanyCode'],
                'withholding_tax_number' => $data['withholding_tax_number'] ?? null,
                'withholding_tax_amount' => $data['withholding_tax_amount'] ?? 0,
                'withholding_tax_date' => $data['withholding_tax_date'] ?? null,
                'file_name' => $file ? $this->storeFile($file) : null,
                'description' => $data['description'] ?? null,
            ]);

            $this->syncDetails($deduction, $data['notaCodes'], $data['pph_amounts'] ?? []);

            return $deduction;
        });
    }

    /**
     * @param  array{fleetCompanyCode: string, withholding_tax_number: ?string, withholding_tax_amount: ?int, withholding_tax_date: ?string, description: ?string, notaCodes: array<int, string>, pph_amounts: array<string, mixed>}  $data
     */
    public function update(VendorTaxDeduction $deduction, array $data, ?UploadedFile $file): VendorTaxDeduction
    {
        return DB::transaction(function () use ($deduction, $data, $file) {
            $attributes = [
                'fleetCompanyCode' => $data['fleetCompanyCode'],
                'withholding_tax_number' => $data['withholding_tax_number'] ?? null,
                'withholding_tax_amount' => $data['withholding_tax_amount'] ?? 0,
                'withholding_tax_date' => $data['withholding_tax_date'] ?? null,
                'description' => $data['description'] ?? null,
            ];

            if ($file) {
                if ($deduction->file_name) {
                    Storage::disk('public')->delete('vendor-tax-deduction/'.$deduction->file_name);
                }
                $attributes['file_name'] = $this->storeFile($file);
            }

            $deduction->update($attributes);
            $this->syncDetails($deduction, $data['notaCodes'], $data['pph_amounts'] ?? []);

            return $deduction->refresh();
        });
    }

    public function destroy(VendorTaxDeduction $deduction): void
    {
        DB::transaction(function () use ($deduction) {
            $deduction->details()->delete();
            $deduction->delete();
        });
    }

    /**
     * Daftar nota vendor milik perusahaan armada untuk picker di form, beserta DPP dan
     * penanda apakah nota sudah tercakup potongan pajak vendor lain.
     *
     * @return array<int, array{code: string, notaNumber: ?string, notaDate: ?string, dpp: float, linked: bool}>
     */
    public function notasForVendor(string $fleetCompanyCode, ?string $excludeDeductionCode = null): array
    {
        $linkedCodes = VendorTaxDeductionDetail::query()
            ->when($excludeDeductionCode, fn ($q) => $q->where('vendorTaxDeductionCode', '!=', $excludeDeductionCode))
            ->pluck('vendorPaymentId')
            ->flip();

        return VendorPayment::query()
            ->join('order', function ($join) {
                $join->on('order.code', '=', 'vendor_payment.orderCode')
                    ->whereNull('order.deleted_at');
            })
            ->join('fleet', function ($join) {
                $join->on('fleet.code', '=', 'order.fleetCode')
                    ->whereNull('fleet.deleted_at');
            })
            ->where('fleet.fleetCompanyCode', $fleetCompanyCode)
            ->whereNull('vendor_payment.deleted_at')
            ->select([
                'vendor_payment.id as code',
                DB::raw(VendorTaxController::NOTA_NUMBER_EXPR.' as notaNumber'),
                DB::raw(VendorTaxController::NOTA_DATE_EXPR.' as notaDate'),
                DB::raw('COALESCE(vendor_payment.amount, 0) as dpp'),
            ])
            ->orderByDesc('notaDate')
            ->get()
            ->map(fn ($nota) => [
                'code' => $nota->code,
                'notaNumber' => $nota->notaNumber ?: $nota->code,
                'notaDate' => $nota->notaDate ? \Carbon\Carbon::parse($nota->notaDate)->format('d-m-Y') : '-',
                'dpp' => (float) $nota->dpp,
                'linked' => $linkedCodes->has($nota->code),
            ])
            ->all();
    }

    /**
     * @param  array<int, string>  $notaCodes
     * @param  array<string, mixed>  $pphAmounts  peta vendorPaymentId => nominal PPh per nota (opsional)
     */
    private function syncDetails(VendorTaxDeduction $deduction, array $notaCodes, array $pphAmounts): void
    {
        $notaCodes = array_values(array_unique($notaCodes));

        $deduction->details()
            ->whereNotIn('vendorPaymentId', $notaCodes)
            ->delete();

        $existing = $deduction->details()->pluck('vendorPaymentId')->flip();

        foreach ($notaCodes as $notaCode) {
            $pph = $pphAmounts[$notaCode] ?? null;
            $digits = $pph === null ? '' : preg_replace('/\D/', '', (string) $pph);
            $pph = ($digits === '' || (int) $digits === 0) ? null : (int) $digits;

            if ($existing->has($notaCode)) {
                $deduction->details()->where('vendorPaymentId', $notaCode)->update(['pph_amount' => $pph]);
            } else {
                VendorTaxDeductionDetail::create([
                    'code' => GenerateCode::generateUniqueCode('PVD', 'vendor_tax_deduction_detail'),
                    'vendorTaxDeductionCode' => $deduction->code,
                    'vendorPaymentId' => $notaCode,
                    'pph_amount' => $pph,
                ]);
            }
        }
    }

    private function storeFile(UploadedFile $file): string
    {
        $name = str_replace(' ', '_', time().'_'.$file->getClientOriginalName());
        Storage::disk('public')->putFileAs('vendor-tax-deduction', $file, $name);

        return $name;
    }
}
