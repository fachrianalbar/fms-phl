@extends('layouts.main', [
    'title' => $title,
    'pageTitle' => $title,
    'firstSegment' => 'Report',
    'secondSegment' => $title,
])

@push('style')
    @include('report.partials.maintenance-report-style')
    <style>
        .sp-block-table { max-height: 420px; overflow-y: auto; overflow-x: hidden; scrollbar-gutter: stable; }
        .sp-block-table thead th {
            position: sticky; top: 0; z-index: 1;
            background: #f8fafc; box-shadow: inset 0 -1px 0 #e2e8f0;
        }
        .sp-block-table tfoot td {
            position: sticky; bottom: 0;
            background: #f8fafc; box-shadow: inset 0 1px 0 #e2e8f0;
        }
        .sp-block-table table { font-size: .75rem; table-layout: fixed; width: 100%; }
        .sp-block-table th:nth-child(1), .sp-block-table td:nth-child(1) { width: 34%; }
        .sp-block-table th:nth-child(2), .sp-block-table td:nth-child(2) { width: 20%; }
        .sp-block-table th:nth-child(3), .sp-block-table td:nth-child(3) { width: 23%; }
        .sp-block-table th:nth-child(4), .sp-block-table td:nth-child(4) { width: 23%; }
        .sp-item { display: block; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .sp-block-table td, .sp-block-table th { padding: .3rem .35rem; vertical-align: middle; overflow: hidden; text-overflow: ellipsis; }
        .sp-amount { font-variant-numeric: tabular-nums; white-space: nowrap; padding-right: .4rem !important; }
        .sp-dot { display:inline-block; width:8px; height:8px; border-radius:50%; flex:0 0 auto; }
        .sp-dot-lunas { background:#198754; } .sp-dot-belum { background:#f59e0b; } .sp-dot-none { background:#adb5bd; }
        @media (max-width: 991.98px) { .sp-block-table table { font-size: .68rem; } }
        .sp-supplier-toggle { cursor: pointer; }
        .sp-supplier-toggle .mdi-chevron-down { transition: transform .2s ease; }
        .sp-supplier-toggle[aria-expanded="true"] .mdi-chevron-down { transform: rotate(180deg); }
    </style>
@endpush

@section('content')
    <div class="col-sm-12">
        <div class="card border-0 shadow-sm" style="border-radius: 16px; overflow: hidden;">
            <div class="card-header bg-white py-3 border-bottom d-flex justify-content-between align-items-center"
                style="border-color: #e2e8f0;">
                <div>
                    <h4 class="mb-1 fw-bold text-dark d-flex align-items-center gap-2">
                        <i class="mdi mdi-bank-transfer-out text-primary fs-20"></i>
                        {{ $title }}
                    </h4>
                    <small class="text-muted">Tagihan pemakaian item supplier per perusahaan armada
                        (Mobil PT Wijaya, Mobil Pribadi, Mobil PT PHL) seperti rekap manual</small>
                </div>

                <div class="d-flex align-items-center gap-2">
                    <a href="{{ route('report.supplier-payment.pdf', request()->query()) }}" target="_blank"
                        class="btn btn-sm btn-outline-danger d-inline-flex align-items-center gap-1">
                        <i class="mdi mdi-file-pdf-box fs-14"></i> Cetak PDF
                    </a>
                    <a href="{{ route('report.supplier-payment.excel', request()->query()) }}" target="_blank"
                        class="btn btn-sm btn-success d-inline-flex align-items-center gap-1">
                        <i class="mdi mdi-file-excel fs-14"></i> Export Excel
                    </a>
                </div>
            </div>

            <div class="card-body p-4">
                @include('partials.alert')

                <form method="GET" action="{{ route('report.supplier-payment.index') }}">
                    <div class="row g-3 align-items-end mb-4">
                        <div class="col-xl-4 col-md-6">
                            <label class="filter-label" for="supplierCode">Supplier</label>
                            <select class="form-select select2-filter" id="supplierCode" name="supplierCode"
                                data-placeholder="Semua Supplier">
                                <option value="">Semua Supplier</option>
                                @foreach ($suppliers as $supplier)
                                    <option value="{{ $supplier->code }}"
                                        @selected($filters['supplierCode'] === $supplier->code)>
                                        {{ $supplier->name }}
                                    </option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-xl-2 col-md-6">
                            <label class="filter-label" for="startDate">Tanggal Mulai</label>
                            <input type="date" class="form-control" id="startDate" name="startDate"
                                value="{{ $filters['startDate'] }}">
                        </div>
                        <div class="col-xl-2 col-md-6">
                            <label class="filter-label" for="endDate">Tanggal Akhir</label>
                            <input type="date" class="form-control" id="endDate" name="endDate"
                                value="{{ $filters['endDate'] }}">
                        </div>
                        <div class="col-xl-2 col-md-6">
                            <label class="filter-label" for="status">Status Bayar</label>
                            <select class="form-select" id="status" name="status">
                                <option value="">Semua</option>
                                @foreach ($statusLabels as $value => $label)
                                    <option value="{{ $value }}" @selected($filters['status'] === $value)>
                                        {{ $label }}
                                    </option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-xl-2 col-md-6 d-flex gap-2">
                            <button type="submit" class="btn btn-primary">
                                <i class="mdi mdi-filter-variant me-1"></i>Filter
                            </button>
                            <a href="{{ route('report.supplier-payment.index') }}" class="btn btn-outline-secondary">
                                Reset
                            </a>
                        </div>
                    </div>
                </form>

                @if ($grouped->isNotEmpty())
                    {{-- Ringkasan per supplier --}}
                    <div class="table-responsive border rounded-3 mb-4">
                        <table class="table table-sm table-hover mb-0 align-middle">
                            <thead class="bg-light">
                                <tr>
                                    <th>Supplier</th>
                                    <th class="text-end">Baris</th>
                                    <th class="text-end">Lunas</th>
                                    <th class="text-end">Belum</th>
                                    <th class="text-end">Tanpa PO</th>
                                    <th class="text-end">Total Tagihan</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($grouped as $supplier)
                                    <tr>
                                        <td class="fw-semibold">
                                            <a href="#supplier-{{ $supplier['supplierCode'] }}" class="text-decoration-none">
                                                {{ $supplier['supplierName'] }}
                                            </a>
                                        </td>
                                        <td class="text-end">{{ number_format($supplier['rowCount'], 0, ',', '.') }}</td>
                                        <td class="text-end sp-amount text-success">
                                            {{ number_format($supplier['statusTotals']['lunas']['amount'] ?? 0, 0, ',', '.') }}
                                        </td>
                                        <td class="text-end sp-amount text-warning">
                                            {{ number_format($supplier['statusTotals']['belum']['amount'] ?? 0, 0, ',', '.') }}
                                        </td>
                                        <td class="text-end sp-amount text-muted">
                                            {{ number_format($supplier['statusTotals']['none']['amount'] ?? 0, 0, ',', '.') }}
                                        </td>
                                        <td class="text-end sp-amount fw-bold">
                                            {{ number_format($supplier['total'], 0, ',', '.') }}
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                            <tfoot>
                                <tr class="fw-bold bg-light">
                                    <td>Grand Total</td>
                                    <td class="text-end">{{ number_format($grouped->sum('rowCount'), 0, ',', '.') }}</td>
                                    <td colspan="3"></td>
                                    <td class="text-end sp-amount">
                                        Rp{{ number_format($grandTotal, 0, ',', '.') }}
                                    </td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                @endif

                @if ($grouped->isNotEmpty())
                    <div class="d-flex gap-3 small text-muted mb-2">
                        <span><span class="sp-dot sp-dot-lunas"></span> Lunas</span>
                        <span><span class="sp-dot sp-dot-belum"></span> Belum lunas</span>
                        <span><span class="sp-dot sp-dot-none"></span> Tanpa PO</span>
                    </div>
                @endif

                @forelse ($grouped as $supplier)
                    @php $collapseId = 'supplier-' . $supplier['supplierCode']; @endphp
                    <div class="border rounded-3 mb-3 overflow-hidden" id="{{ $collapseId }}">
                        <div class="sp-supplier-toggle d-flex flex-wrap justify-content-between align-items-center gap-2 px-3 py-2 bg-light"
                            data-bs-toggle="collapse" data-bs-target="#{{ $collapseId }}-body"
                            aria-expanded="{{ $loop->first ? 'true' : 'false' }}">
                            <span class="fw-bold text-dark">
                                <i class="mdi mdi-chevron-down me-1"></i>
                                Tagihan {{ $supplier['supplierName'] }}
                                <small class="text-muted fw-normal">({{ $supplier['rowCount'] }} baris)</small>
                                @if (! empty($supplier['supplierBankAccountNumber']))
                                    <small class="d-block text-muted fw-normal">
                                        <i class="mdi mdi-bank-outline"></i>
                                        Bayar ke: {{ $supplier['supplierBankName'] }} {{ $supplier['supplierBankAccountNumber'] }}
                                        @if (! empty($supplier['supplierBankAccountName']))
                                            a.n. {{ $supplier['supplierBankAccountName'] }}
                                        @endif
                                    </small>
                                @endif
                            </span>
                            <span class="d-flex gap-2">
                                @foreach ($statusLabels as $value => $label)
                                    @isset($supplier['statusTotals'][$value])
                                        <span class="badge {{ $value === 'lunas' ? 'bg-success-subtle text-success' : ($value === 'belum' ? 'bg-warning-subtle text-warning' : 'bg-secondary-subtle text-secondary') }} border px-2 py-1">
                                            {{ $label }}: Rp{{ number_format($supplier['statusTotals'][$value]['amount'], 0, ',', '.') }}
                                        </span>
                                    @endisset
                                @endforeach
                                <span class="badge bg-primary-subtle text-primary border px-2 py-1">
                                    Total: Rp{{ number_format($supplier['total'], 0, ',', '.') }}
                                </span>
                            </span>
                        </div>

                        <div class="collapse {{ $loop->first ? 'show' : '' }}" id="{{ $collapseId }}-body">
                            <div class="row g-3 p-3 align-items-start">
                                @foreach ($supplier['blocks'] as $block)
                                    <div class="col-xl-4 col-lg-6">
                                        <div class="border rounded-3 overflow-hidden">
                                            <div class="bg-light text-center fw-bold py-2 border-bottom">
                                                {{ $block['label'] }}
                                                <small class="text-muted fw-normal">
                                                    ({{ $block['rows']->count() }} baris)
                                                </small>
                                            </div>
                                            <div class="sp-block-table">
                                                <table class="table table-sm table-striped mb-0 align-middle">
                                                    <thead>
                                                        <tr>
                                                            <th>PO</th>
                                                            <th>Tanggal</th>
                                                            <th>Plat mobil</th>
                                                            <th class="text-end">Harga</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody>
                                                        @forelse ($block['rows'] as $row)
                                                            <tr>
                                                                <td>
                                                                    <span class="d-flex align-items-center gap-1" style="min-width:0">
                                                                    <span class="sp-dot sp-dot-{{ $row->paymentStatus }}" title="{{ $statusLabels[$row->paymentStatus] }}"></span>
                                                                    <span class="sp-item" title="{{ $row->poCodes ?: '-' }}">{{ $row->poCodes ?: '-' }}</span>
                                                                    </span>
                                                                </td>
                                                                <td class="text-nowrap">
                                                                    {{ \Carbon\Carbon::parse($row->date)->format('d/m/Y') }}
                                                                </td>
                                                                <td class="text-nowrap fw-semibold">{{ $row->plateNumber }}</td>
                                                                <td class="text-end sp-amount">
                                                                    {{ number_format($row->amount, 0, ',', '.') }}
                                                                </td>
                                                            </tr>
                                                        @empty
                                                            <tr>
                                                                <td colspan="4" class="text-center text-muted py-3">
                                                                    Tidak ada data
                                                                </td>
                                                            </tr>
                                                        @endforelse
                                                    </tbody>
                                                    <tfoot>
                                                        <tr class="fw-bold">
                                                            <td colspan="3" class="text-center">
                                                                TOTAL
                                                                @if ($block['allPaid'])
                                                                    <span class="badge bg-success-subtle text-success border ms-1">LUNAS</span>
                                                                @endif
                                                            </td>
                                                            <td class="text-end sp-amount">
                                                                {{ number_format($block['total'], 0, ',', '.') }}
                                                            </td>
                                                        </tr>
                                                    </tfoot>
                                                </table>
                                            </div>
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    </div>
                @empty
                    <div class="text-center text-muted py-5">
                        <i class="mdi mdi-inbox-outline fs-24 d-block mb-2"></i>
                        Tidak ada tagihan supplier pada filter ini.
                    </div>
                @endforelse
            </div>
        </div>
    </div>
@endsection

@push('script')
    <script>
        $(function () {
            $('.select2-filter').select2({ width: '100%', allowClear: true });
        });
    </script>
@endpush
