@extends('layouts.main', [
    'title' => $title,
    'pageTitle' => $title,
    'firstSegment' => 'Supplier',
    'secondSegment' => $title,
])

@push('style')
    <link rel="stylesheet" type="text/css" href="{{ asset('assets/css/vendors/sweetalert2.css') }}">
@endpush

@section('content')
    <div class="col-sm-12">
        <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-3">
            <div>
                <h4 class="fw-bold mb-0 text-dark">Nota {{ $nota->code }}</h4>
                <p class="text-muted mb-0 fs-12">
                    {{ $nota->supplier?->name ?? $nota->supplierCode }} · dibuat {{ $nota->created_at?->format('d-m-Y') }}
                    @if ($nota->createdBy) oleh {{ $nota->createdBy }} @endif
                </p>
            </div>
            <div class="d-flex gap-2">
                <a href="{{ route($view . 'pdf', $nota->code) }}" target="_blank" class="btn btn-outline-danger btn-sm rounded-pill px-3">
                    <i class="mdi mdi-file-pdf-box me-1"></i> Cetak Nota (PDF)
                </a>
                <a href="{{ route($view . 'excel', $nota->code) }}" class="btn btn-outline-success btn-sm rounded-pill px-3">
                    <i class="mdi mdi-file-excel-box me-1"></i> Unduh Excel
                </a>
                <a href="{{ route($view . 'index') }}" class="btn btn-outline-secondary btn-sm rounded-pill px-3">Kembali</a>
            </div>
        </div>

        <div class="row g-3 mb-4">
            <div class="col-md-3">
                <div class="card border-0 shadow-sm rounded-3"><div class="card-body">
                    <div class="text-muted fs-12">Status</div>

        @if ($nota->status === 'pending')
                        <span class="badge bg-warning text-dark">Menunggu Pembayaran</span>
                    @elseif ($nota->status === 'paid')
                        <span class="badge bg-success">Lunas</span>
                    @else
                        <span class="badge bg-secondary">Dibatalkan</span>
                    @endif
                </div></div>
            </div>
            <div class="col-md-3">
                <div class="card border-0 shadow-sm rounded-3"><div class="card-body">
                    <div class="text-muted fs-12">Total Nota</div>
                    <div class="fw-bold fs-18">Rp {{ number_format($nota->totalAmount, 0, ',', '.') }}</div>
                </div></div>
            </div>
            <div class="col-md-3">
                <div class="card border-0 shadow-sm rounded-3"><div class="card-body">
                    <div class="text-muted fs-12">Tanggal Bayar</div>
                    <div class="fw-bold fs-18">{{ $nota->paidDate ? \Illuminate\Support\Carbon::parse($nota->paidDate)->format('d-m-Y') : '-' }}</div>
                </div></div>
            </div>
            <div class="col-md-3">
                <div class="card border-0 shadow-sm rounded-3"><div class="card-body">
                    <div class="text-muted fs-12">Kode Pembayaran</div>
                    <div class="fw-bold fs-18">{{ $nota->batchCode ?? '-' }}</div>
                </div></div>
            </div>
        </div>

        @if ($nota->description)
            <div class="alert alert-light border mb-4">{{ $nota->description }}</div>
        @endif

        <div class="card border-0 shadow-sm rounded-3 mb-4">
            <div class="card-body">
                <div class="fw-semibold mb-3">Tujuan Bayar (Supplier)</div>
                <div class="row g-3">
                    <div class="col-md-3">
                        <div class="text-muted fs-12">Supplier</div>
                        <div class="fw-semibold">{{ $nota->supplier?->name ?? $nota->supplierCode }}</div>
                    </div>
                    <div class="col-md-3">
                        <div class="text-muted fs-12">Bank Tujuan</div>
                        <div class="fw-semibold">{{ $nota->supplier?->bank_name ?: '- belum diisi di Data Supplier -' }}</div>
                    </div>
                    <div class="col-md-3">
                        <div class="text-muted fs-12">No Rekening Tujuan</div>
                        <div class="fw-semibold">{{ $nota->supplier?->bank_account_number ?: '- belum diisi di Data Supplier -' }}</div>
                    </div>
                    <div class="col-md-3">
                        <div class="text-muted fs-12">Atas Nama</div>
                        <div class="fw-semibold">{{ $nota->supplier?->bank_account_name ?: '- belum diisi di Data Supplier -' }}</div>
                    </div>
                </div>
            </div>
        </div>

                    @if ($nota->payments->isNotEmpty())
            <div class="card border-0 shadow-sm rounded-3 mb-4">
                <div class="card-body">
                    <div class="fw-semibold mb-3">Pembayaran per Perusahaan</div>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead>
                                <tr><th>Perusahaan</th><th>Tanggal Bayar</th><th>Sumber Dana</th><th>Kode Pembayaran</th><th class="text-end">Nominal</th></tr>
                            </thead>
                            <tbody>
                                @foreach ($nota->payments as $payment)
                                    <tr>
                                        <td>{{ $payment->groupLabel }}</td>
                                        <td>{{ $payment->paidDate?->format('d-m-Y') }}</td>
                                        <td>{{ $payment->userBank ? (($payment->userBank->bank->name ?? 'Bank') . ' · ' . $payment->userBank->accountNumber . ' · ' . $payment->userBank->accountName) : '-' }}</td>
                                        <td>{{ $payment->batchCode }}</td>
                                        <td class="text-end">Rp {{ number_format($payment->amount, 0, ',', '.') }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        @endif

        <div class="card border-0 shadow-sm rounded-3 mb-4">
            <div class="card-body">
                <div class="fw-semibold mb-3">Rincian per Perusahaan Mobil</div>
                @forelse ($blocks as $block)
                    <div class="fw-semibold mt-3 mb-2">{{ $block['label'] }}</div>
                    <div class="table-responsive mb-2">
                        <table class="table table-sm align-middle mb-0">
                            <thead>
                                <tr><th>No PO</th><th>Tgl Pembelian</th><th>Tgl Pemakaian</th><th>Plat Mobil</th><th class="text-end">Nominal</th></tr>
                            </thead>
                            <tbody>
                                @foreach ($block['rows'] as $row)
                                    <tr>
                                        <td>{{ ($row['showPurchase'] ?? true) ? $row['purchaseCode'] : '' }}</td>
                                        <td>{{ ($row['showPurchase'] ?? true) ? $row['dateLabel'] : '' }}</td>
                                        <td>{{ $row['usageDateLabel'] ?? '-' }}</td>
                                        <td>{{ $row['plate'] }}</td>
                                        <td class="text-end">Rp {{ number_format($row['amount'], 0, ',', '.') }}</td>
                                    </tr>
                                @endforeach
                                <tr class="fw-semibold">
                                    <td colspan="4" class="text-end">Total {{ $block['label'] }}</td>
                                    <td class="text-end">Rp {{ number_format($block['total'], 0, ',', '.') }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                @empty
                    <p class="text-muted mb-0">Tidak ada rincian.</p>
                @endforelse
                @if (($externalVendorCount ?? 0) > 0)
                    <div class="d-flex justify-content-end mt-3">
                        <div class="fw-semibold">Total Vendor Luar ({{ $externalVendorCount }} vendor): Rp {{ number_format($externalTotal, 0, ',', '.') }}</div>
                    </div>
                @endif
                <div class="d-flex justify-content-end mt-2">
                    <div class="fw-bold">Grand Total: Rp {{ number_format($grandTotal, 0, ',', '.') }}</div>
                </div>
            </div>
        </div>

        @if ($nota->status === 'pending')
            <div class="card border-0 shadow-sm rounded-3">
                <div class="card-body">
                    <div class="fw-semibold mb-3">Pembayaran oleh Kasir</div>
                    <form method="POST" action="{{ route($view . 'pay', $nota->code) }}" id="pay-form">
                        @csrf
                        <p class="text-muted fs-12">Setiap perusahaan dibayar dengan tanggal dan rekening sumber dananya sendiri. Seluruh vendor luar dibayar jadi satu melalui rekening Hendri Wijaya. Rekening sudah terisi otomatis dan dapat diganti bila perlu.</p>
                        <div class="table-responsive mb-3">
                            <table class="table table-sm align-middle mb-0">
                                <thead>
                                    <tr><th>Perusahaan</th><th class="text-end">Nominal</th><th style="width: 190px;">Tanggal Bayar</th><th style="width: 340px;">Rekening Sumber Dana</th></tr>
                                </thead>
                                <tbody>
                                    @foreach ($payGroups as $groupKey => $group)
                                        <tr>
                                            <td class="fw-semibold">{{ $group['label'] }}</td>
                                            <td class="text-end">Rp {{ number_format($group['total'], 0, ',', '.') }}</td>
                                            <td>
                                                <input type="date" name="payments[{{ $groupKey }}][paidDate]" class="form-control form-control-sm" value="{{ now()->format('Y-m-d') }}" required>
                                            </td>
                                            <td>
                                                <select name="payments[{{ $groupKey }}][userBankCode]" class="form-select form-select-sm" required>
                                                    <option value="">Pilih rekening</option>
                                                    @foreach ($banks as $bank)
                                                        <option value="{{ $bank->code }}" @selected(($defaultBanks[$groupKey] ?? null) === $bank->code)>{{ ($bank->bank->name ?? 'Bank') . ' · ' . $bank->accountNumber . ' · ' . $bank->accountName }}</option>
                                                    @endforeach
                                                </select>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        <button type="submit" class="btn btn-success rounded-pill px-4">Bayar Nota</button>
                    </form>
                    <form method="POST" action="{{ route($view . 'cancel', $nota->code) }}" class="mt-3" id="cancel-form">
                        @csrf
                        <button type="submit" class="btn btn-outline-danger btn-sm rounded-pill px-3">Batalkan Nota</button>
                        <span class="text-muted fs-12 ms-2">Pembatalan melepas kunci PO di nota ini.</span>
                    </form>
                </div>
            </div>
        @endif
    </div>
@endsection

@push('script')
    <script src="{{ asset('assets/js/sweet-alert/sweetalert2.min.js') }}"></script>
    <script src="{{ asset('assets/js/sweet-alert/sweetalert.min.js') }}"></script>
    <script>
        function confirmNotaSubmit(form, title, text, confirmButtonText) {
            if (window.Swal && typeof Swal.fire === 'function') {
                Swal.fire({
                    title: title,
                    text: text,
                    icon: 'warning',
                    showCancelButton: true,
                    confirmButtonText: confirmButtonText,
                    cancelButtonText: 'Kembali'
                }).then(function (result) {
                    if (result.isConfirmed) {
                        form.submit();
                    }
                });
            } else if (window.confirm(title + '\n' + text)) {
                form.submit();
            }
        }
        const payForm = document.getElementById('pay-form');
        if (payForm) {
            payForm.addEventListener('submit', function (event) {
                event.preventDefault();
                confirmNotaSubmit(payForm, 'Bayar nota ini?', 'Pembayaran akan langsung tercatat ke PO, riwayat pembayaran, dan mutasi bank.', 'Ya, bayar');
            });
        }
        const cancelForm = document.getElementById('cancel-form');
        if (cancelForm) {
            cancelForm.addEventListener('submit', function (event) {
                event.preventDefault();
                confirmNotaSubmit(cancelForm, 'Batalkan nota ini?', 'PO di dalamnya dapat dibayar kembali melalui jalur biasa.', 'Ya, batalkan');
            });
        }
    </script>
@endpush
