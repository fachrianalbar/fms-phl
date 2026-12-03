<?php

namespace App\Http\Requests\Report;

use Illuminate\Foundation\Http\FormRequest;

class VendorTaxDeductionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'withholding_tax_number' => $this->normalizeText($this->input('withholding_tax_number')),
            'withholding_tax_amount' => $this->parseNominal($this->input('withholding_tax_amount')),
            'withholding_tax_date' => $this->normalizeText($this->input('withholding_tax_date')),
            'description' => $this->normalizeText($this->input('description')),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'fleetCompanyCode' => ['required', 'string', 'exists:fleet_company,code'],
            'withholding_tax_number' => ['nullable', 'string', 'max:100'],
            'withholding_tax_amount' => ['nullable', 'numeric', 'min:0'],
            'withholding_tax_date' => ['nullable', 'date'],
            'description' => ['nullable', 'string'],
            'file' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:4096'],
            'notaCodes' => ['required', 'array', 'min:1'],
            'notaCodes.*' => ['string', 'exists:vendor_payment,id'],
            'pph_amounts' => ['nullable', 'array'],
            'pph_amounts.*' => ['nullable'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'fleetCompanyCode.required' => 'Vendor wajib dipilih.',
            'notaCodes.required' => 'Pilih minimal satu nota.',
            'notaCodes.min' => 'Pilih minimal satu nota.',
            'file.mimes' => 'File bukti potong harus berupa JPG, PNG, atau PDF.',
            'file.max' => 'Ukuran file bukti potong maksimal 4 MB.',
        ];
    }

    private function normalizeText(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function parseNominal(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $t = trim($value);
        if ($t === '') {
            return null;
        }

        if (! preg_match('/^-?\d{1,3}(\.\d{3})*$/', $t) && ! preg_match('/^-?\d+$/', $t)) {
            return $value;
        }

        return (int) str_replace('.', '', $t);
    }
}
