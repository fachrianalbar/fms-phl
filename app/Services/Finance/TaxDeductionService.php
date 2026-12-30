<?php

namespace App\Services\Finance;

use App\Helpers\GenerateCode;
use App\Http\Controllers\Report\FactoryTaxController;
use App\Models\Finance\Invoice;
use App\Models\Finance\TaxDeduction;
use App\Models\Finance\TaxDeductionDetail;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class TaxDeductionService
{
    /**
     * @param  array{customerCode: string, withholding_tax_number: ?string, withholding_tax_amount: ?int, withholding_tax_date: ?string, description: ?string, invoiceCodes: array<int, string>, pph_amounts: array<string, mixed>}  $data
     */
    public function store(array $data, ?UploadedFile $file): TaxDeduction
    {
        return DB::transaction(function () use ($data, $file) {
            $deduction = TaxDeduction::create([
                'code' => GenerateCode::generateUniqueCode('PP', 'tax_deduction'),
                'customerCode' => $data['customerCode'],
                'withholding_tax_number' => $data['withholding_tax_number'] ?? null,
                'withholding_tax_amount' => $data['withholding_tax_amount'] ?? 0,
                'withholding_tax_date' => $data['withholding_tax_date'] ?? null,
                'file_name' => $file ? $this->storeFile($file) : null,
                'description' => $data['description'] ?? null,
            ]);

            $this->syncDetails($deduction, $data['invoiceCodes'], $data['pph_amounts'] ?? []);

            return $deduction;
        });
    }

    /**
     * @param  array{customerCode: string, withholding_tax_number: ?string, withholding_tax_amount: ?int, withholding_tax_date: ?string, description: ?string, invoiceCodes: array<int, string>, pph_amounts: array<string, mixed>}  $data
     */
    public function update(TaxDeduction $deduction, array $data, ?UploadedFile $file): TaxDeduction
    {
        return DB::transaction(function () use ($deduction, $data, $file) {
            $attributes = [
                'customerCode' => $data['customerCode'],
                'withholding_tax_number' => $data['withholding_tax_number'] ?? null,
                'withholding_tax_amount' => $data['withholding_tax_amount'] ?? 0,
                'withholding_tax_date' => $data['withholding_tax_date'] ?? null,
                'description' => $data['description'] ?? null,
            ];

            if ($file) {
                if ($deduction->file_name) {
                    Storage::disk('public')->delete('tax-deduction/'.$deduction->file_name);
                }
                $attributes['file_name'] = $this->storeFile($file);
            }

            $deduction->update($attributes);
            $this->syncDetails($deduction, $data['invoiceCodes'], $data['pph_amounts'] ?? []);

            return $deduction->refresh();
        });
    }

    public function destroy(TaxDeduction $deduction): void
    {
        DB::transaction(function () use ($deduction) {
            $deduction->details()->delete();
            $deduction->delete();
        });
    }

    /**
     * Daftar invoice milik pelanggan untuk picker di form, beserta DPP dan penanda
     * apakah invoice sudah tercakup potongan pajak lain.
     *
     * @return array<int, array{code: string, invoiceNumber: ?string, invoiceDate: ?string, dpp: float, linked: bool}>
     */
    public function invoicesForCustomer(string $customerCode, ?string $excludeDeductionCode = null): array
    {
        $linkedCodes = TaxDeductionDetail::query()
            ->when($excludeDeductionCode, fn ($q) => $q->where('taxDeductionCode', '!=', $excludeDeductionCode))
            ->pluck('invoiceCode')
            ->flip();

        return Invoice::query()
            ->where('customerCode', $customerCode)
            ->whereNull('deleted_at')
            ->select(['code', 'invoiceNumber', 'invoiceDate', DB::raw(FactoryTaxController::DPP_EXPR.' as dpp')])
            ->orderByDesc('invoiceDate')
            ->get()
            ->map(fn ($invoice) => [
                'code' => $invoice->code,
                'invoiceNumber' => $invoice->invoiceNumber ?: $invoice->code,
                'invoiceDate' => $invoice->invoiceDate ? \Carbon\Carbon::parse($invoice->invoiceDate)->format('d-m-Y') : '-',
                'dpp' => (float) $invoice->dpp,
                'linked' => $linkedCodes->has($invoice->code),
            ])
            ->all();
    }

    /**
     * @param  array<int, string>  $invoiceCodes
     * @param  array<string, mixed>  $pphAmounts  peta invoiceCode => nominal PPh per invoice (opsional)
     */
    private function syncDetails(TaxDeduction $deduction, array $invoiceCodes, array $pphAmounts): void
    {
        $invoiceCodes = array_values(array_unique($invoiceCodes));

        $deduction->details()
            ->whereNotIn('invoiceCode', $invoiceCodes)
            ->delete();

        $existing = $deduction->details()->pluck('invoiceCode')->flip();

        foreach ($invoiceCodes as $invoiceCode) {
            $pph = $pphAmounts[$invoiceCode] ?? null;
            $digits = $pph === null ? '' : preg_replace('/\D/', '', (string) $pph);
            $pph = ($digits === '' || (int) $digits === 0) ? null : (int) $digits;

            if ($existing->has($invoiceCode)) {
                $deduction->details()->where('invoiceCode', $invoiceCode)->update(['pph_amount' => $pph]);
            } else {
                TaxDeductionDetail::create([
                    'code' => GenerateCode::generateUniqueCode('PPD', 'tax_deduction_detail'),
                    'taxDeductionCode' => $deduction->code,
                    'invoiceCode' => $invoiceCode,
                    'pph_amount' => $pph,
                ]);
            }
        }
    }

    private function storeFile(UploadedFile $file): string
    {
        $name = str_replace(' ', '_', time().'_'.$file->getClientOriginalName());
        Storage::disk('public')->putFileAs('tax-deduction', $file, $name);

        return $name;
    }
}
