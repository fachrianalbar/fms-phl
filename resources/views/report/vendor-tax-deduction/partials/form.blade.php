@php
    $isEdit = isset($deduction);
    $selectedCodes = old('notaCodes', $selectedNotaCodes ?? []);
    $pphMap = old('pph_amounts', $pphAmounts ?? []);
@endphp

<form method="POST" enctype="multipart/form-data"
    action="{{ $isEdit ? route('report.vendor-tax-deduction.update', $deduction->id) : route('report.vendor-tax-deduction.store') }}">
    @csrf
    @if ($isEdit)
        @method('PUT')
    @endif

    <div class="row g-3">
        <div class="col-md-6">
            <label class="form-label fw-semibold small" for="fleetCompanyCode">Vendor <span class="text-danger">*</span></label>
            <select class="form-select select2-filter @error('fleetCompanyCode') is-invalid @enderror" id="fleetCompanyCode"
                name="fleetCompanyCode" data-placeholder="Pilih Vendor">
                <option value="">Pilih Vendor</option>
                @foreach ($vendors as $vendor)
                    <option value="{{ $vendor->code }}"
                        {{ old('fleetCompanyCode', $isEdit ? $deduction->fleetCompanyCode : '') === $vendor->code ? 'selected' : '' }}>
                        {{ $vendor->name }}
                    </option>
                @endforeach
            </select>
            @error('fleetCompanyCode')
                <div class="invalid-feedback d-block">{{ $message }}</div>
            @enderror
        </div>

        <div class="col-md-6">
            <label class="form-label fw-semibold small" for="withholding_tax_number">No Bukti Potong</label>
            <input type="text" class="form-control @error('withholding_tax_number') is-invalid @enderror"
                id="withholding_tax_number" name="withholding_tax_number" maxlength="100"
                placeholder="Masukkan nomor bukti potong"
                value="{{ old('withholding_tax_number', $isEdit ? $deduction->withholding_tax_number : '') }}">
            @error('withholding_tax_number')
                <div class="invalid-feedback d-block">{{ $message }}</div>
            @enderror
        </div>

        <div class="col-md-6">
            <label class="form-label fw-semibold small" for="withholding_tax_amount">Nominal Bukti Potong (Total PPh)</label>
            <div class="input-group">
                <span class="input-group-text">Rp</span>
                <input type="text" inputmode="numeric"
                    class="form-control rupiah-input text-end font-monospace @error('withholding_tax_amount') is-invalid @enderror"
                    id="withholding_tax_amount" name="withholding_tax_amount" placeholder="0"
                    value="{{ old('withholding_tax_amount', $isEdit ? number_format((float) $deduction->withholding_tax_amount, 0, ',', '.') : '') }}">
            </div>
            @error('withholding_tax_amount')
                <div class="invalid-feedback d-block">{{ $message }}</div>
            @enderror
        </div>

        <div class="col-md-6">
            <label class="form-label fw-semibold small" for="withholding_tax_date">Tgl Bukti Potong</label>
            <input type="text" class="form-control @error('withholding_tax_date') is-invalid @enderror"
                id="withholding_tax_date" name="withholding_tax_date" placeholder="YYYY-MM-DD"
                value="{{ old('withholding_tax_date', $isEdit && $deduction->withholding_tax_date ? $deduction->withholding_tax_date->format('Y-m-d') : '') }}">
            @error('withholding_tax_date')
                <div class="invalid-feedback d-block">{{ $message }}</div>
            @enderror
        </div>

        <div class="col-md-6">
            <label class="form-label fw-semibold small" for="file">Upload File Bukti Potong (opsional)</label>
            <input type="file" class="form-control @error('file') is-invalid @enderror" id="file" name="file"
                accept=".jpg,.jpeg,.png,.pdf">
            <small class="text-muted">JPG, PNG, atau PDF, maks 4 MB.</small>
            @if ($isEdit && $deduction->file_name)
                <div class="mt-1">
                    <a href="{{ route('report.vendor-tax-deduction.file', $deduction->id) }}" target="_blank" class="text-primary small">
                        <i class="mdi mdi-file-document-outline"></i> File saat ini: {{ $deduction->file_name }}
                    </a>
                </div>
            @endif
            @error('file')
                <div class="invalid-feedback d-block">{{ $message }}</div>
            @enderror
        </div>

        <div class="col-md-6">
            <label class="form-label fw-semibold small" for="description">Keterangan</label>
            <input type="text" class="form-control @error('description') is-invalid @enderror" id="description"
                name="description" placeholder="Keterangan tambahan (opsional)"
                value="{{ old('description', $isEdit ? $deduction->description : '') }}">
            @error('description')
                <div class="invalid-feedback d-block">{{ $message }}</div>
            @enderror
        </div>
    </div>

    <div class="mt-4">
        <div class="d-flex justify-content-between align-items-center mb-2">
            <label class="form-label fw-semibold small mb-0">Pilih Nota <span class="text-danger">*</span></label>
            <small class="text-muted" id="invoicePickerInfo">Pilih vendor dulu untuk menampilkan nota.</small>
        </div>

        @error('notaCodes')
            <div class="alert alert-danger py-2 px-3 small mb-2">{{ $message }}</div>
        @enderror

        <div class="table-responsive custom-scrollbar border rounded" style="max-height: 420px; overflow-y: auto;">
            <table class="table table-sm align-middle mb-0" id="notaPickerTable">
                <thead class="table-light">
                    <tr>
                        <th class="text-center" style="width: 44px;">
                            <input type="checkbox" class="form-check-input" id="checkAllNotas" title="Pilih semua">
                        </th>
                        <th>No Nota</th>
                        <th class="text-center">Tgl Nota</th>
                        <th class="text-end">DPP</th>
                        <th class="text-end" style="width: 200px;">PPh per Nota (opsional)</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody id="notaPickerBody">
                    <tr>
                        <td colspan="6" class="text-center text-muted py-3">Belum ada data.</td>
                    </tr>
                </tbody>
            </table>
        </div>
        <small class="text-muted">Nota yang sudah tercakup potongan pajak vendor lain tidak bisa dipilih lagi. Nominal PPh per nota boleh dikosongkan.</small>
    </div>

    <div class="d-flex justify-content-end gap-2 mt-4">
        <a href="{{ route('report.vendor-tax-deduction.index') }}" class="btn btn-light">Batal</a>
        <button type="submit" class="btn btn-primary d-inline-flex align-items-center gap-1">
            <i class="mdi mdi-content-save-outline"></i> {{ $isEdit ? 'Simpan Perubahan' : 'Buat Potongan Pajak Vendor' }}
        </button>
    </div>
</form>

@push('script')
    <script>
        document.addEventListener("DOMContentLoaded", function() {
            $("#fleetCompanyCode").select2({ width: "100%", placeholder: "Pilih" });
        });
        $(document).ready(function() {
            const notasUrl = "{{ route('report.vendor-tax-deduction.notas') }}";
            const selectedCodes = @json(array_values((array) $selectedCodes));
            const pphMap = @json((object) $pphMap);
            const excludeCode = @json($isEdit ? $deduction->code : null);

            flatpickr('#withholding_tax_date', {
                dateFormat: 'Y-m-d',
                allowInput: true
            });

            function formatRupiah(value) {
                return 'Rp ' + Math.round(value).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.');
            }

            function syncPickerInfo() {
                const checked = $('#notaPickerBody .nota-check:checked').length;
                $('#invoicePickerInfo').text(checked + ' nota terpilih');
                const total = $('#notaPickerBody .nota-check').length;
                $('#checkAllNotas').prop('checked', total > 0 && checked === total);
            }

            function loadNotas(fleetCompanyCode) {
                const body = $('#notaPickerBody');
                if (!fleetCompanyCode) {
                    body.html('<tr><td colspan="6" class="text-center text-muted py-3">Pilih vendor dulu untuk menampilkan nota.</td></tr>');
                    $('#invoicePickerInfo').text('Pilih vendor dulu untuk menampilkan nota.');
                    return;
                }

                body.html('<tr><td colspan="6" class="text-center text-muted py-3">Memuat nota...</td></tr>');

                $.getJSON(notasUrl, { fleetCompanyCode: fleetCompanyCode, excludeDeductionCode: excludeCode }, function(res) {
                    const rows = res.data || [];
                    if (rows.length === 0) {
                        body.html('<tr><td colspan="6" class="text-center text-muted py-3">Tidak ada nota untuk vendor ini.</td></tr>');
                        $('#invoicePickerInfo').text('0 nota terpilih');
                        return;
                    }

                    let html = '';
                    rows.forEach(function(nota) {
                        const checked = selectedCodes.includes(nota.code) ? 'checked' : '';
                        const disabled = nota.linked ? 'disabled' : '';
                        const pphVal = pphMap[nota.code] ?? '';
                        const status = nota.linked
                            ? '<span class="badge bg-warning-subtle text-warning">Sudah di potongan lain</span>'
                            : '<span class="badge bg-success-subtle text-success">Tersedia</span>';

                        html += '<tr>'
                            + '<td class="text-center"><input type="checkbox" class="form-check-input nota-check" name="notaCodes[]" value="' + nota.code + '" ' + checked + ' ' + disabled + '></td>'
                            + '<td class="font-monospace fw-semibold text-dark">' + nota.notaNumber + '</td>'
                            + '<td class="text-center font-monospace">' + nota.notaDate + '</td>'
                            + '<td class="text-end font-monospace">' + formatRupiah(nota.dpp) + '</td>'
                            + '<td><input type="text" inputmode="numeric" class="form-control form-control-sm rupiah-input text-end font-monospace" name="pph_amounts[' + nota.code + ']" placeholder="0" value="' + pphVal + '" ' + disabled + '></td>'
                            + '<td>' + status + '</td>'
                            + '</tr>';
                    });
                    body.html(html);
                    syncPickerInfo();
                }).fail(function() {
                    body.html('<tr><td colspan="6" class="text-center text-danger py-3">Gagal memuat nota.</td></tr>');
                });
            }

            $('#fleetCompanyCode').on('change', function() {
                loadNotas($(this).val());
            });

            $('#notaPickerBody').on('change', '.nota-check', syncPickerInfo);

            $('#checkAllNotas').on('change', function() {
                const checked = $(this).is(':checked');
                $('#notaPickerBody .nota-check:not(:disabled)').prop('checked', checked);
                syncPickerInfo();
            });

            const initialVendor = $('#fleetCompanyCode').val();
            if (initialVendor) {
                loadNotas(initialVendor);
            }
        });
    </script>
@endpush
