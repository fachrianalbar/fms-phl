@extends('layouts.main', [
    'title' => $title,
    'pageTitle' => $title,
    'firstSegment' => 'Supplier',
    'secondSegment' => $title,
])

@section('content')
    <div class="col-sm-12">
        <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-3">
            <div>
                <h4 class="fw-bold mb-0 text-dark">{{ $title }}</h4>
                <p class="text-muted mb-0 fs-12">Satu nota untuk satu supplier. PO terpilih akan terkunci sampai nota dibayar atau dibatalkan.</p>
            </div>
            <a href="{{ route($view . 'index') }}" class="btn btn-outline-secondary btn-sm rounded-pill px-3">Kembali</a>
        </div>

        <form method="POST" action="{{ route($view . 'store') }}" id="nota-form">
            @csrf
            <div class="card border-0 shadow-sm rounded-3 mb-4">
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-md-5">
                            <label class="form-label fs-12 fw-semibold">Supplier</label>
                            <select name="supplierCode" id="supplierCode" class="form-select" required>
                                <option value="">Pilih supplier</option>
                                @foreach ($suppliers as $supplier)
                                    <option value="{{ $supplier->code }}" @selected($supplierCode === $supplier->code)>{{ $supplier->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label fs-12 fw-semibold">Dari Tanggal PO</label>
                            <input type="date" id="filterStartDate" class="form-control">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label fs-12 fw-semibold">Sampai Tanggal PO</label>
                            <input type="date" id="filterEndDate" class="form-control">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fs-12 fw-semibold">Keterangan (opsional)</label>
                            <input type="text" name="description" class="form-control" maxlength="255" value="{{ old('description') }}" placeholder="Mis. Pengajuan pembayaran minggu ini">
                        </div>
                    </div>
                </div>
            </div>

            <div class="card border-0 shadow-sm rounded-3">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <div class="fw-semibold">PO Belum Lunas <span class="text-muted fs-12">(urut tanggal pembelian terlama dulu)</span></div>
                        <div class="fs-12">Total nota: <span class="fw-bold" id="nota-total">Rp 0</span></div>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th style="width: 40px;"><input type="checkbox" id="check-all" class="form-check-input"></th>
                                    <th>No PO</th>
                                    <th>Tgl Pembelian</th>
                                    <th>Tgl Jatuh Tempo</th>
                                    <th>Mobil</th>
                                    <th class="text-end">Tagihan</th>
                                    <th class="text-end">Terbayar</th>
                                    <th class="text-end">Sisa Hutang</th>
                                    <th class="text-end" style="width: 190px;">Nominal Nota</th>
                                </tr>
                            </thead>
                            <tbody id="po-rows">
                                <tr><td colspan="9" class="text-center text-muted py-4">Pilih supplier terlebih dahulu.</td></tr>
                            </tbody>
                        </table>
                    </div>
                    <div class="d-flex justify-content-end mt-3">
                        <button type="submit" class="btn btn-primary rounded-pill px-4" id="btn-submit" disabled>Simpan Nota</button>
                    </div>
                </div>
            </div>
        </form>
    </div>
@endsection

@push('script')
    <script>
        const rowsEl = document.getElementById('po-rows');
        const totalEl = document.getElementById('nota-total');
        const submitBtn = document.getElementById('btn-submit');
        const supplierSelect = document.getElementById('supplierCode');
        const checkAll = document.getElementById('check-all');

        function formatRupiah(value) {
            return 'Rp ' + Number(value || 0).toLocaleString('id-ID');
        }

        function recalculate() {
            let total = 0;
            let checked = 0;
            document.querySelectorAll('.po-check:checked').forEach(function (checkbox) {
                const row = checkbox.closest('tr');
                const amountInput = row.querySelector('.po-amount');
                total += Number(amountInput.value || 0);
                checked++;
            });
            totalEl.textContent = formatRupiah(total);
            submitBtn.disabled = checked === 0;
        }

        function renderRows(rows) {
            if (!rows.length) {
                rowsEl.innerHTML = '<tr><td colspan="9" class="text-center text-muted py-4">Tidak ada PO belum lunas untuk supplier ini.</td></tr>';
                recalculate();
                return;
            }

            rowsEl.innerHTML = rows.map(function (row, index) {
                const locked = row.lockedByNota !== null;
                return '<tr class="' + (locked ? 'table-light text-muted' : '') + '">' +
                    '<td><input type="checkbox" class="form-check-input po-check" data-index="' + index + '" ' + (locked ? 'disabled' : '') + '></td>' +
                    '<td class="fw-semibold">' + row.code + (locked ? '<div class="fs-11">Sudah di nota ' + row.lockedByNota + '</div>' : '') + '</td>' +
                    '<td>' + row.dateLabel + '</td>' +
                    '<td>' + row.dueDateLabel + '</td>' +
                    '<td class="fs-12">' + (row.vehicleText || '-') + '</td>' +
                    '<td class="text-end">' + formatRupiah(row.billing) + '</td>' +
                    '<td class="text-end">' + formatRupiah(row.paid) + '</td>' +
                    '<td class="text-end fw-semibold">' + formatRupiah(row.remaining) + '</td>' +
                    '<td class="text-end">' +
                        '<input type="hidden" name="items[' + index + '][purchase_code]" value="' + row.code + '" disabled class="po-code">' +
                        '<input type="number" name="items[' + index + '][amount]" class="form-control form-control-sm text-end po-amount" min="1" max="' + row.remaining + '" value="' + row.remaining + '" disabled>' +
                    '</td>' +
                '</tr>';
            }).join('');

            document.querySelectorAll('.po-check').forEach(function (checkbox) {
                checkbox.addEventListener('change', function () {
                    const row = checkbox.closest('tr');
                    row.querySelector('.po-code').disabled = !checkbox.checked;
                    row.querySelector('.po-amount').disabled = !checkbox.checked;
                    recalculate();
                });
            });
            document.querySelectorAll('.po-amount').forEach(function (input) {
                input.addEventListener('input', recalculate);
            });
            recalculate();
        }

        function loadPurchases() {
            const supplierCode = supplierSelect.value;
            if (!supplierCode) {
                rowsEl.innerHTML = '<tr><td colspan="9" class="text-center text-muted py-4">Pilih supplier terlebih dahulu.</td></tr>';
                recalculate();
                return;
            }
            rowsEl.innerHTML = '<tr><td colspan="9" class="text-center text-muted py-4">Memuat PO...</td></tr>';
            const params = new URLSearchParams();
            const startDate = document.getElementById('filterStartDate').value;
            const endDate = document.getElementById('filterEndDate').value;
            if (startDate) params.set('startDate', startDate);
            if (endDate) params.set('endDate', endDate);
            const query = params.toString() ? '?' + params.toString() : '';
            fetch('{{ url('purchasing/supplier-payment-nota/unpaid') }}/' + encodeURIComponent(supplierCode) + query, {
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            })
                .then(function (response) { return response.json(); })
                .then(function (json) { renderRows(json.data || []); })
                .catch(function () {
                    rowsEl.innerHTML = '<tr><td colspan="9" class="text-center text-danger py-4">Gagal memuat PO. Silakan coba lagi.</td></tr>';
                });
        }

        supplierSelect.addEventListener('change', loadPurchases);
        document.getElementById('filterStartDate').addEventListener('change', loadPurchases);
        document.getElementById('filterEndDate').addEventListener('change', loadPurchases);
        checkAll.addEventListener('change', function () {
            document.querySelectorAll('.po-check:not(:disabled)').forEach(function (checkbox) {
                checkbox.checked = checkAll.checked;
                checkbox.dispatchEvent(new Event('change'));
            });
        });
        if (supplierSelect.value) {
            loadPurchases();
        }
    </script>
@endpush
