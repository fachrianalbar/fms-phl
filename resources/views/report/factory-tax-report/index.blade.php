@extends('layouts.main', [
    'title' => $title,
    'pageTitle' => $title,
    'firstSegment' => 'Laporan',
    'secondSegment' => $title,
])

@push('style')
    @include('report.partials.tax-report-style')
@endpush

@section('content')
    <div class="col-sm-12">
        <div class="card border-0 shadow-sm" style="border-radius: 16px; overflow: hidden;">
            <div class="card-header bg-white py-3 border-bottom d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div>
                    <h4 class="mb-1 fw-bold d-flex align-items-center gap-2">
                        <i class="mdi mdi-file-document-multiple-outline text-primary fs-20"></i>
                        {{ $title }}
                    </h4>
                    <small class="text-muted">Rekap ter-grouping berdasarkan No Faktur Pajak &amp; No Bukti Potong dari inputan menu Pajak (read-only)</small>
                </div>

                <div class="d-flex align-items-center gap-2">
                    <a href="{{ route('report.factory-tax-report.excel', ['tab' => 'faktur']) }}" target="_blank" id="export-excel"
                        class="btn btn-icon btn-sm bg-success-subtle" data-bs-toggle="tooltip" title="Export Excel">
                        <i class="mdi mdi-file-excel fs-14 text-success"></i>
                    </a>
                    <a href="{{ route('report.factory-tax-report.pdf', ['tab' => 'faktur']) }}" target="_blank" id="export-pdf"
                        class="btn btn-icon btn-sm bg-danger-subtle" data-bs-toggle="tooltip" title="Export PDF">
                        <i class="mdi mdi-file-pdf-box fs-14 text-danger"></i>
                    </a>
                </div>
            </div>

            <div class="card-body p-4">
                @include('partials.alert')

                {{-- Nav Tabs --}}
                <ul class="nav tax-report-tabs" id="factoryTaxReportTabs" role="tablist">
                    <li class="nav-item" role="presentation">
                        <button class="nav-link active" id="tab-faktur-btn" data-bs-toggle="tab" data-bs-target="#pane-faktur"
                            data-tab="faktur" type="button" role="tab" aria-controls="pane-faktur" aria-selected="true">
                            <i class="mdi mdi-file-document-outline fs-16"></i>
                            <span>Faktur Pajak</span>
                            <span class="tax-tab-count" id="tab-badge-faktur">0</span>
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" id="tab-bupot-btn" data-bs-toggle="tab" data-bs-target="#pane-bupot"
                            data-tab="bupot" type="button" role="tab" aria-controls="pane-bupot" aria-selected="false">
                            <i class="mdi mdi-receipt-text-outline fs-16"></i>
                            <span>Bukti Potong</span>
                            <span class="tax-tab-count" id="tab-badge-bupot">-</span>
                        </button>
                    </li>
                </ul>

                <div class="tab-content" id="factoryTaxReportTabContent">
                    {{-- ══════════════════════ TAB 1: FAKTUR PAJAK ══════════════════════ --}}
                    <div class="tab-pane fade show active" id="pane-faktur" role="tabpanel" aria-labelledby="tab-faktur-btn">
                        <div class="filter-card">
                            <button type="button" class="filter-card-header" data-bs-toggle="collapse"
                                data-bs-target="#fakturFilterCollapse" aria-expanded="false" aria-controls="fakturFilterCollapse">
                                <span class="filter-card-heading">
                                    <i class="mdi mdi-filter-variant"></i>
                                    <strong>Filter Data</strong>
                                    <small>Pabrik, status upload dokumen, dan periode tanggal invoice</small>
                                </span>
                                <i class="mdi mdi-chevron-down filter-card-chevron"></i>
                            </button>

                            <div class="collapse filter-collapse" id="fakturFilterCollapse">
                                <div class="filter-collapse-body">
                                    <div id="fakturFilterForm">
                                        <div class="row g-3">
                                            <div class="col-xl-3 col-md-6">
                                                <label class="filter-label" for="fakturCustomerCode">Pabrik</label>
                                                <select class="form-select select2-faktur" id="fakturCustomerCode" data-placeholder="Semua Pabrik">
                                                    <option value="">Semua Pabrik</option>
                                                    @foreach ($customers as $customer)
                                                        <option value="{{ $customer->code }}">{{ $customer->name }}</option>
                                                    @endforeach
                                                </select>
                                            </div>

                                            <div class="col-xl-3 col-md-6">
                                                <label class="filter-label" for="fakturFileStatus">Status Dokumen</label>
                                                <select class="form-select select2-faktur" id="fakturFileStatus" data-placeholder="Semua Status">
                                                    <option value="">Semua Status</option>
                                                    <option value="has_file">Ada File</option>
                                                    <option value="no_file">Belum Upload</option>
                                                </select>
                                            </div>

                                            <div class="col-xl-3 col-md-6">
                                                <label class="filter-label" for="fakturStartDate">Tgl Invoice Dari</label>
                                                <input class="form-control filter-control" id="fakturStartDate" type="text" placeholder="Pilih tanggal mulai">
                                            </div>

                                            <div class="col-xl-3 col-md-6">
                                                <label class="filter-label" for="fakturEndDate">Tgl Invoice Sampai</label>
                                                <input class="form-control filter-control" id="fakturEndDate" type="text" placeholder="Pilih tanggal akhir">
                                            </div>

                                            <div class="col-12 d-flex align-items-end justify-content-md-end gap-2">
                                                <button class="btn btn-filter-primary flex-grow-1 flex-md-grow-0" type="button" id="btnFakturFilter">
                                                    <i class="mdi mdi-filter-outline"></i> Terapkan Filter
                                                </button>
                                                <button class="btn btn-filter-reset" type="button" id="btnFakturReset"
                                                    data-bs-toggle="tooltip" title="Reset Filter">
                                                    <i class="mdi mdi-refresh"></i>
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="row g-3 mb-4">
                            <div class="col-xl-3 col-md-6">
                                <div class="summary-card summary-primary">
                                    <i class="mdi mdi-file-document-multiple-outline float-end fs-24 opacity-50"></i>
                                    <h5>Total No Faktur Pajak</h5>
                                    <h3 id="kpi-faktur-group">0</h3>
                                    <div class="summary-meta"><span id="kpi-faktur-item">0</span> Invoice tercakup</div>
                                </div>
                            </div>
                            <div class="col-xl-3 col-md-6">
                                <div class="summary-card summary-success">
                                    <i class="mdi mdi-cash-multiple float-end fs-24 opacity-50"></i>
                                    <h5>Total DPP</h5>
                                    <h3 id="kpi-faktur-dpp">Rp 0</h3>
                                    <div class="summary-meta">DPP Lain: <span id="kpi-faktur-dpp-lain">Rp 0</span></div>
                                </div>
                            </div>
                            <div class="col-xl-3 col-md-6">
                                <div class="summary-card summary-warning">
                                    <i class="mdi mdi-percent-outline float-end fs-24 opacity-50"></i>
                                    <h5>Total PPN</h5>
                                    <h3 id="kpi-faktur-ppn">Rp 0</h3>
                                    <div class="summary-meta">Tonase: <span id="kpi-faktur-tonase">0,00</span></div>
                                </div>
                            </div>
                            <div class="col-xl-3 col-md-6">
                                <div class="summary-card summary-danger">
                                    <i class="mdi mdi-file-alert-outline float-end fs-24 opacity-50"></i>
                                    <h5>Belum Ada File</h5>
                                    <h3 id="kpi-faktur-no-file">0</h3>
                                    <div class="summary-meta"><span id="kpi-faktur-has-file">0</span> grup sudah ada file</div>
                                </div>
                            </div>
                        </div>

                        <div class="table-responsive custom-scrollbar">
                            <table class="table align-middle w-100 mb-0 maintenance-report-table tax-report-table" id="dt-factory-faktur">
                                <thead>
                                    <tr>
                                        <th class="text-center" style="width: 44px;"></th>
                                        <th class="text-center" style="width: 50px;">No</th>
                                        <th>No Faktur Pajak</th>
                                        <th>Nama Pabrik</th>
                                        <th>NPWP</th>
                                        <th class="text-center">Periode Tgl Invoice</th>
                                        <th class="text-center">Jml Invoice</th>
                                        <th class="text-end">Total Tonase</th>
                                        <th class="text-end">Total DPP</th>
                                        <th class="text-end">Total DPP Lain</th>
                                        <th class="text-end">Total PPN</th>
                                        <th class="text-center">Dokumen</th>
                                    </tr>
                                </thead>
                                <tbody></tbody>
                            </table>
                        </div>
                    </div>

                    {{-- ══════════════════════ TAB 2: BUKTI POTONG ══════════════════════ --}}
                    <div class="tab-pane fade" id="pane-bupot" role="tabpanel" aria-labelledby="tab-bupot-btn">
                        <div class="filter-card">
                            <button type="button" class="filter-card-header" data-bs-toggle="collapse"
                                data-bs-target="#bupotFilterCollapse" aria-expanded="false" aria-controls="bupotFilterCollapse">
                                <span class="filter-card-heading">
                                    <i class="mdi mdi-filter-variant"></i>
                                    <strong>Filter Data</strong>
                                    <small>Pabrik, status upload dokumen, dan periode tanggal bukti potong</small>
                                </span>
                                <i class="mdi mdi-chevron-down filter-card-chevron"></i>
                            </button>

                            <div class="collapse filter-collapse" id="bupotFilterCollapse">
                                <div class="filter-collapse-body">
                                    <div id="bupotFilterForm">
                                        <div class="row g-3">
                                            <div class="col-xl-3 col-md-6">
                                                <label class="filter-label" for="bupotCustomerCode">Pabrik</label>
                                                <select class="form-select select2-bupot" id="bupotCustomerCode" data-placeholder="Semua Pabrik">
                                                    <option value="">Semua Pabrik</option>
                                                    @foreach ($customers as $customer)
                                                        <option value="{{ $customer->code }}">{{ $customer->name }}</option>
                                                    @endforeach
                                                </select>
                                            </div>

                                            <div class="col-xl-3 col-md-6">
                                                <label class="filter-label" for="bupotFileStatus">Status Dokumen</label>
                                                <select class="form-select select2-bupot" id="bupotFileStatus" data-placeholder="Semua Status">
                                                    <option value="">Semua Status</option>
                                                    <option value="has_file">Ada File</option>
                                                    <option value="no_file">Belum Upload</option>
                                                </select>
                                            </div>

                                            <div class="col-xl-3 col-md-6">
                                                <label class="filter-label" for="bupotStartDate">Tgl Bukti Potong Dari</label>
                                                <input class="form-control filter-control" id="bupotStartDate" type="text" placeholder="Pilih tanggal mulai">
                                            </div>

                                            <div class="col-xl-3 col-md-6">
                                                <label class="filter-label" for="bupotEndDate">Tgl Bukti Potong Sampai</label>
                                                <input class="form-control filter-control" id="bupotEndDate" type="text" placeholder="Pilih tanggal akhir">
                                            </div>

                                            <div class="col-12 d-flex align-items-end justify-content-md-end gap-2">
                                                <button class="btn btn-filter-primary flex-grow-1 flex-md-grow-0" type="button" id="btnBupotFilter">
                                                    <i class="mdi mdi-filter-outline"></i> Terapkan Filter
                                                </button>
                                                <button class="btn btn-filter-reset" type="button" id="btnBupotReset"
                                                    data-bs-toggle="tooltip" title="Reset Filter">
                                                    <i class="mdi mdi-refresh"></i>
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="row g-3 mb-4">
                            <div class="col-xl-3 col-md-6">
                                <div class="summary-card summary-primary">
                                    <i class="mdi mdi-receipt-text-outline float-end fs-24 opacity-50"></i>
                                    <h5>Total No Bukti Potong</h5>
                                    <h3 id="kpi-bupot-group">0</h3>
                                    <div class="summary-meta"><span id="kpi-bupot-item">0</span> Invoice tercakup</div>
                                </div>
                            </div>
                            <div class="col-xl-3 col-md-6">
                                <div class="summary-card summary-success">
                                    <i class="mdi mdi-cash-multiple float-end fs-24 opacity-50"></i>
                                    <h5>Total DPP</h5>
                                    <h3 id="kpi-bupot-dpp">Rp 0</h3>
                                    <div class="summary-meta">Tonase: <span id="kpi-bupot-tonase">0,00</span></div>
                                </div>
                            </div>
                            <div class="col-xl-3 col-md-6">
                                <div class="summary-card summary-warning">
                                    <i class="mdi mdi-cash-minus float-end fs-24 opacity-50"></i>
                                    <h5>Total PPh Dipotong</h5>
                                    <h3 id="kpi-bupot-pph">Rp 0</h3>
                                    <div class="summary-meta">Termasuk data legacy bila ada</div>
                                </div>
                            </div>
                            <div class="col-xl-3 col-md-6">
                                <div class="summary-card summary-danger">
                                    <i class="mdi mdi-file-alert-outline float-end fs-24 opacity-50"></i>
                                    <h5>Belum Ada File</h5>
                                    <h3 id="kpi-bupot-no-file">0</h3>
                                    <div class="summary-meta"><span id="kpi-bupot-has-file">0</span> grup sudah ada file</div>
                                </div>
                            </div>
                        </div>

                        <div class="table-responsive custom-scrollbar">
                            <table class="table align-middle w-100 mb-0 maintenance-report-table tax-report-table" id="dt-factory-bupot">
                                <thead>
                                    <tr>
                                        <th class="text-center" style="width: 44px;"></th>
                                        <th class="text-center" style="width: 50px;">No</th>
                                        <th>No Bukti Potong</th>
                                        <th class="text-center">Tgl Bukti Potong</th>
                                        <th>Nama Pabrik</th>
                                        <th>NPWP</th>
                                        <th class="text-center">Jml Invoice</th>
                                        <th class="text-end">Total DPP</th>
                                        <th class="text-end">Total PPh Dipotong</th>
                                        <th class="text-center">Dokumen</th>
                                    </tr>
                                </thead>
                                <tbody></tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection

@push('script')
    @include('report.partials.maintenance-report-script')
    <script>
        $(document).ready(function() {
            const routes = {
                fakturDt: @json(route('dt.report-factory-tax-faktur')),
                bupotDt: @json(route('dt.report-factory-tax-bupot')),
                fakturDetail: @json(route('report.factory-tax-report.detail', ['tab' => 'faktur'])),
                bupotDetail: @json(route('report.factory-tax-report.detail', ['tab' => 'bupot'])),
                fakturExcel: @json(route('report.factory-tax-report.excel', ['tab' => 'faktur'])),
                bupotExcel: @json(route('report.factory-tax-report.excel', ['tab' => 'bupot'])),
                fakturPdf: @json(route('report.factory-tax-report.pdf', ['tab' => 'faktur'])),
                bupotPdf: @json(route('report.factory-tax-report.pdf', ['tab' => 'bupot'])),
            };

            let activeTab = 'faktur';
            let fakturTable = null;
            let bupotTable = null;

            function escapeHtml(value) {
                return String(value ?? '')
                    .replace(/&/g, '&amp;')
                    .replace(/</g, '&lt;')
                    .replace(/>/g, '&gt;')
                    .replace(/"/g, '&quot;')
                    .replace(/'/g, '&#39;');
            }

            function formatNumber(val, decimals) {
                return Number(val || 0).toLocaleString('id-ID', {
                    minimumFractionDigits: decimals,
                    maximumFractionDigits: decimals
                });
            }

            function formatRupiah(val, decimals) {
                return 'Rp ' + formatNumber(val, decimals || 0);
            }

            function initTabFilter(cfg) {
                $(cfg.select2Selector).each(function() {
                    $(this).select2({
                        placeholder: $(this).data('placeholder') || 'Semua',
                        allowClear: true,
                        width: '100%'
                    });
                });

                let startPicker;
                let endPicker;

                startPicker = flatpickr(cfg.startId, {
                    dateFormat: 'Y-m-d',
                    allowInput: true,
                    onChange: function(selectedDates, dateStr) {
                        if (endPicker) endPicker.set('minDate', dateStr || null);
                    }
                });

                endPicker = flatpickr(cfg.endId, {
                    dateFormat: 'Y-m-d',
                    allowInput: true,
                    onChange: function(selectedDates, dateStr) {
                        if (startPicker) startPicker.set('maxDate', dateStr || null);
                    }
                });

                return {
                    getFilters: function() {
                        return {
                            customerCode: $(cfg.customerId).val() || '',
                            fileStatus: $(cfg.fileStatusId).val() || '',
                            startDate: $(cfg.startId).val() || '',
                            endDate: $(cfg.endId).val() || ''
                        };
                    },
                    reset: function() {
                        $(cfg.formId).find('input').val('');
                        $(cfg.select2Selector).val('').trigger('change');
                        startPicker.clear();
                        endPicker.clear();
                        startPicker.set('maxDate', null);
                        endPicker.set('minDate', null);
                    }
                };
            }

            const fakturFilter = initTabFilter({
                formId: '#fakturFilterForm',
                select2Selector: '.select2-faktur',
                customerId: '#fakturCustomerCode',
                fileStatusId: '#fakturFileStatus',
                startId: '#fakturStartDate',
                endId: '#fakturEndDate'
            });

            const bupotFilter = initTabFilter({
                formId: '#bupotFilterForm',
                select2Selector: '.select2-bupot',
                customerId: '#bupotCustomerCode',
                fileStatusId: '#bupotFileStatus',
                startId: '#bupotStartDate',
                endId: '#bupotEndDate'
            });

            function getActiveFilters(tab) {
                return tab === 'faktur' ? fakturFilter.getFilters() : bupotFilter.getFilters();
            }

            function syncExportUrls() {
                const qs = buildMaintenanceReportQuery(getActiveFilters(activeTab));
                const excelBase = activeTab === 'faktur' ? routes.fakturExcel : routes.bupotExcel;
                const pdfBase = activeTab === 'faktur' ? routes.fakturPdf : routes.bupotPdf;
                $('#export-excel').attr('href', excelBase + qs);
                $('#export-pdf').attr('href', pdfBase + qs);
            }

            function updateFakturKpi(stats) {
                if (!stats) return;
                $('#kpi-faktur-group').text(formatNumber(stats.group_count, 0));
                $('#kpi-faktur-item').text(formatNumber(stats.item_count, 0));
                $('#kpi-faktur-dpp').text(formatRupiah(stats.total_dpp, 0));
                $('#kpi-faktur-dpp-lain').text(formatRupiah(stats.total_dpp_lain, 0));
                $('#kpi-faktur-ppn').text(formatRupiah(stats.total_ppn, 0));
                $('#kpi-faktur-tonase').text(formatNumber(stats.total_tonase, 2));
                $('#kpi-faktur-no-file').text(formatNumber(stats.without_file_count, 0));
                $('#kpi-faktur-has-file').text(formatNumber(stats.with_file_count, 0));
                $('#tab-badge-faktur').text(formatNumber(stats.group_count, 0));
            }

            function updateBupotKpi(stats) {
                if (!stats) return;
                $('#kpi-bupot-group').text(formatNumber(stats.group_count, 0));
                $('#kpi-bupot-item').text(formatNumber(stats.item_count, 0));
                $('#kpi-bupot-dpp').text(formatRupiah(stats.total_dpp, 0));
                $('#kpi-bupot-tonase').text(formatNumber(stats.total_tonase, 2));
                $('#kpi-bupot-pph').text(formatRupiah(stats.total_pph, 0));
                $('#kpi-bupot-no-file').text(formatNumber(stats.without_file_count, 0));
                $('#kpi-bupot-has-file').text(formatNumber(stats.with_file_count, 0));
                $('#tab-badge-bupot').text(formatNumber(stats.group_count, 0));
            }

            function renderFakturChildHtml(payload) {
                const items = payload.items || [];
                const totals = payload.totals || {};
                const group = payload.group || {};
                let notes = '';

                if (Number(payload.out_of_filter_count || 0) > 0) {
                    notes += '<div class="tax-note-banner"><i class="mdi mdi-information-outline me-1"></i>'
                        + 'Terdapat <strong>' + escapeHtml(payload.out_of_filter_count) + '</strong> invoice lain dengan No Faktur Pajak yang sama di luar periode/filter aktif.'
                        + '</div>';
                }

                let rows = '';
                items.forEach(function(item, idx) {
                    const fileCell = item.file_url
                        ? '<a href="' + escapeHtml(item.file_url) + '" target="_blank" rel="noopener" class="btn btn-sm bg-danger-subtle text-danger py-0 px-2" title="' + escapeHtml(item.file_name || '') + '"><i class="mdi mdi-file-pdf-box"></i> PDF</a>'
                        : '<span class="text-muted">-</span>';

                    rows += '<tr>'
                        + '<td class="text-center">' + (idx + 1) + '</td>'
                        + '<td class="font-monospace fw-semibold">' + escapeHtml(item.invoice_number) + '</td>'
                        + '<td class="text-center font-monospace">' + escapeHtml(item.invoice_date) + '</td>'
                        + '<td>' + escapeHtml(item.customer_name) + '</td>'
                        + '<td class="text-center font-monospace">' + escapeHtml(item.order_date_range) + '</td>'
                        + '<td class="wrap-cell">' + escapeHtml(item.materials) + '</td>'
                        + '<td class="text-end font-monospace">' + formatNumber(item.tonase, 2) + '</td>'
                        + '<td class="text-end font-monospace">' + formatRupiah(item.oa, 0) + '</td>'
                        + '<td class="text-end font-monospace fw-semibold">' + formatRupiah(item.dpp, 0) + '</td>'
                        + '<td class="text-end font-monospace">' + formatRupiah(item.dpp_lain, 2) + '</td>'
                        + '<td class="text-end font-monospace text-success">' + formatRupiah(item.ppn, 2) + '</td>'
                        + '<td class="text-center font-monospace">' + escapeHtml(item.last_payment_date) + '</td>'
                        + '<td class="text-center">' + fileCell + '</td>'
                        + '</tr>';
                });

                if (!rows) {
                    rows = '<tr><td colspan="13" class="text-center text-muted py-3">Tidak ada rincian invoice pada filter aktif.</td></tr>';
                }

                return '<div class="tax-child-container">'
                    + '<div class="tax-child-header">'
                    + '<span class="tax-child-title"><i class="mdi mdi-format-list-bulleted text-primary me-1"></i>Rincian Invoice — <span class="font-monospace">' + escapeHtml(group.number) + '</span></span>'
                    + '<span class="small text-muted">' + escapeHtml(totals.invoice_count || 0) + ' invoice</span>'
                    + '</div>'
                    + notes
                    + '<div class="tax-child-scroll">'
                    + '<table class="tax-detail-table">'
                    + '<thead><tr>'
                    + '<th class="text-center">No</th>'
                    + '<th>No Invoice</th>'
                    + '<th class="text-center">Tgl Invoice</th>'
                    + '<th>Pabrik</th>'
                    + '<th class="text-center">Tgl Pesanan</th>'
                    + '<th>Jenis Muatan</th>'
                    + '<th class="text-end">Tonase</th>'
                    + '<th class="text-end">OA</th>'
                    + '<th class="text-end">DPP</th>'
                    + '<th class="text-end">DPP Lain</th>'
                    + '<th class="text-end">PPN</th>'
                    + '<th class="text-center">Tgl Bayar</th>'
                    + '<th class="text-center">File</th>'
                    + '</tr></thead>'
                    + '<tbody>' + rows + '</tbody>'
                    + '<tfoot><tr>'
                    + '<td colspan="6" class="text-end">SUBTOTAL GRUP</td>'
                    + '<td class="text-end font-monospace">' + formatNumber(totals.tonase, 2) + '</td>'
                    + '<td></td>'
                    + '<td class="text-end font-monospace">' + formatRupiah(totals.dpp, 0) + '</td>'
                    + '<td class="text-end font-monospace">' + formatRupiah(totals.dpp_lain, 2) + '</td>'
                    + '<td class="text-end font-monospace text-success">' + formatRupiah(totals.ppn, 2) + '</td>'
                    + '<td colspan="2"></td>'
                    + '</tr></tfoot>'
                    + '</table>'
                    + '</div>'
                    + '</div>';
            }

            function renderBupotChildHtml(payload) {
                const items = payload.items || [];
                const totals = payload.totals || {};
                const group = payload.group || {};
                let notes = '';

                if (Number(payload.out_of_filter_count || 0) > 0) {
                    notes += '<div class="tax-note-banner"><i class="mdi mdi-information-outline me-1"></i>'
                        + 'Terdapat <strong>' + escapeHtml(payload.out_of_filter_count) + '</strong> invoice lain dengan No Bukti Potong yang sama di luar filter aktif.'
                        + '</div>';
                }

                if (payload.has_header_only_pph) {
                    notes += '<div class="tax-note-banner"><i class="mdi mdi-alert-circle-outline me-1"></i>'
                        + 'Nominal PPh disimpan pada level dokumen bukti potong (bukan per invoice), sehingga dihitung <strong>1 kali</strong> pada total grup untuk mencegah perhitungan ganda.'
                        + '</div>';
                }

                let rows = '';
                items.forEach(function(item, idx) {
                    const sourceBadge = item.source === 'legacy'
                        ? ' <span class="badge bg-secondary-subtle text-secondary ms-1">Legacy</span>'
                        : '';
                    const fakturCell = item.tax_invoice_file_url
                        ? '<a href="' + escapeHtml(item.tax_invoice_file_url) + '" target="_blank" rel="noopener" class="font-monospace">' + escapeHtml(item.tax_invoice_number) + ' <i class="mdi mdi-file-pdf-box text-danger"></i></a>'
                        : '<span class="font-monospace">' + escapeHtml(item.tax_invoice_number || '-') + '</span>';
                    const pphCell = item.pph_from_header
                        ? '<span class="text-muted fst-italic">Ikut total bupot</span>'
                        : formatRupiah(item.pph_amount, 0);
                    const fileCell = item.file_url
                        ? '<a href="' + escapeHtml(item.file_url) + '" target="_blank" rel="noopener" class="btn btn-sm bg-danger-subtle text-danger py-0 px-2" title="' + escapeHtml(item.file_name || '') + '"><i class="mdi mdi-file-pdf-box"></i> PDF</a>'
                        : '<span class="badge bg-danger-subtle text-danger">Belum Upload</span>';

                    rows += '<tr>'
                        + '<td class="text-center">' + (idx + 1) + '</td>'
                        + '<td class="font-monospace fw-semibold">' + escapeHtml(item.invoice_number) + sourceBadge + '</td>'
                        + '<td class="text-center font-monospace">' + escapeHtml(item.invoice_date) + '</td>'
                        + '<td class="text-center font-monospace">' + escapeHtml(item.withholding_tax_date) + '</td>'
                        + '<td>' + escapeHtml(item.customer_name) + '</td>'
                        + '<td>' + fakturCell + '</td>'
                        + '<td class="text-end font-monospace">' + formatNumber(item.tonase, 2) + '</td>'
                        + '<td class="text-end font-monospace fw-semibold">' + formatRupiah(item.dpp, 0) + '</td>'
                        + '<td class="text-end font-monospace text-primary">' + pphCell + '</td>'
                        + '<td class="text-center font-monospace">' + escapeHtml(item.last_payment_date) + '</td>'
                        + '<td class="text-center">' + fileCell + '</td>'
                        + '</tr>';
                });

                if (!rows) {
                    rows = '<tr><td colspan="11" class="text-center text-muted py-3">Dokumen bukti potong ini belum memiliki rincian invoice aktif pada filter saat ini.</td></tr>';
                }

                return '<div class="tax-child-container">'
                    + '<div class="tax-child-header">'
                    + '<span class="tax-child-title"><i class="mdi mdi-format-list-bulleted text-primary me-1"></i>Rincian Invoice Bukti Potong — <span class="font-monospace">' + escapeHtml(group.number) + '</span></span>'
                    + '<span class="small text-muted">' + escapeHtml(totals.invoice_count || 0) + ' invoice</span>'
                    + '</div>'
                    + notes
                    + '<div class="tax-child-scroll">'
                    + '<table class="tax-detail-table">'
                    + '<thead><tr>'
                    + '<th class="text-center">No</th>'
                    + '<th>No Invoice</th>'
                    + '<th class="text-center">Tgl Invoice</th>'
                    + '<th class="text-center">Tgl Bupot</th>'
                    + '<th>Pabrik</th>'
                    + '<th>No Faktur Pajak</th>'
                    + '<th class="text-end">Tonase</th>'
                    + '<th class="text-end">DPP</th>'
                    + '<th class="text-end">Nominal PPh</th>'
                    + '<th class="text-center">Tgl Bayar</th>'
                    + '<th class="text-center">Dok. Bupot</th>'
                    + '</tr></thead>'
                    + '<tbody>' + rows + '</tbody>'
                    + '<tfoot><tr>'
                    + '<td colspan="6" class="text-end">SUBTOTAL GRUP</td>'
                    + '<td class="text-end font-monospace">' + formatNumber(totals.tonase, 2) + '</td>'
                    + '<td class="text-end font-monospace">' + formatRupiah(totals.dpp, 0) + '</td>'
                    + '<td class="text-end font-monospace text-primary">' + formatRupiah(totals.pph, 0) + '</td>'
                    + '<td colspan="2"></td>'
                    + '</tr></tfoot>'
                    + '</table>'
                    + '</div>'
                    + '</div>';
            }

            function bindExpandHandler(tableSelector, getTable, tab) {
                $(tableSelector).on('click', '.btn-expand-group', function() {
                    const btn = $(this);
                    const tr = btn.closest('tr');
                    const table = getTable();
                    if (!table) return;

                    const row = table.row(tr);
                    const icon = btn.find('i');

                    if (row.child.isShown()) {
                        row.child.hide();
                        tr.removeClass('shown');
                        btn.removeClass('is-open');
                        icon.removeClass('mdi-minus').addClass('mdi-plus');
                        return;
                    }

                    const number = btn.attr('data-number') || '';
                    const detailUrl = tab === 'faktur' ? routes.fakturDetail : routes.bupotDetail;
                    const params = Object.assign({ number: number }, getActiveFilters(tab));

                    btn.addClass('is-open');
                    icon.removeClass('mdi-plus').addClass('mdi-minus');
                    tr.addClass('shown');
                    row.child('<div class="tax-child-container text-muted small"><span class="spinner-border spinner-border-sm text-primary me-2" role="status"></span>Memuat rincian...</div>', 'tax-child-row').show();

                    $.getJSON(detailUrl, params)
                        .done(function(res) {
                            const html = tab === 'faktur'
                                ? renderFakturChildHtml(res.data || {})
                                : renderBupotChildHtml(res.data || {});
                            row.child(html, 'tax-child-row').show();
                        })
                        .fail(function(xhr) {
                            const msg = xhr.responseJSON?.message || 'Gagal memuat rincian grup.';
                            row.child('<div class="tax-child-container text-danger small"><i class="mdi mdi-alert-circle-outline me-1"></i>' + escapeHtml(msg) + '</div>', 'tax-child-row').show();
                        });
                });
            }

            function initFakturTable() {
                if (fakturTable) return;

                fakturTable = $('#dt-factory-faktur').DataTable({
                    processing: true,
                    serverSide: true,
                    pageLength: 25,
                    ajax: {
                        url: routes.fakturDt,
                        data: function(d) {
                            Object.assign(d, fakturFilter.getFilters());
                        }
                    },
                    columns: [
                        { data: 'expand', className: 'text-center', orderable: false, searchable: false },
                        { data: 'DT_RowIndex', className: 'text-center', orderable: false, searchable: false },
                        { data: 'tax_invoice_number', name: 'number' },
                        { data: 'customer_names', name: 'customer_names', className: 'fw-semibold' },
                        { data: 'npwps', name: 'npwps', className: 'font-monospace' },
                        { data: 'invoice_date_range', name: 'max_date', className: 'text-center font-monospace' },
                        { data: 'invoice_count', name: 'invoice_count', className: 'text-center' },
                        { data: 'total_tonase', name: 'total_tonase', className: 'text-end font-monospace' },
                        { data: 'total_dpp', name: 'total_dpp', className: 'text-end font-monospace fw-bold' },
                        { data: 'total_dpp_lain', name: 'total_dpp_lain', className: 'text-end font-monospace' },
                        { data: 'total_ppn', name: 'total_ppn', className: 'text-end font-monospace fw-semibold text-success' },
                        { data: 'file_column', name: 'file_count', className: 'text-center' }
                    ],
                    order: [[5, 'desc']],
                    language: maintenanceReportLanguage('grup faktur pajak')
                });

                fakturTable.on('xhr.dt', function(e, settings, json) {
                    if (json && json.stats) updateFakturKpi(json.stats);
                });

                bindExpandHandler('#dt-factory-faktur', function() { return fakturTable; }, 'faktur');
            }

            function initBupotTable() {
                if (bupotTable) return;

                bupotTable = $('#dt-factory-bupot').DataTable({
                    processing: true,
                    serverSide: true,
                    pageLength: 25,
                    ajax: {
                        url: routes.bupotDt,
                        data: function(d) {
                            Object.assign(d, bupotFilter.getFilters());
                        }
                    },
                    columns: [
                        { data: 'expand', className: 'text-center', orderable: false, searchable: false },
                        { data: 'DT_RowIndex', className: 'text-center', orderable: false, searchable: false },
                        { data: 'withholding_tax_number', name: 'number' },
                        { data: 'withholding_tax_date', name: 'max_date', className: 'text-center font-monospace' },
                        { data: 'customer_names', name: 'customer_names', className: 'fw-semibold' },
                        { data: 'npwps', name: 'npwps', className: 'font-monospace' },
                        { data: 'invoice_count', name: 'invoice_count', className: 'text-center' },
                        { data: 'total_dpp', name: 'total_dpp', className: 'text-end font-monospace fw-bold' },
                        { data: 'total_pph', name: 'total_pph', className: 'text-end font-monospace fw-semibold text-primary' },
                        { data: 'file_column', name: 'file_count', className: 'text-center' }
                    ],
                    order: [[3, 'desc']],
                    language: maintenanceReportLanguage('grup bukti potong')
                });

                bupotTable.on('xhr.dt', function(e, settings, json) {
                    if (json && json.stats) updateBupotKpi(json.stats);
                });

                bindExpandHandler('#dt-factory-bupot', function() { return bupotTable; }, 'bupot');
            }

            function reloadTab(tab) {
                syncExportUrls();
                if (tab === 'faktur' && fakturTable) {
                    fakturTable.ajax.reload(null, true);
                } else if (tab === 'bupot' && bupotTable) {
                    bupotTable.ajax.reload(null, true);
                }
            }

            // Tab events (lazy-init Bukti Potong saat pertama dibuka)
            $('#factoryTaxReportTabs button[data-bs-toggle="tab"]').on('shown.bs.tab', function(e) {
                activeTab = $(e.target).data('tab') || 'faktur';
                if (activeTab === 'bupot') {
                    initBupotTable();
                    if (bupotTable) bupotTable.columns.adjust();
                } else if (fakturTable) {
                    fakturTable.columns.adjust();
                }
                syncExportUrls();
            });

            // Filter button handlers
            $('#btnFakturFilter').on('click', function() { reloadTab('faktur'); });
            $('#btnFakturReset').on('click', function() { fakturFilter.reset(); reloadTab('faktur'); });
            $('#fakturFilterForm').on('keydown', 'input', function(e) {
                if (e.key === 'Enter') { e.preventDefault(); reloadTab('faktur'); }
            });

            $('#btnBupotFilter').on('click', function() { reloadTab('bupot'); });
            $('#btnBupotReset').on('click', function() { bupotFilter.reset(); reloadTab('bupot'); });
            $('#bupotFilterForm').on('keydown', 'input', function(e) {
                if (e.key === 'Enter') { e.preventDefault(); reloadTab('bupot'); }
            });

            initFakturTable();
            syncExportUrls();
        });
    </script>
@endpush
