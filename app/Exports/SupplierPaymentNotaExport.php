<?php

namespace App\Exports;

use Illuminate\Contracts\View\View;
use Maatwebsite\Excel\Concerns\FromView;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;

class SupplierPaymentNotaExport implements FromView, ShouldAutoSize
{
    public function __construct(
        private readonly \App\Models\Purchasing\SupplierPaymentNota $nota,
        private readonly array $blocks,
        private readonly int $grandTotal,
    ) {}

    public function view(): View
    {
        return view('purchasing.supplier-payment-nota.excel', [
            'nota' => $this->nota,
            'blocks' => $this->blocks,
            'grandTotal' => $this->grandTotal,
        ]);
    }
}
