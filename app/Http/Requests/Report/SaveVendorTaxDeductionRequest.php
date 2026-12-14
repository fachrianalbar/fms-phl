<?php

namespace App\Http\Requests\Report;

use Illuminate\Foundation\Http\FormRequest;

class SaveVendorTaxDeductionRequest extends FormRequest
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
            'paymentIds' => ['required', 'array', 'min:1'],
            'paymentIds.*' => ['string', 'exists:vendor_payment,id'],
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
            'paymentIds.required' => 'Pilih minimal satu pembayaran vendor.',
            'paymentIds.min' => 'Pilih minimal satu pembayaran vendor.',
            'file.mimes' => 'File bukti potong harus berupa PDF, JPG, atau PNG.',
            'file.max' => 'Ukuran file bukti potong maksimal 5 MB.',
        ];
    }
}
