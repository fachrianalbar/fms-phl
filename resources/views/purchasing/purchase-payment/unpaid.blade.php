@extends('layouts.main', [
    'title' => $title,
    'pageTitle' => $title,
    'firstSegment' => 'Supplier',
    'secondSegment' => $title,
])

@push('style')
    <link rel="stylesheet" type="text/css"
        href="{{ asset('assets/libs/datatables.net-bs5/css/dataTables.bootstrap5.min.css') }}">
    <link rel="stylesheet" type="text/css"
        href="{{ asset('assets/libs/datatables.net-buttons-bs5/css/buttons.bootstrap5.min.css') }}">
    <link rel="stylesheet" type="text/css"
        href="{{ asset('assets/libs/datatables.net-keytable-bs5/css/keyTable.bootstrap5.min.css') }}">
    <link rel="stylesheet" type="text/css"
        href="{{ asset('assets/libs/datatables.net-responsive-bs5/css/responsive.bootstrap5.min.css') }}">
    <link rel="stylesheet" type="text/css"
        href="{{ asset('assets/libs/datatables.net-select-bs5/css/select.bootstrap5.min.css') }}">
    <link rel="stylesheet" type="text/css" href="{{ asset('assets/css/vendors/sweetalert2.css') }}">
    <link rel="stylesheet" type="text/css" href="{{ asset('assets/css/vendors/select2.css') }}">
    <link rel="stylesheet" type="text/css" href="{{ asset('assets/css/custom-select2.css') }}">

    @include('purchasing.purchase-payment.partials.table-style')
@endpush

@section('content')
    <div class="col-sm-12">
        {{-- Page Header --}}
        <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-3">
            <div class="d-flex align-items-center gap-3">
                <div class="rounded-3 d-flex align-items-center justify-content-center shadow-sm text-white"
                    style="width: 48px; height: 48px; background: linear-gradient(135deg, #f97316 0%, #c2410c 100%) !important;">
                    <i class="mdi mdi-cash-remove fs-24"></i>
                </div>
                <div>
                    <h4 class="fw-bold mb-0 text-dark d-flex align-items-center gap-2">
                        {{ $title }}
                        <span
                            class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle rounded-pill fs-12 px-2 py-1">
                            <span data-stat="totalCount">{{ number_format($stats['totalCount'] ?? 0) }}</span> PO
                        </span>
                    </h4>
                    <p class="text-muted mb-0 fs-12">
                        Pemberitahuan PO yang belum dibayar. Pembayaran dilakukan melalui Nota Pembayaran Supplier.
                    </p>
                </div>
            </div>
            <div class="d-flex align-items-center gap-2">
                <a href="{{ route('purchasing.purchase-payment.unpaid.export-excel') }}" target="_blank" id="export-excel"
                    class="btn btn-icon btn-sm bg-success-subtle" data-bs-toggle="tooltip" title="Export Excel">
                    <i class="mdi mdi-file-excel fs-14 text-success"></i>
                </a>
                <a href="{{ route('purchasing.purchase-payment.unpaid.export-pdf') }}" target="_blank" id="export-pdf"
                    class="btn btn-icon btn-sm bg-danger-subtle" data-bs-toggle="tooltip" title="Export PDF">
                    <i class="mdi mdi-file-pdf-box fs-14 text-danger"></i>
                </a>
                <a href="{{ route('purchasing.supplier-payment-nota.create') }}"
                    class="btn btn-outline-primary btn-sm rounded-pill px-3 shadow-sm">
                    <i class="mdi mdi-file-document-edit me-1"></i>Buat Nota Pembayaran
                </a>
                <a href="{{ route('purchasing.purchase-payment.paid') }}"
                    class="btn btn-outline-success btn-sm rounded-pill px-3 shadow-sm">
                    <i class="mdi mdi-cash-check me-1"></i>Hutang Lunas
                </a>
                <button type="button" class="btn btn-outline-secondary btn-sm rounded-pill px-3 shadow-sm"
                    id="btn-refresh-table" title="Muat Ulang Data Tabel">
                    <i class="mdi mdi-refresh me-1" id="refresh-icon"></i> Refresh
                </button>
            </div>
        </div>

        {{-- KPI Cards --}}
        <div class="row g-3 mb-4">
            <div class="col-12 col-sm-6 col-xl-3">
                <div class="stat-card">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <div class="stat-label">Total Tagihan</div>
                            <div class="stat-value text-primary">
                                <span class="fs-16">Rp</span> <span data-stat="totalBilling">{{ number_format($stats['totalBilling'] ?? 0, 0, ',', '.') }}</span>
                            </div>
                        </div>
                        <div class="stat-icon-wrapper bg-primary-subtle text-primary">
                            <i class="mdi mdi-calculator"></i>
                        </div>
                    </div>
                    <div class="stat-desc text-truncate">
                        <i class="mdi mdi-cart-outline me-1 text-primary"></i>
                        <strong><span data-stat="totalCount">{{ number_format($stats['totalCount'] ?? 0) }}</span></strong> PO belum lunas
                    </div>
                </div>
            </div>

            <div class="col-12 col-sm-6 col-xl-3">
                <div class="stat-card">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <div class="stat-label">Belum Bayar</div>
                            <div class="stat-value text-danger">
                                <span data-stat="unpaidCount">{{ number_format($stats['unpaidCount'] ?? 0) }}</span>
                                <span class="fs-13 text-muted fw-normal">PO</span>
                            </div>
                        </div>
                        <div class="stat-icon-wrapper bg-danger-subtle text-danger">
                            <i class="mdi mdi-alert-circle-outline"></i>
                        </div>
                    </div>
                    <div class="stat-desc text-danger text-truncate">
                        <i class="mdi mdi-close-circle-outline me-1"></i>Belum ada pembayaran
                    </div>
                </div>
            </div>

            <div class="col-12 col-sm-6 col-xl-3">
                <div class="stat-card">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <div class="stat-label">Belum Lunas (DP)</div>
                            <div class="stat-value text-warning">
                                <span data-stat="partialCount">{{ number_format($stats['partialCount'] ?? 0) }}</span>
                                <span class="fs-13 text-muted fw-normal">PO</span>
                            </div>
                        </div>
                        <div class="stat-icon-wrapper bg-warning-subtle text-warning">
                            <i class="mdi mdi-progress-clock"></i>
                        </div>
                    </div>
                    <div class="stat-desc text-warning-emphasis text-truncate">
                        <i class="mdi mdi-clock-outline me-1"></i>Sudah dibayar sebagian
                    </div>
                </div>
            </div>

            <div class="col-12 col-sm-6 col-xl-3">
                <div class="stat-card">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <div class="stat-label">Total Sisa Hutang</div>
                            <div class="stat-value text-dark">
                                <span class="fs-16">Rp</span>
                                <span data-stat="totalRemaining">{{ number_format($stats['totalRemaining'] ?? 0, 0, ',', '.') }}</span>
                            </div>
                        </div>
                        <div class="stat-icon-wrapper bg-danger-subtle text-danger">
                            <i class="mdi mdi-cash-multiple"></i>
                        </div>
                    </div>
                    <div class="stat-desc text-truncate">
                        <i class="mdi mdi-check-circle-outline me-1 text-success"></i>Terbayar:
                        <strong>Rp <span data-stat="totalPaid">{{ number_format($stats['totalPaid'] ?? 0, 0, ',', '.') }}</span></strong>
                    </div>
                </div>
            </div>
        </div>

        {{-- Main Table --}}
        <div class="table-container-card mb-4">
            <div class="card-body p-4">
                <div class="filter-card">
                    <button type="button" class="filter-card-header" data-bs-toggle="collapse"
                        data-bs-target="#purchaseUnpaidFilterCollapse" aria-expanded="false"
                        aria-controls="purchaseUnpaidFilterCollapse">
                        <span class="filter-card-heading">
                            <i class="mdi mdi-filter-variant"></i>
                            <strong>Filter Data</strong>
                            <small>Gunakan filter untuk mempersempit daftar hutang belum lunas</small>
                        </span>
                        <i class="mdi mdi-chevron-down filter-card-chevron"></i>
                    </button>

                    <div class="collapse filter-collapse" id="purchaseUnpaidFilterCollapse">
                        <div class="filter-collapse-body">
                            <div id="filterForm">
                                <div class="row g-3">
                                    <div class="col-xl-3 col-md-6">
                                        <label class="filter-label" for="code">Kode Pembelian</label>
                                        <input class="form-control" name="code" id="code" type="text"
                                            placeholder="Kode pembelian">
                                    </div>
                                    <div class="col-xl-3 col-md-6">
                                        <label class="filter-label" for="supplierCode">Supplier</label>
                                        <select class="form-select select2-filter" name="supplierCode" id="supplierCode">
                                            <option value="">Semua Supplier</option>
                                            @foreach ($suppliers as $item)
                                                <option value="{{ $item->code }}">{{ $item->name }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <div class="col-xl-3 col-md-6">
                                        <label class="filter-label" for="paymentStatus">Status</label>
                                        <select class="form-select select2-filter" name="paymentStatus" id="paymentStatus">
                                            <option value="">Semua Status</option>
                                            <option value="Unpaid">Belum Bayar</option>
                                            <option value="Partial">Sebagian (DP)</option>
                                        </select>
                                    </div>
                                    <div class="col-xl-3 col-md-6">
                                        <label class="filter-label" for="startDate">Dari Tanggal PO</label>
                                        <input class="form-control filter-control" name="startDate" id="startDate"
                                            type="text" placeholder="Pilih tanggal mulai">
                                    </div>
                                    <div class="col-xl-3 col-md-6">
                                        <label class="filter-label" for="endDate">Sampai Tanggal PO</label>
                                        <input class="form-control filter-control" name="endDate" id="endDate" type="text"
                                            placeholder="Pilih tanggal akhir">
                                    </div>
                                    <div class="col-12 d-flex align-items-end justify-content-md-end gap-2">
                                        <button class="btn btn-filter-primary flex-grow-1 flex-md-grow-0" type="button"
                                            id="btnFilter">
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

                <div class="text-muted fs-12 mb-3">
                    <i class="mdi mdi-information-outline me-1 text-warning"></i>
                    Daftar PO yang belum dibayar, urut tanggal PO terlama. Baris merah sudah melewati jatuh tempo,
                    baris kuning jatuh tempo dalam 7 hari. Untuk membayar, buat Nota Pembayaran Supplier.
                </div>
                <div class="table-responsive custom-scrollbar">
                    <table class="table table-striped nowrap purchase-payment-table" id="dt">
                        <thead>
                            <tr>
                                <th class="text-center" style="width: 60px;">Aksi</th>
                                <th class="text-center" style="width: 45px;">No</th>
                                <th>Kode Pembelian</th>
                                <th class="text-center">Tanggal PO</th>
                                <th class="text-center">Jatuh Tempo</th>
                                <th>Mobil</th>
                                <th>Supplier</th>
                                <th class="text-end">Total Tagihan</th>
                                <th class="text-end">Terbayar</th>
                                <th class="text-end">Sisa</th>
                                <th class="text-center">Status</th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    @include('purchasing.purchase-payment.partials.detail-modal')
@endsection

@push('script')
    <script src="{{ asset('assets/libs/datatables.net/js/jquery.dataTables.min.js') }}"></script>
    <script src="{{ asset('assets/libs/datatables.net-bs5/js/dataTables.bootstrap5.min.js') }}"></script>
    <script src="{{ asset('assets/libs/datatables.net-buttons/js/dataTables.buttons.min.js') }}"></script>
    <script src="{{ asset('assets/libs/datatables.net-keytable/js/dataTables.keyTable.min.js') }}"></script>
    <script src="{{ asset('assets/libs/datatables.net-keytable-bs5/js/keyTable.bootstrap5.min.js') }}"></script>
    <script src="{{ asset('assets/libs/datatables.net-responsive/js/dataTables.responsive.min.js') }}"></script>
    <script src="{{ asset('assets/libs/datatables.net-responsive-bs5/js/responsive.bootstrap5.min.js') }}"></script>
    <script src="{{ asset('assets/libs/datatables.net-select/js/dataTables.select.min.js') }}"></script>
    <script src="{{ asset('assets/libs/datatables.net-select-bs5/js/select.bootstrap5.min.js') }}"></script>

    <script src="{{ asset('assets/js/sweet-alert/sweetalert2.min.js') }}"></script>

    @include('purchasing.purchase-payment.partials.flash-swal')

    <script src="{{ asset('assets/js/select2/select2.full.min.js') }}"></script>
    <script src="{{ asset('assets/js/select2/select2-custom.js') }}"></script>

    @include('purchasing.purchase-payment.partials.detail-modal-script')

    <script>
        $(document).ready(function () {
            let filterStartPicker;
            let filterEndPicker;

            $('.select2-filter').select2({
                placeholder: 'Semua pilihan',
                allowClear: true,
                width: '100%'
            });

            filterStartPicker = flatpickr('#startDate', {
                dateFormat: 'Y-m-d',
                allowInput: true,
                onChange: function (selectedDates, dateStr) {
                    if (filterEndPicker) filterEndPicker.set('minDate', dateStr || null);
                }
            });

            filterEndPicker = flatpickr('#endDate', {
                dateFormat: 'Y-m-d',
                allowInput: true,
                onChange: function (selectedDates, dateStr) {
                    if (filterStartPicker) filterStartPicker.set('maxDate', dateStr || null);
                }
            });

            function getFilters() {
                return {
                    code: $('#code').val() || '',
                    supplierCode: $('#supplierCode').val() || '',
                    paymentStatus: $('#paymentStatus').val() || '',
                    startDate: $('#startDate').val() || '',
                    endDate: $('#endDate').val() || ''
                };
            }

            function syncExportUrls() {
                const params = new URLSearchParams();
                Object.entries(getFilters()).forEach(function (entry) {
                    if (entry[1]) params.set(entry[0], entry[1]);
                });
                const query = params.toString() ? '?' + params.toString() : '';
                $('#export-excel').attr('href', "{{ route('purchasing.purchase-payment.unpaid.export-excel') }}" + query);
                $('#export-pdf').attr('href', "{{ route('purchasing.purchase-payment.unpaid.export-pdf') }}" + query);
            }

            function formatCurrency(value) {
                return 'Rp ' + new Intl.NumberFormat('id-ID', {
                    maximumFractionDigits: 0
                }).format(Math.round(Number(value) || 0));
            }

            function escapeHtml(value) {
                return String(value == null ? '' : value).replace(/[&<>"']/g, function (character) {
                    return {
                        '&': '&amp;',
                        '<': '&lt;',
                        '>': '&gt;',
                        '"': '&quot;',
                        "'": '&#39;'
                    }[character];
                });
            }

            const dt = $('#dt').DataTable({
                "processing": true,
                "serverSide": true,
                "destroy": true,
                "scrollX": true,
                "autoWidth": false,
                "pageLength": 25,
                "ajax": {
                    "url": "{{ route('dt.purchase-payment.unpaid') }}",
                    "data": function (d) {
                        Object.assign(d, getFilters());
                    }
                },
                "columns": [{
                    "data": 'action',
                    "className": 'text-center align-middle',
                    "orderable": false,
                    "searchable": false
                },
                {
                    "data": 'DT_RowIndex',
                    "className": 'text-center align-middle',
                    "orderable": false,
                    "searchable": false
                },
                {
                    "data": 'code',
                    "className": 'align-middle'
                },
                {
                    "data": 'purchaseDate',
                    "className": 'align-middle text-center'
                },
                {
                    "data": 'dueDateHtml',
                    "className": 'align-middle text-center'
                },
                {
                    "data": 'fleetPlate',
                    "name": 'fleetPlate',
                    "className": 'align-middle',
                    "orderable": false,
                    "searchable": true,
                    "render": function (data, type, row) {
                        const breakdown = (row && Array.isArray(row.vehicleBreakdown)) ? row.vehicleBreakdown : [];
                        if (breakdown.length > 1) {
                            return '<div class="d-flex flex-column gap-1">' + breakdown.map(function (v) {
                                const badgeClass = v.is_stock
                                    ? 'badge bg-light text-muted border font-monospace fs-11'
                                    : 'badge bg-secondary-subtle text-secondary-emphasis font-monospace fs-11';
                                const amt = Math.max(0, Number(v.remaining_amount != null ? v.remaining_amount : v.billing_amount) || 0);
                                return '<div class="d-flex align-items-center gap-1">'
                                    + '<span class="' + badgeClass + '">' + escapeHtml(v.plate_number || '-') + '</span>'
                                    + '<span class="font-monospace fs-11 text-danger">· ' + formatCurrency(amt) + '</span>'
                                    + '</div>';
                            }).join('') + '</div>';
                        }
                        if (!data || data === '-') {
                            return '<span class="text-muted">-</span>';
                        }
                        const plates = String(data).split(',').map(function (p) {
                            return p.trim();
                        }).filter(Boolean);
                        if (plates.length === 0) {
                            return '<span class="text-muted">-</span>';
                        }
                        return plates.map(function (plate) {
                            return '<span class="badge bg-secondary-subtle text-secondary-emphasis font-monospace fs-11">' + escapeHtml(plate) + '</span>';
                        }).join(' ');
                    }
                },
                {
                    "data": 'supplier.name',
                    "name": 'supplierName',
                    "className": 'align-middle'
                },
                {
                    "data": 'totalPrice',
                    "className": 'text-end align-middle payment-money'
                },
                {
                    "data": 'paidAmount',
                    "className": 'text-end align-middle payment-money fw-semibold text-success'
                },
                {
                    "data": 'remaining',
                    "className": 'text-end align-middle payment-money fw-semibold text-danger'
                },
                {
                    "data": 'paymentStatusHtml',
                    "className": 'text-center align-middle'
                }
                ],
                "order": [
                    [3, 'asc']
                ],
                "drawCallback": function () {
                    if (typeof bootstrap !== 'undefined' && bootstrap.Tooltip) {
                        let tooltipTriggerList = [].slice.call(document.querySelectorAll(
                            '[data-bs-toggle="tooltip"]'));
                        tooltipTriggerList.map(function (el) {
                            return new bootstrap.Tooltip(el);
                        });
                    }
                },
                "language": {
                    "processing": "Memuat data...",
                    "search": "",
                    "searchPlaceholder": "Cari kode pembelian / supplier...",
                    "lengthMenu": "Tampilkan _MENU_ data",
                    "info": "Menampilkan _START_ sampai _END_ dari _TOTAL_ data",
                    "infoEmpty": "Tidak ada data",
                    "zeroRecords": "Tidak ditemukan data yang sesuai",
                    "paginate": {
                        "next": "<i class='mdi mdi-chevron-right'></i>",
                        "previous": "<i class='mdi mdi-chevron-left'></i>"
                    }
                }
            });

            // Kartu statistik mengikuti filter aktif.
            $('#dt').on('xhr.dt', function (e, settings, json) {
                if (!json || !json.stats) return;
                document.querySelectorAll('[data-stat]').forEach(function (el) {
                    const value = json.stats[el.getAttribute('data-stat')];
                    if (value !== undefined) {
                        el.textContent = Number(value).toLocaleString('id-ID');
                    }
                });
            });

            function reloadWithFilters() {
                syncExportUrls();
                dt.ajax.reload(null, true);
            }

            $('#btnFilter').on('click', reloadWithFilters);
            $('#code').on('keydown', function (e) {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    reloadWithFilters();
                }
            });

            $('#btnResetFilter').on('click', function () {
                $('#filterForm').find('input').val('');
                $('.select2-filter').val('').trigger('change');
                if (filterStartPicker) {
                    filterStartPicker.clear();
                    filterStartPicker.set('maxDate', null);
                }
                if (filterEndPicker) {
                    filterEndPicker.clear();
                    filterEndPicker.set('minDate', null);
                }
                reloadWithFilters();
            });

            $('#btn-refresh-table').on('click', function () {
                const icon = $('#refresh-icon');
                icon.addClass('mdi-spin');
                dt.ajax.reload(function () {
                    setTimeout(function () {
                        icon.removeClass('mdi-spin');
                    }, 400);
                });
            });

            $('#dt_wrapper .dataTables_length select').select2({
                minimumResultsForSearch: Infinity,
                width: '88px',
                dropdownAutoWidth: true,
            });

            syncExportUrls();
        });
    </script>
@endpush
