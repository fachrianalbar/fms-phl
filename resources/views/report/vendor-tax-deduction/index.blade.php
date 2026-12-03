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
                        <i class="mdi mdi-file-document-multiple-outline text-primary fs-20"></i>
                        {{ $title }}
                    </h4>
                    <small class="text-muted">Daftar potongan pajak vendor (bukti potong PPh) yang sudah dibuat beserta nota di dalamnya</small>
                </div>

                <a href="{{ route('report.vendor-tax-deduction.create') }}" class="btn btn-primary btn-sm d-inline-flex align-items-center gap-1">
                    <i class="mdi mdi-plus"></i> Buat Potongan Pajak
                </a>
            </div>

            <div class="card-body p-4">
                @include('partials.alert')

                <div class="filter-card">
                    <button type="button" class="filter-card-header" data-bs-toggle="collapse"
                        data-bs-target="#taxDeductionFilterCollapse" aria-expanded="false"
                        aria-controls="taxDeductionFilterCollapse">
                        <span class="filter-card-heading">
                            <i class="mdi mdi-filter-variant"></i>
                            <strong>Filter Data</strong>
                            <small>Vendor dan periode tanggal bukti potong</small>
                        </span>
                        <i class="mdi mdi-chevron-down filter-card-chevron"></i>
                    </button>

                    <div class="collapse filter-collapse" id="taxDeductionFilterCollapse">
                        <div class="filter-collapse-body">
                            <div id="filterForm">
                                <div class="row g-3">
                                    <div class="col-xl-4 col-md-6">
                                        <label class="filter-label" for="fleetCompanyCode">Vendor</label>
                                        <select class="form-select select2-filter" id="fleetCompanyCode" data-placeholder="Semua Vendor">
                                            <option value="">Semua Vendor</option>
                                            @foreach ($vendors as $vendor)
                                                <option value="{{ $vendor->code }}">{{ $vendor->name }}</option>
                                            @endforeach
                                        </select>
                                    </div>

                                    <div class="col-xl-4 col-md-6">
                                        <label class="filter-label" for="startDate">Tgl Bukti Potong Dari</label>
                                        <input class="form-control filter-control" id="startDate" type="text"
                                            placeholder="Pilih tanggal mulai">
                                    </div>

                                    <div class="col-xl-4 col-md-6">
                                        <label class="filter-label" for="endDate">Tgl Bukti Potong Sampai</label>
                                        <input class="form-control filter-control" id="endDate" type="text"
                                            placeholder="Pilih tanggal akhir">
                                    </div>

                                    <div class="col-12 d-flex align-items-end justify-content-md-end gap-2">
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

                <div class="table-responsive custom-scrollbar">
                    <table class="table align-middle w-100 mb-0 maintenance-report-table" id="dt-vendor-tax-deduction">
                        <thead>
                            <tr>
                                <th class="text-center">Aksi</th>
                                <th class="text-center">No</th>
                                <th>Kode</th>
                                <th>Nama Vendor</th>
                                <th>No Bukti Potong</th>
                                <th class="text-end">Nominal Bukti Potong</th>
                                <th class="text-center">Tgl Bukti Potong</th>
                                <th class="text-center">Jml Nota</th>
                                <th class="text-center">File Bukti Potong</th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
@endsection

@push('script')
    <script src="{{ asset('assets/js/sweet-alert/sweetalert2.min.js') }}"></script>
    <script src="{{ asset('assets/js/sweet-alert/sweetalert.min.js') }}"></script>
    @include('report.partials.maintenance-report-script')
    <script>
        $(document).ready(function() {
            const filter = initMaintenanceReportFilter(['fleetCompanyCode', 'startDate', 'endDate']);

            const table = $('#dt-vendor-tax-deduction').DataTable({
                processing: true,
                serverSide: true,
                pageLength: 25,
                ajax: {
                    url: "{{ route('dt.report-vendor-tax-deduction') }}",
                    data: function(d) {
                        Object.assign(d, filter.getFilters());
                    }
                },
                columns: [
                    { data: 'action', className: 'text-center', orderable: false, searchable: false },
                    { data: 'DT_RowIndex', className: 'text-center', orderable: false, searchable: false },
                    { data: 'code', className: 'font-monospace fw-semibold text-dark' },
                    { data: 'vendorName', className: 'fw-semibold text-dark' },
                    { data: 'withholding_tax_number', className: 'font-monospace' },
                    { data: 'withholding_tax_amount', className: 'text-end font-monospace fw-semibold text-primary' },
                    { data: 'withholding_tax_date', className: 'text-center font-monospace' },
                    { data: 'details_count', className: 'text-center font-monospace' },
                    { data: 'file', className: 'text-center', orderable: false, searchable: false }
                ],
                order: [[2, 'desc']],
                language: maintenanceReportLanguage('potongan pajak vendor')
            });

            $('#btnFilter').on('click', function() {
                table.ajax.reload(null, true);
            });
            $('#btnResetFilter').on('click', function() {
                filter.reset();
                table.ajax.reload(null, true);
            });

            window.confirmDeleteVendorTaxDeduction = function(btn) {
                const url = $(btn).data('url');
                const code = $(btn).data('code');

                const doDelete = function() {
                    $.ajax({
                        url: url,
                        method: 'DELETE',
                        data: { _token: '{{ csrf_token() }}' },
                        success: function() {
                            table.ajax.reload(null, false);
                        },
                        error: function(xhr) {
                            alert(xhr.responseJSON?.message || 'Gagal menghapus potongan pajak vendor.');
                        }
                    });
                };

                if (window.Swal) {
                    Swal.fire({
                        title: "{{ __('general.are_you_sure') }}",
                        html: "{{ __('general.want_to_delete_this_data') }}<br><strong>" + code + "</strong>",
                        icon: 'warning',
                        showCancelButton: true,
                        confirmButtonText: 'Ya, Lanjutkan',
                        cancelButtonText: 'Kembali',
                        confirmButtonColor: '#dc3545',
                    }).then(function(result) {
                        if (result.isConfirmed) {
                            doDelete();
                        }
                    });
                } else if (confirm('Hapus potongan pajak vendor ' + code + '?')) {
                    doDelete();
                }
            };
        });
    </script>
@endpush
