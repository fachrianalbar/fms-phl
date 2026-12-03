@extends('layouts.main', [
    'title' => $title,
    'pageTitle' => $title,
    'firstSegment' => 'Report',
    'secondSegment' => $title,
])

@push('style')
    @include('report.partials.maintenance-report-style')
@endpush

@section('content')
    <div class="col-sm-12">
        <div class="card border-0 shadow-sm" style="border-radius: 16px; overflow: hidden;">
            <div class="card-header bg-white py-3 border-bottom d-flex justify-content-between align-items-center"
                style="border-color: #e2e8f0;">
                <div>
                    <h4 class="mb-1 fw-bold text-dark d-flex align-items-center gap-2">
                        <i class="mdi mdi-file-document-outline text-primary fs-20"></i>
                        Detail Potongan Pajak
                    </h4>
                    <small class="text-muted">{{ $deduction->code }}</small>
                </div>

                <div class="d-flex gap-2">
                    <a href="{{ route('report.tax-deduction.edit', $deduction->id) }}"
                        class="btn btn-primary btn-sm d-inline-flex align-items-center gap-1">
                        <i class="mdi mdi-pencil-outline"></i> Edit
                    </a>
                    <a href="{{ route('report.tax-deduction.index') }}" class="btn btn-light btn-sm">Kembali</a>
                </div>
            </div>

            <div class="card-body p-4">
                @include('partials.alert')

                <div class="row g-3 mb-4">
                    <div class="col-md-3">
                        <small class="text-muted d-block">Pabrik</small>
                        <strong class="text-dark">{{ $deduction->customer?->name ?: '-' }}</strong>
                    </div>
                    <div class="col-md-3">
                        <small class="text-muted d-block">No Bukti Potong</small>
                        <strong class="text-dark font-monospace">{{ $deduction->withholding_tax_number ?: '-' }}</strong>
                    </div>
                    <div class="col-md-3">
                        <small class="text-muted d-block">Nominal Bukti Potong</small>
                        <strong class="text-primary font-monospace">Rp {{ number_format((float) $deduction->withholding_tax_amount, 0, ',', '.') }}</strong>
                    </div>
                    <div class="col-md-3">
                        <small class="text-muted d-block">Tgl Bukti Potong</small>
                        <strong class="text-dark font-monospace">{{ $deduction->withholding_tax_date ? $deduction->withholding_tax_date->format('d-m-Y') : '-' }}</strong>
                    </div>
                    <div class="col-md-6">
                        <small class="text-muted d-block">File Bukti Potong</small>
                        @if ($deduction->file_name)
                            <a href="{{ route('report.tax-deduction.file', $deduction->id) }}" target="_blank" class="text-primary">
                                <i class="mdi mdi-file-document-outline"></i> {{ $deduction->file_name }}
                            </a>
                        @else
                            <span class="text-muted">Tidak ada file</span>
                        @endif
                    </div>
                    <div class="col-md-6">
                        <small class="text-muted d-block">Keterangan</small>
                        <span class="text-dark">{{ $deduction->description ?: '-' }}</span>
                    </div>
                </div>

                <h6 class="fw-bold text-dark mb-2">Daftar Invoice ({{ $deduction->details->count() }})</h6>
                <div class="table-responsive custom-scrollbar">
                    <table class="table align-middle w-100 mb-0 maintenance-report-table">
                        <thead>
                            <tr>
                                <th class="text-center">No</th>
                                <th>No Invoice</th>
                                <th class="text-center">Tgl Invoice</th>
                                <th class="text-end">DPP</th>
                                <th class="text-end">PPh per Invoice</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($deduction->details as $i => $detail)
                                <tr>
                                    <td class="text-center">{{ $i + 1 }}</td>
                                    <td class="font-monospace fw-semibold text-dark">{{ $detail->invoice?->invoiceNumber ?: $detail->invoiceCode }}</td>
                                    <td class="text-center font-monospace">{{ $detail->invoice?->invoiceDate ? \Carbon\Carbon::parse($detail->invoice->invoiceDate)->format('d-m-Y') : '-' }}</td>
                                    <td class="text-end font-monospace">Rp {{ number_format((float) (($detail->invoice?->routeAmount ?? 0) + ($detail->invoice?->onChargeAmount ?? 0) > 0 ? (($detail->invoice?->routeAmount ?? 0) + ($detail->invoice?->onChargeAmount ?? 0)) : ($detail->invoice?->invoiceAmount ?? 0)), 0, ',', '.') }}</td>
                                    <td class="text-end font-monospace">{{ $detail->pph_amount !== null ? 'Rp '.number_format((float) $detail->pph_amount, 0, ',', '.') : '-' }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="5" class="text-center text-muted">Tidak ada invoice.</td>
                                </tr>
                            @endforelse
                        </tbody>
                        @if ($deduction->details->isNotEmpty())
                            <tfoot>
                                <tr>
                                    <th colspan="4" class="text-end">Total PPh per Invoice</th>
                                    <th class="text-end font-monospace">Rp {{ number_format((float) $deduction->details->sum('pph_amount'), 0, ',', '.') }}</th>
                                </tr>
                            </tfoot>
                        @endif
                    </table>
                </div>
            </div>
        </div>
    </div>
@endsection
