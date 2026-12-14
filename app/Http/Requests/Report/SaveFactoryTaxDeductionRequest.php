<?php

namespace App\Http\Requests\Report;

use Illuminate\Foundation\Http\FormRequest;

class SaveFactoryTaxDeductionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'withholding_tax_number' => ['required', 'string', 'max:100'],
            'withholding_tax_date' => ['required', 'date'],
            'tax_invoice_number' => ['nullable', 'string', 'max:100'],
            'file' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
            'invoiceCodes' => ['required', 'array', 'min:1'],
            'invoiceCodes.*' => ['string', 'exists:invoice,code'],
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
            'withholding_tax_number.required' => 'No Bukti Potong wajib diisi.',
            'withholding_tax_date.required' => 'Tgl Bukti Potong wajib diisi.',
            'invoiceCodes.required' => 'Pilih minimal satu invoice.',
            'invoiceCodes.min' => 'Pilih minimal satu invoice.',
            'file.mimes' => 'File bukti potong harus berupa PDF, JPG, atau PNG.',
            'file.max' => 'Ukuran file bukti potong maksimal 5 MB.',
        ];
    }
}
