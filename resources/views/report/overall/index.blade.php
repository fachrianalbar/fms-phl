@extends('layouts.main', [
    'title' => $title,
    'pageTitle' => $title,
    'firstSegment' => 'Report',
    'secondSegment' => $title,
])

@push('style')
    @include('report.partials.maintenance-report-style')
    <style>
        #dt-overall {
            width: max-content !important;
            min-width: 100%;
        }

        #dt-overall thead th {
            padding: 10px 18px;
        }

        #dt-overall thead tr.group-header th {
            text-align: center;
            font-size: 11.5px;
            letter-spacing: 0.6px;
            padding: 9px 18px;
            border-right: 1px solid #cbd5e1;
        }

        #dt-overall thead tr:not(.group-header) th {
            border-right: 1px solid #e2e8f0;
        }

        #dt-overall tbody td {
            padding: 8px 18px;
            border-right: 1px solid #f1f5f9;
        }

        #dt-overall th.col-no { min-width: 56px; }
        #dt-overall th.col-date { min-width: 120px; }
        #dt-overall th.col-plate { min-width: 135px; }
        #dt-overall th.col-text-sm { min-width: 135px; }
        #dt-overall th.col-text-md { min-width: 175px; }
        #dt-overall th.col-text-lg { min-width: 215px; }
        #dt-overall th.col-qty { min-width: 95px; }
        #dt-overall th.col-money { min-width: 145px; }
        #dt-overall th.col-status { min-width: 125px; }

        #dt-overall th.grp-end,
        #dt-overall td.grp-end {
            border-right: 2px solid #cbd5e1 !important;
        }

        #dt-overall thead th.grp-order { background-color: #eef2ff; color: #3730a3; }
        #dt-overall thead th.grp-factory { background-color: #ecfdf5; color: #065f46; }
        #dt-overall thead th.grp-commission { background-color: #fefce8; color: #854d0e; }
        #dt-overall thead th.grp-vendor { background-color: #fff7ed; color: #9a3412; }
        #dt-overall thead th.grp-summary { background-color: #f1f5f9; color: #0f172a; }
        #dt-overall tfoot td {
            padding: 10px 18px;
            white-space: nowrap;
            font-size: 12.5px;
            background-color: #f8fafc;
            border-top: 2px solid #cbd5e1;
            border-right: 1px solid #e2e8f0;
        }
        .overall-table-scroll {
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
        }

        html[data-bs-theme="dark"] #dt-overall thead tr:not(.group-header) th,
        html[data-bs-theme="dark"] #dt-overall tbody td,
        html[data-bs-theme="dark"] #dt-overall tfoot td {
            border-right-color: var(--bs-border-color) !important;
        }
        html[data-bs-theme="dark"] #dt-overall th.grp-end,
        html[data-bs-theme="dark"] #dt-overall td.grp-end {
            border-right-color: rgba(148, 163, 184, 0.45) !important;
        }
        html[data-bs-theme="dark"] #dt-overall tfoot td {
            background-color: var(--bs-tertiary-bg) !important;
            border-top-color: var(--bs-border-color) !important;
            color: var(--bs-body-color) !important;
        }

        html[data-bs-theme="dark"] #dt-overall thead th.grp-order { background-color: rgba(79, 70, 229, 0.25) !important; color: #c7d2fe !important; }
        html[data-bs-theme="dark"] #dt-overall thead th.grp-factory { background-color: rgba(16, 185, 129, 0.22) !important; color: #a7f3d0 !important; }
        html[data-bs-theme="dark"] #dt-overall thead th.grp-commission { background-color: rgba(245, 158, 11, 0.22) !important; color: #fde68a !important; }
        html[data-bs-theme="dark"] #dt-overall thead th.grp-vendor { background-color: rgba(249, 115, 22, 0.22) !important; color: #fed7aa !important; }
        html[data-bs-theme="dark"] #dt-overall thead th.grp-summary { background-color: rgba(148, 163, 184, 0.2) !important; color: #f8fafc !important; }
        html[data-bs-theme="dark"] #dt-overall thead tr.group-header th { border-right-color: var(--bs-border-color) !important; }
    </style>
@endpush

@section('content')
    <div class="col-sm-12">
        <div class="card border-0 shadow-sm" style="border-radius: 16px; overflow: hidden;">
            <div class="card-header bg-white py-3 border-bottom d-flex justify-content-between align-items-center"
                style="border-color: #e2e8f0;">
                <div>
                    <h4 class="mb-1 fw-bold text-dark d-flex align-items-center gap-2">
                        <i class="mdi mdi-table-large text-primary fs-20"></i>
                        {{ $title }}
                    </h4>
                    <small class="text-muted">Rekap end-to-end per order: Info Order, Piutang Pabrik, Komisi, Nota Pembayaran Vendor, dan Untung</small>
                </div>

                <div class="d-flex align-items-center gap-2">
                    <a href="{{ route('report.overall.excel') }}" target="_blank" id="export-excel"
                        class="btn btn-icon btn-sm bg-success-subtle" data-bs-toggle="tooltip" title="Export Excel">
                        <i class="mdi mdi-file-excel fs-14 text-success"></i>
                    </a>
                    <a href="{{ route('report.overall.pdf') }}" target="_blank" id="export-pdf"
                        class="btn btn-icon btn-sm bg-danger-subtle" data-bs-toggle="tooltip" title="Export PDF">
                        <i class="mdi mdi-file-pdf-box fs-14 text-danger"></i>
                    </a>
                </div>
            </div>

            <div class="card-body p-4">
                @include('partials.alert')

                <div class="filter-card">
                    <button type="button" class="filter-card-header" data-bs-toggle="collapse"
                        data-bs-target="#overallReportFilterCollapse" aria-expanded="false"
                        aria-controls="overallReportFilterCollapse">
                        <span class="filter-card-heading">
                            <i class="mdi mdi-filter-variant"></i>
                            <strong>Filter Data</strong>
                            <small>Periode muat, no. kendaraan, pabrik, pemilik kendaraan, dan status pelunasan</small>
                        </span>
                        <i class="mdi mdi-chevron-down filter-card-chevron"></i>
                    </button>

                    <div class="collapse filter-collapse" id="overallReportFilterCollapse">
                        <div class="filter-collapse-body">
                            <div id="filterForm">
                                <div class="row g-3">
                                    <div class="col-xl-3 col-md-6">
                                        <label class="filter-label" for="startDate">Tanggal Muat Dari</label>
                                        <input class="form-control filter-control" id="startDate" type="text"
                                            placeholder="Pilih tanggal mulai">
                                    </div>

                                    <div class="col-xl-3 col-md-6">
                                        <label class="filter-label" for="endDate">Tanggal Muat Sampai</label>
                                        <input class="form-control filter-control" id="endDate" type="text"
                                            placeholder="Pilih tanggal akhir">
                                    </div>

                                    <div class="col-xl-3 col-md-6">
                                        <label class="filter-label" for="plateNumber">No. Kendaraan</label>
                                        <select class="form-select select2-filter" id="plateNumber" data-placeholder="Semua No. Kendaraan">
                                            <option value="">Semua No. Kendaraan</option>
                                            @foreach ($plateNumbers as $plate)
                                                <option value="{{ $plate }}">{{ $plate }}</option>
                                            @endforeach
                                        </select>
                                    </div>

                                    <div class="col-xl-3 col-md-6">
                                        <label class="filter-label" for="customerCode">Pabrik</label>
                                        <select class="form-select select2-filter" id="customerCode" data-placeholder="Semua Pabrik">
                                            <option value="">Semua Pabrik</option>
                                            @foreach ($customers as $customer)
                                                <option value="{{ $customer->code }}">{{ $customer->name }}</option>
                                            @endforeach
                                        </select>
                                    </div>

                                    <div class="col-xl-3 col-md-6">
                                        <label class="filter-label" for="fleetCompanyCode">Pemilik Kendaraan</label>
                                        <select class="form-select select2-filter" id="fleetCompanyCode" data-placeholder="Semua Pemilik">
                                            <option value="">Semua Pemilik</option>
                                            @foreach ($fleetCompanies as $company)
                                                <option value="{{ $company->code }}">
                                                    {{ $company->name }}{{ $company->type ? ' (' . $company->type . ')' : '' }}
                                                </option>
                                            @endforeach
                                        </select>
                                    </div>

                                    <div class="col-xl-3 col-md-6">
                                        <label class="filter-label" for="factoryStatus">Status Lunas Pabrik</label>
                                        <select class="form-select select2-filter" id="factoryStatus" data-placeholder="Semua Status">
                                            <option value="">Semua Status</option>
                                            <option value="paid">Lunas</option>
                                            <option value="unpaid">Belum Lunas</option>
                                        </select>
                                    </div>

                                    <div class="col-xl-3 col-md-6">
                                        <label class="filter-label" for="vendorStatus">Status Lunas Vendor</label>
                                        <select class="form-select select2-filter" id="vendorStatus" data-placeholder="Semua Status">
                                            <option value="">Semua Status</option>
                                            <option value="paid">Lunas</option>
                                            <option value="unpaid">Belum Lunas</option>
                                        </select>
                                    </div>

                                    <div class="col-xl-3 col-md-6 d-flex align-items-end justify-content-md-end gap-2">
                                        <button class="btn btn-filter-primary flex-grow-1 flex-md-grow-0" type="button" id="btnFilter">
                                            <i class="mdi mdi-filter-outline"></i> Terapkan Filter
                                        </button>
                                        <button class="btn btn-filter-reset" type="button" id="btnResetFilter"
                                            data-bs-toggle="tooltip" title="Reset Filter">
                                            <i class="mdi mdi-refresh"></i>
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div>
                    <table class="table align-middle w-100 mb-0 maintenance-report-table" id="dt-overall">
                        <thead>
                            <tr class="group-header">
                                <th rowspan="2" class="text-center col-no grp-end">No</th>
                                <th colspan="8" class="grp-order grp-end">Info Order</th>
                                <th colspan="11" class="grp-factory grp-end">Pabrik (Piutang)</th>
                                <th colspan="4" class="grp-commission grp-end">Komisi</th>
                                <th colspan="11" class="grp-vendor grp-end">Customer / Nota Pembayaran Vendor</th>
                                <th colspan="2" class="grp-summary">Ringkasan</th>
                            </tr>
                            <tr>
                                {{-- Info Order (8) --}}
                                <th class="text-center col-date">Tanggal Muat</th>
                                <th class="col-plate">No. Kendaraan</th>
                                <th class="col-text-md">Pabrik</th>
                                <th class="col-text-md">Jenis Barang</th>
                                <th class="col-text-sm">Dari</th>
                                <th class="col-text-sm">Tujuan</th>
                                <th class="col-text-lg">Pemilik Kendaraan</th>
                                <th class="col-text-lg grp-end">Nama Ekspedisi di Pabrik</th>
                                {{-- Pabrik (11) --}}
                                <th class="text-end col-qty">Tonase</th>
                                <th class="text-end col-money">Ongkos</th>
                                <th class="text-end col-money">Biaya Ditagihkan</th>
                                <th class="text-end col-money">Jumlah</th>
                                <th class="text-end col-money">Pajak</th>
                                <th class="text-end col-money">Klaim</th>
                                <th class="text-end col-money">Total Jumlah</th>
                                <th class="col-text-md">No. Invoice</th>
                                <th class="text-end col-money">DP</th>
                                <th class="text-center col-date">Tgl Bayar</th>
                                <th class="text-center col-status grp-end">Lunas/Belum</th>
                                {{-- Komisi (4) --}}
                                <th class="col-text-md">Nama</th>
                                <th class="text-end col-money">Komisi</th>
                                <th class="text-center col-date">Tgl Bayar</th>
                                <th class="text-center col-status grp-end">Lunas/Belum</th>
                                {{-- Vendor (11) --}}
                                <th class="text-end col-qty">Tonase Barang</th>
                                <th class="text-end col-money">Ongkos Barang</th>
                                <th class="text-end col-money">Biaya Ditagihkan</th>
                                <th class="text-end col-money">Jumlah Harga</th>
                                <th class="text-end col-money">Pajak</th>
                                <th class="text-end col-money">Total Jumlah</th>
                                <th class="text-center col-date">Tgl Terima SJ</th>
                                <th class="col-text-md">No. Nota Pembayaran</th>
                                <th class="text-end col-money">DP</th>
                                <th class="text-center col-date">Tgl Bayar</th>
                                <th class="text-center col-status grp-end">Lunas/Belum</th>
                                {{-- Ringkasan (2) --}}
                                <th class="text-end col-money">Untung</th>
                                <th class="col-text-lg">Keterangan</th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                        <tfoot>
                            <tr class="fw-bold">
                                <td colspan="9" class="text-end grp-end">GRAND TOTAL</td>
                                <td class="text-end font-monospace" data-total-key="factory_tonase" data-format="tonase">-</td>
                                <td class="text-end font-monospace" data-total-key="factory_oa" data-format="rupiah">-</td>
                                <td class="text-end font-monospace" data-total-key="factory_on_charge" data-format="rupiah">-</td>
                                <td class="text-end font-monospace" data-total-key="factory_amount" data-format="rupiah">-</td>
                                <td class="text-end font-monospace" data-total-key="factory_tax" data-format="rupiah">-</td>
                                <td class="text-end font-monospace" data-total-key="factory_claim" data-format="rupiah">-</td>
                                <td class="text-end font-monospace" data-total-key="factory_total" data-format="rupiah">-</td>
                                <td></td>
                                <td class="text-end font-monospace" data-total-key="factory_dp" data-format="rupiah">-</td>
                                <td colspan="2" class="grp-end"></td>
                                <td></td>
                                <td class="text-end font-monospace" data-total-key="commission_amount" data-format="rupiah">-</td>
                                <td colspan="2" class="grp-end"></td>
                                <td class="text-end font-monospace" data-total-key="vendor_tonase" data-format="tonase">-</td>
                                <td class="text-end font-monospace" data-total-key="vendor_oa" data-format="rupiah">-</td>
                                <td class="text-end font-monospace" data-total-key="vendor_on_charge" data-format="rupiah">-</td>
                                <td class="text-end font-monospace" data-total-key="vendor_amount" data-format="rupiah">-</td>
                                <td class="text-end font-monospace" data-total-key="vendor_tax" data-format="rupiah">-</td>
                                <td class="text-end font-monospace" data-total-key="vendor_total" data-format="rupiah">-</td>
                                <td colspan="2"></td>
                                <td class="text-end font-monospace" data-total-key="vendor_dp" data-format="rupiah">-</td>
                                <td colspan="2" class="grp-end"></td>
                                <td class="text-end font-monospace" data-total-key="profit" data-format="rupiah">-</td>
                                <td></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>
    </div>
    {{-- Modal progress download export --}}
    <div class="modal fade" id="downloadProgressModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static" data-bs-keyboard="false">
        <div class="modal-dialog modal-dialog-centered modal-sm">
            <div class="modal-content border-0 shadow">
                <div class="modal-body text-center py-4 px-4">
                    <div class="mb-3">
                        <span class="avatar-sm d-inline-flex align-items-center justify-content-center rounded-circle bg-primary-subtle">
                            <i class="mdi mdi-download fs-20 text-primary" id="downloadProgressIcon"></i>
                        </span>
                    </div>
                    <h6 class="fw-bold mb-1" id="downloadProgressTitle">Menyiapkan file...</h6>
                    <p class="text-muted fs-12 mb-3" id="downloadProgressStatus">Server sedang membuat file, mohon tunggu.</p>
                    <div class="progress mb-2" style="height: 10px;">
                        <div class="progress-bar progress-bar-striped progress-bar-animated" id="downloadProgressBar"
                            role="progressbar" style="width: 100%" aria-valuemin="0" aria-valuemax="100"></div>
                    </div>
                    <div class="d-flex justify-content-between fs-12 text-muted">
                        <span id="downloadProgressBytes">0 KB</span>
                        <span class="fw-semibold" id="downloadProgressPercent"></span>
                    </div>
                    <button type="button" class="btn btn-sm btn-light mt-3" id="downloadProgressCancel">Batal</button>
                </div>
            </div>
        </div>
    </div>
@endsection

@push('script')
    @include('report.partials.maintenance-report-script')
    <script>
        $(document).ready(function() {
            const filter = initMaintenanceReportFilter([
                'startDate',
                'endDate',
                'plateNumber',
                'customerCode',
                'fleetCompanyCode',
                'factoryStatus',
                'vendorStatus'
            ]);

            const table = $('#dt-overall').DataTable({
                processing: true,
                serverSide: true,
                autoWidth: false,
                pageLength: 25,
                ordering: false,
                dom: "<'row'<'col-sm-12 col-md-6'l><'col-sm-12 col-md-6'f>><'row dt-row'<'col-sm-12'<'table-responsive custom-scrollbar overall-table-scroll'tr>>><'row'<'col-sm-12 col-md-5'i><'col-sm-12 col-md-7'p>>",
                initComplete: function() {
                    $('#dt-overall_wrapper .overall-table-scroll').attr({
                        tabindex: '0',
                        role: 'region',
                        'aria-label': 'Tabel Laporan Keseluruhan'
                    });
                },
                ajax: {
                    url: "{{ route('dt.report-overall') }}",
                    data: function(d) {
                        Object.assign(d, filter.getFilters());
                    }
                },
                columns: [
                    { data: 'DT_RowIndex', className: 'text-center grp-end', searchable: false },
                    { data: 'order_date', className: 'text-center font-monospace' },
                    { data: 'plate_number', className: 'font-monospace fw-semibold text-dark' },
                    { data: 'customer_name', className: 'fw-medium' },
                    { data: 'material_name' },
                    { data: 'origin' },
                    { data: 'destination' },
                    { data: 'fleet_owner' },
                    { data: 'expedition_name', className: 'grp-end' },
                    { data: 'factory_tonase', className: 'text-end font-monospace' },
                    { data: 'factory_oa', className: 'text-end font-monospace' },
                    { data: 'factory_on_charge', className: 'text-end font-monospace' },
                    { data: 'factory_amount', className: 'text-end font-monospace' },
                    { data: 'factory_tax', className: 'text-end font-monospace' },
                    { data: 'factory_claim', className: 'text-end font-monospace' },
                    { data: 'factory_total', className: 'text-end font-monospace fw-bold text-dark' },
                    { data: 'factory_invoice_no', className: 'font-monospace' },
                    { data: 'factory_dp', className: 'text-end font-monospace' },
                    { data: 'factory_payment_date', className: 'text-center font-monospace' },
                    { data: 'factory_status', className: 'text-center grp-end' },
                    { data: 'commission_name' },
                    { data: 'commission_amount', className: 'text-end font-monospace' },
                    { data: 'commission_payment_date', className: 'text-center font-monospace' },
                    { data: 'commission_status', className: 'text-center grp-end' },
                    { data: 'vendor_tonase', className: 'text-end font-monospace' },
                    { data: 'vendor_oa', className: 'text-end font-monospace' },
                    { data: 'vendor_on_charge', className: 'text-end font-monospace' },
                    { data: 'vendor_amount', className: 'text-end font-monospace' },
                    { data: 'vendor_tax', className: 'text-end font-monospace' },
                    { data: 'vendor_total', className: 'text-end font-monospace fw-bold text-dark' },
                    { data: 'vendor_return_date', className: 'text-center font-monospace' },
                    { data: 'vendor_nota_no', className: 'font-monospace' },
                    { data: 'vendor_dp', className: 'text-end font-monospace' },
                    { data: 'vendor_payment_date', className: 'text-center font-monospace' },
                    { data: 'vendor_status', className: 'text-center grp-end' },
                    { data: 'profit', className: 'text-end font-monospace' },
                    { data: 'notes' }
                ],
                language: maintenanceReportLanguage('order')
            });

            function syncExportUrls() {
                const params = Object.assign({}, filter.getFilters(), { search: table.search() });
                const qs = buildMaintenanceReportQuery(params);
                $('#export-excel').attr('href', "{{ route('report.overall.excel') }}" + qs);
                $('#export-pdf').attr('href', "{{ route('report.overall.pdf') }}" + qs);
            }

            const fmtRupiah = (v) => 'Rp ' + Math.round(Number(v) || 0).toLocaleString('id-ID');
            const fmtTonase = (v) => (Number(v) || 0).toLocaleString('id-ID', { minimumFractionDigits: 0, maximumFractionDigits: 2 });

            function loadTotals() {
                const params = Object.assign({}, filter.getFilters(), { search: table.search() });
                $.getJSON("{{ route('dt.report-overall-totals') }}", params, function(totals) {
                    $('#dt-overall_wrapper tfoot [data-total-key]').each(function() {
                        const key = $(this).data('total-key');
                        const val = totals[key] ?? 0;
                        $(this).text($(this).data('format') === 'tonase' ? fmtTonase(val) : fmtRupiah(val));
                        if (key === 'profit') {
                            $(this).toggleClass('text-danger', Number(val) < 0).toggleClass('text-success', Number(val) >= 0);
                        }
                    });
                });
            }

            let totalsTimer = null;
            function loadTotalsDebounced() {
                clearTimeout(totalsTimer);
                totalsTimer = setTimeout(loadTotals, 600);
            }

            function reloadWithFilters() {
                syncExportUrls();
                table.ajax.reload(null, true);
                loadTotals();
            }

            $('#btnFilter').on('click', reloadWithFilters);
            $('#btnResetFilter').on('click', function() {
                filter.reset();
                reloadWithFilters();
            });
            table.on('search.dt', function() {
                syncExportUrls();
                loadTotalsDebounced();
            });

            syncExportUrls();
            loadTotals();

            // Progress download untuk export Excel/PDF (fetch + blob, persen nyata dari Content-Length)
            let downloadAbort = null;
            function formatBytes(bytes) {
                if (bytes < 1024) return bytes + ' B';
                if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1) + ' KB';
                return (bytes / (1024 * 1024)).toFixed(2) + ' MB';
            }
            async function downloadWithProgress(url, fallbackName) {
                const modalEl = document.getElementById('downloadProgressModal');
                const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
                const bar = document.getElementById('downloadProgressBar');
                const statusEl = document.getElementById('downloadProgressStatus');
                const bytesEl = document.getElementById('downloadProgressBytes');
                const percentEl = document.getElementById('downloadProgressPercent');
                const titleEl = document.getElementById('downloadProgressTitle');
                const cancelBtn = document.getElementById('downloadProgressCancel');

                titleEl.textContent = 'Menyiapkan file...';
                statusEl.textContent = 'Server sedang membuat file, mohon tunggu.';
                bar.style.width = '100%';
                bar.classList.add('progress-bar-animated');
                bytesEl.textContent = '0 KB';
                percentEl.textContent = '';
                cancelBtn.disabled = false;
                modal.show();

                downloadAbort = new AbortController();
                try {
                    const response = await fetch(url, { credentials: 'same-origin', signal: downloadAbort.signal });
                    if (!response.ok) throw new Error('Server merespons ' + response.status);

                    const disposition = response.headers.get('Content-Disposition') || '';
                    const match = disposition.match(/filename="?([^";]+)"?/);
                    const filename = match ? match[1] : fallbackName;
                    const total = parseInt(response.headers.get('Content-Length') || '0', 10);

                    titleEl.textContent = 'Mengunduh ' + filename;
                    statusEl.textContent = 'File sedang diunduh ke perangkat Anda.';
                    bar.classList.remove('progress-bar-animated');

                    const reader = response.body.getReader();
                    const chunks = [];
                    let received = 0;
                    while (true) {
                        const { done, value } = await reader.read();
                        if (done) break;
                        chunks.push(value);
                        received += value.length;
                        bytesEl.textContent = formatBytes(received) + (total > 0 ? ' dari ' + formatBytes(total) : '');
                        if (total > 0) {
                            const pct = Math.min(100, Math.round(received / total * 100));
                            bar.style.width = pct + '%';
                            percentEl.textContent = pct + '%';
                        } else {
                            bar.style.width = '100%';
                            bar.classList.add('progress-bar-animated');
                        }
                    }

                    const blob = new Blob(chunks, { type: response.headers.get('Content-Type') || 'application/octet-stream' });
                    const blobUrl = URL.createObjectURL(blob);
                    const a = document.createElement('a');
                    a.href = blobUrl;
                    a.download = filename;
                    document.body.appendChild(a);
                    a.click();
                    a.remove();
                    setTimeout(() => URL.revokeObjectURL(blobUrl), 4000);

                    bar.style.width = '100%';
                    percentEl.textContent = '100%';
                    statusEl.textContent = 'Selesai. File tersimpan di folder unduhan Anda.';
                    cancelBtn.disabled = true;
                    setTimeout(() => modal.hide(), 1200);
                } catch (err) {
                    if (err.name === 'AbortError') {
                        modal.hide();
                        return;
                    }
                    titleEl.textContent = 'Download gagal';
                    statusEl.textContent = 'Terjadi kesalahan: ' + err.message + '. Silakan coba lagi.';
                    bar.classList.remove('progress-bar-animated');
                    bar.classList.add('bg-danger');
                    cancelBtn.textContent = 'Tutup';
                    cancelBtn.disabled = false;
                }
            }
            $('#downloadProgressCancel').on('click', function() {
                if (downloadAbort) downloadAbort.abort();
                bootstrap.Modal.getOrCreateInstance(document.getElementById('downloadProgressModal')).hide();
                $('#downloadProgressBar').removeClass('bg-danger');
                $(this).text('Batal');
            });
            $('#export-excel').on('click', function(e) {
                e.preventDefault();
                syncExportUrls();
                downloadWithProgress($(this).attr('href'), 'Laporan-Keseluruhan.xlsx');
            });
            $('#export-pdf').on('click', function(e) {
                e.preventDefault();
                syncExportUrls();
                downloadWithProgress($(this).attr('href'), 'Laporan-Keseluruhan.pdf');
            });
        });
    </script>
@endpush
