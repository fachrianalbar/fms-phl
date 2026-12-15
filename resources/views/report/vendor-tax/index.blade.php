@extends('layouts.main', [
    'title' => $title,
    'pageTitle' => $title,
    'firstSegment' => 'Pajak',
    'secondSegment' => $title,
])

@push('style')
    @include('report.partials.maintenance-report-style')
    <style>
        #dt-vendor-tax tbody td.col-address {
            white-space: normal;
            min-width: 180px;
            max-width: 280px;
        }
    </style>
@endpush

@section('content')
    <div class="col-sm-12">
        <div class="card border-0 shadow-sm" style="border-radius: 16px; overflow: hidden;">
            <div class="card-header bg-white py-3 border-bottom d-flex justify-content-between align-items-center"
                style="border-color: #e2e8f0;">
                <div>
                    <h4 class="mb-1 fw-bold text-dark d-flex align-items-center gap-2">
                        <i class="mdi mdi-file-percent-outline text-primary fs-20"></i>
                        {{ $title }}
                    </h4>
                    <small class="text-muted">Rekap pajak nota pembayaran vendor beserta input No Faktur Pajak &amp; Bukti Potong</small>
                </div>

                <div class="d-flex align-items-center gap-2">
                    <a href="{{ route('report.vendor-tax.excel') }}" target="_blank" id="export-excel"
                        class="btn btn-icon btn-sm bg-success-subtle" data-bs-toggle="tooltip" title="Export Excel">
                        <i class="mdi mdi-file-excel fs-14 text-success"></i>
                    </a>
                    <a href="{{ route('report.vendor-tax.pdf') }}" target="_blank" id="export-pdf"
                        class="btn btn-icon btn-sm bg-danger-subtle" data-bs-toggle="tooltip" title="Export PDF">
                        <i class="mdi mdi-file-pdf-box fs-14 text-danger"></i>
                    </a>
                </div>
            </div>

            <div class="card-body p-4">
                @include('partials.alert')
                <div id="vendorTaxPageAlert" class="alert alert-success alert-dismissible fade d-none" role="alert">
                    <span id="vendorTaxPageAlertText"></span>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>

                <div class="filter-card">
                    <button type="button" class="filter-card-header" data-bs-toggle="collapse"
                        data-bs-target="#vendorTaxFilterCollapse" aria-expanded="false"
                        aria-controls="vendorTaxFilterCollapse">
                        <span class="filter-card-heading">
                            <i class="mdi mdi-filter-variant"></i>
                            <strong>Filter Data</strong>
                            <small>Periode nota pembayaran, vendor, dan status input pajak</small>
                        </span>
                        <i class="mdi mdi-chevron-down filter-card-chevron"></i>
                    </button>

                    <div class="collapse filter-collapse" id="vendorTaxFilterCollapse">
                        <div class="filter-collapse-body">
                            <div id="filterForm">
                                <div class="row g-3">
                                    <div class="col-xl-3 col-md-6">
                                        <label class="filter-label" for="fleetCompanyCode">Vendor</label>
                                        <select class="form-select select2-filter" id="fleetCompanyCode" data-placeholder="Semua Vendor">
                                            <option value="">Semua Vendor</option>
                                            @foreach ($vendors as $vendor)
                                                <option value="{{ $vendor->code }}">
                                                    {{ $vendor->name }}{{ $vendor->type ? ' (' . $vendor->type . ')' : '' }}
                                                </option>
                                            @endforeach
                                        </select>
                                    </div>

                                    <div class="col-xl-3 col-md-6">
                                        <label class="filter-label" for="taxStatus">Status Input Pajak</label>
                                        <select class="form-select select2-filter" id="taxStatus" data-placeholder="Semua Status">
                                            <option value="">Semua Status</option>
                                            <option value="filled">Sudah Input Pajak</option>
                                            <option value="empty">Belum Input Pajak</option>
                                        </select>
                                    </div>

                                    <div class="col-xl-3 col-md-6">
                                        <label class="filter-label" for="startDate">Tgl Nota Dari</label>
                                        <input class="form-control filter-control" id="startDate" type="text"
                                            placeholder="Pilih tanggal mulai">
                                    </div>

                                    <div class="col-xl-3 col-md-6">
                                        <label class="filter-label" for="endDate">Tgl Nota Sampai</label>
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
                    <table class="table align-middle w-100 mb-0 maintenance-report-table" id="dt-vendor-tax">
                        <thead>
                            <tr>
                                <th class="text-center">Aksi</th>
                                <th class="text-center">No</th>
                                <th class="text-center">Tanggal Nota Pembayaran</th>
                                <th>NPWP</th>
                                <th>Nama Vendor</th>
                                <th class="text-center">Tgl Pesanan</th>
                                <th>Jenis Muatan</th>
                                <th>Alamat</th>
                                <th>No Nota Pembayaran</th>
                                <th class="text-end">Tonase</th>
                                <th class="text-end">OA</th>
                                <th class="text-end">Nominal Invoice/DPP</th>
                                <th>No Faktur Pajak</th>
                                <th class="text-center">Tgl Bayar Nota Pembayaran</th>
                                <th>No Bukti Potong</th>
                                <th class="text-end">Nominal Bukti Potong</th>
                                <th class="text-center">Tgl Bukti Potong</th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    @include('report.vendor-tax.partials.tax-input-modal')
    @include('report.vendor-tax.partials.faktur-modal')
@endsection

@push('script')
    @include('report.partials.maintenance-report-script')
    <script>
        $(document).ready(function() {
            const filter = initMaintenanceReportFilter(['fleetCompanyCode', 'taxStatus', 'startDate', 'endDate']);
            const updateUrlTemplate = "{{ route('report.vendor-tax.save-tax-deduction', ['id' => '__ID__']) }}";
            const fakturUrlTemplate = "{{ route('report.vendor-tax.update-tax', ['id' => '__ID__']) }}";
            const fakturModal = new bootstrap.Modal(document.getElementById('vendorFakturModal'));

            $('#dt-vendor-tax').on('click', '.btn-input-faktur', function() {
                const btn = $(this);
                $('#vendorFakturAlert').addClass('d-none').text('');
                $('#vendorFakturPaymentId').val(btn.data('id'));
                $('#vendorFakturModalSubtitle').text((btn.data('nota') || '-') + ' \u2022 ' + (btn.data('vendor') || '-'));
                $('#faktur_tax_invoice_number').val(btn.data('tax-invoice') || '');
                $('#vendorFakturFile').val('');
                $('#vendorFakturFileCurrent').html(btn.data('tax-file') ? 'File saat ini: <a href="' + btn.data('tax-file-url') + '" target="_blank">' + btn.data('tax-file') + '</a> (upload baru untuk mengganti)' : '');
                fakturModal.show();
            });

            $('#vendorFakturForm').on('submit', function(e) {
                e.preventDefault();
                const id = $('#vendorFakturPaymentId').val();
                const btn = $('#btnSaveVendorFaktur');
                const alertBox = $('#vendorFakturAlert');
                alertBox.addClass('d-none').text('');
                btn.prop('disabled', true);

                const formData = new FormData(this);
                $.ajax({
                    url: fakturUrlTemplate.replace('__ID__', id),
                    method: 'POST',
                    data: formData,
                    processData: false,
                    contentType: false,
                    success: function(res) {
                        fakturModal.hide();
                        $('#vendorTaxPageAlertText').text(res.message || 'Faktur pajak berhasil disimpan.');
                        $('#vendorTaxPageAlert').removeClass('d-none').addClass('show');
                        table.ajax.reload(null, false);
                    },
                    error: function(xhr) {
                        const errors = xhr.responseJSON?.errors;
                        const msg = errors ? Object.values(errors).flat().join(' ') : (xhr.responseJSON?.message || 'Gagal menyimpan faktur pajak.');
                        alertBox.removeClass('d-none').text(msg);
                    },
                    complete: function() {
                        btn.prop('disabled', false);
                    }
                });
            });
            const dataUrlTemplate = "{{ route('report.vendor-tax.tax-deduction-data', ['id' => '__ID__']) }}";
            const modalEl = document.getElementById('vendorTaxModal');
            const taxModal = new bootstrap.Modal(modalEl);

            const withholdingDatePicker = flatpickr('#withholding_tax_date', {
                dateFormat: 'Y-m-d',
                allowInput: true
            });

            function syncExportUrls() {
                const qs = buildMaintenanceReportQuery(filter.getFilters());
                $('#export-excel').attr('href', "{{ route('report.vendor-tax.excel') }}" + qs);
                $('#export-pdf').attr('href', "{{ route('report.vendor-tax.pdf') }}" + qs);
            }

            const table = $('#dt-vendor-tax').DataTable({
                processing: true,
                serverSide: true,
                pageLength: 25,
                ajax: {
                    url: "{{ route('dt.report-vendor-tax') }}",
                    data: function(d) {
                        Object.assign(d, filter.getFilters());
                    }
                },
                columns: [
                    { data: 'action', className: 'text-center', orderable: false, searchable: false },
                    { data: 'DT_RowIndex', className: 'text-center', orderable: false, searchable: false },
                    { data: 'notaDate', className: 'text-center font-monospace' },
                    { data: 'npwp', className: 'font-monospace' },
                    { data: 'vendorName', className: 'fw-semibold text-dark' },
                    { data: 'orderDate', className: 'text-center font-monospace' },
                    { data: 'materialName' },
                    { data: 'vendorAddress', className: 'col-address' },
                    { data: 'notaNumber', className: 'font-monospace fw-semibold text-dark' },
                    { data: 'tonase', className: 'text-end font-monospace' },
                    { data: 'oa', className: 'text-end font-monospace' },
                    { data: 'dpp', className: 'text-end font-monospace fw-bold text-dark' },
                    { data: 'tax_invoice_number', className: 'font-monospace' },
                    { data: 'lastPaymentDate', className: 'text-center font-monospace' },
                    { data: 'withholding_tax_number', className: 'font-monospace' },
                    { data: 'withholding_tax_amount', className: 'text-end font-monospace fw-semibold text-primary' },
                    { data: 'withholding_tax_date', className: 'text-center font-monospace' }
                ],
                order: [[2, 'desc']],
                language: maintenanceReportLanguage('pajak vendor')
            });

            function reloadWithFilters() {
                syncExportUrls();
                table.ajax.reload(null, true);
            }

            $('#btnFilter').on('click', reloadWithFilters);
            $('#btnResetFilter').on('click', function() {
                filter.reset();
                reloadWithFilters();
            });

            function formatRupiah(n) {
                return 'Rp ' + Number(n || 0).toLocaleString('id-ID');
            }

            function recalcTaxTotal() {
                let total = 0;
                $('#vendorTaxPaymentList .tax-payment-check:checked').each(function() {
                    const val = $(this).closest('tr').find('.tax-pph-amount').val() || '';
                    total += parseInt(String(val).replace(/\D/g, ''), 10) || 0;
                });
                $('#vendorTaxTotal').text(formatRupiah(total));
            }

            $('#dt-vendor-tax').on('click', '.btn-input-tax', function() {
                const btn = $(this);
                const id = btn.data('id');
                $('#vendorTaxAlert').addClass('d-none').text('');
                $('#vendorTaxPaymentId').val(id);
                $('#vendorTaxModalSubtitle').text(btn.data('nota') + ' \u2022 ' + btn.data('vendor'));
                $('#vendorTaxPaymentList').html('<tr><td colspan="5" class="text-center text-muted py-3">Memuat pembayaran...</td></tr>');
                $('#vendorTaxCurrentFile').text('');
                $('#vendorTaxFile').val('');
                taxModal.show();

                $.get(dataUrlTemplate.replace('__ID__', id), function(res) {
                    const d = res.data;
                    $('#withholding_tax_number').val(d.payment.withholding_tax_number || '');
                    if (d.payment.withholding_tax_date) {
                        withholdingDatePicker.setDate(d.payment.withholding_tax_date, true, 'Y-m-d');
                    } else {
                        withholdingDatePicker.clear();
                    }
                    if (d.deduction && d.deduction.file_url) {
                        $('#vendorTaxCurrentFile').html('File saat ini: <a href="' + d.deduction.file_url + '" target="_blank">' + d.deduction.file_name + '</a> (upload baru untuk mengganti)');
                    }

                    let rows = '';
                    d.payments.forEach(function(vp) {
                        const checked = vp.selected ? 'checked' : '';
                        const disabled = vp.linkedOther ? 'disabled' : '';
                        const amount = vp.selectedAmount !== null ? vp.selectedAmount : vp.pphAmount;
                        const amountFmt = amount ? Number(amount).toLocaleString('id-ID') : '';
                        const note = vp.linkedOther ? ' <span class="badge bg-secondary-subtle text-secondary">bukti potong lain</span>' : '';
                        rows += '<tr>'
                            + '<td><input type="checkbox" class="form-check-input tax-payment-check" value="' + vp.id + '" ' + checked + ' ' + disabled + '></td>'
                            + '<td>' + vp.notaNumber + note + '</td>'
                            + '<td>' + vp.notaDate + '</td>'
                            + '<td class="text-end">' + formatRupiah(vp.dpp) + '</td>'
                            + '<td><div class="input-group input-group-sm"><span class="input-group-text">Rp</span>'
                            + '<input type="text" inputmode="numeric" class="form-control rupiah-input text-end font-monospace tax-pph-amount" data-id="' + vp.id + '" value="' + amountFmt + '" ' + disabled + '></div></td>'
                            + '</tr>';
                    });
                    $('#vendorTaxPaymentList').html(rows || '<tr><td colspan="5" class="text-center text-muted py-3">Tidak ada pembayaran.</td></tr>');
                    recalcTaxTotal();
                }).fail(function() {
                    $('#vendorTaxPaymentList').html('<tr><td colspan="5" class="text-center text-danger py-3">Gagal memuat daftar pembayaran.</td></tr>');
                });
            });

            $('#vendorTaxPaymentList').on('change input', '.tax-payment-check, .tax-pph-amount', recalcTaxTotal);

            $('#vendorTaxForm').on('submit', function(e) {
                e.preventDefault();
                const id = $('#vendorTaxPaymentId').val();
                const btn = $('#btnSaveVendorTax');
                const alertBox = $('#vendorTaxAlert');

                const checked = $('#vendorTaxPaymentList .tax-payment-check:checked');
                if (checked.length === 0) {
                    alertBox.removeClass('d-none').text('Pilih minimal satu pembayaran vendor.');
                    return;
                }

                alertBox.addClass('d-none').text('');
                btn.prop('disabled', true);

                const formData = new FormData(this);
                checked.each(function() {
                    formData.append('paymentIds[]', $(this).val());
                });
                $('#vendorTaxPaymentList .tax-pph-amount').each(function() {
                    formData.append('pph_amounts[' + $(this).data('id') + ']', $(this).val());
                });

                $.ajax({
                    url: updateUrlTemplate.replace('__ID__', id),
                    method: 'POST',
                    data: formData,
                    processData: false,
                    contentType: false,
                    success: function(res) {
                        taxModal.hide();
                        $('#vendorTaxPageAlertText').text(res.message || 'Bukti potong PPh vendor berhasil disimpan.');
                        $('#vendorTaxPageAlert').removeClass('d-none').addClass('show');
                        table.ajax.reload(null, false);
                    },
                    error: function(xhr) {
                        const errors = xhr.responseJSON?.errors;
                        const msg = errors ? Object.values(errors).flat().join(' ') : (xhr.responseJSON?.message || 'Gagal menyimpan bukti potong vendor.');
                        alertBox.removeClass('d-none').text(msg);
                    },
                    complete: function() {
                        btn.prop('disabled', false);
                    }
                });
            });

            syncExportUrls();
        });
    </script>
@endpush
