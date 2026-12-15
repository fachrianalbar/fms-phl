<?php

namespace App\Http\Requests\Report;

use Illuminate\Foundation\Http\FormRequest;

class UpdateFactoryTaxRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        // Hanya normalisasi field yang benar-benar dikirim, supaya simpan
        // faktur saja tidak mengosongkan data bukti potong (dan sebaliknya).
        $merged = [];
        if ($this->exists('tax_invoice_number')) {
            $merged['tax_invoice_number'] = $this->normalizeText($this->input('tax_invoice_number'));
        }
        if ($this->exists('withholding_tax_number')) {
            $merged['withholding_tax_number'] = $this->normalizeText($this->input('withholding_tax_number'));
        }
        if ($this->exists('withholding_tax_amount')) {
            $merged['withholding_tax_amount'] = $this->parseNominal($this->input('withholding_tax_amount'));
        }
        if ($this->exists('withholding_tax_date')) {
            $merged['withholding_tax_date'] = $this->normalizeText($this->input('withholding_tax_date'));
        }
        $this->merge($merged);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'tax_invoice_number' => ['nullable', 'string', 'max:100'],
            'withholding_tax_number' => ['nullable', 'string', 'max:100'],
            'withholding_tax_amount' => ['nullable', 'numeric', 'min:0'],
            'withholding_tax_date' => ['nullable', 'date'],
            'file' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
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
