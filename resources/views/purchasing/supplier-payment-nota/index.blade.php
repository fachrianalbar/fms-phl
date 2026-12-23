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
                <p class="text-muted mb-0 fs-12">Nota pengajuan pembayaran supplier untuk kasir. Nota yang menunggu pembayaran mengunci PO di dalamnya.</p>
            </div>
            <a href="{{ route($view . 'create') }}" class="btn btn-primary btn-sm rounded-pill px-3 shadow-sm">
                <i class="mdi mdi-plus me-1"></i> Buat Nota
            </a>
        </div>

        <div class="row g-3 mb-4">
            <div class="col-md-4">
                <div class="card border-0 shadow-sm rounded-3">
                    <div class="card-body">
                        <div class="text-muted fs-12">Menunggu Pembayaran</div>
                        <div class="fw-bold fs-20">{{ $pendingCount }} nota</div>
                        <div class="text-muted fs-12">Rp {{ number_format($pendingTotal, 0, ',', '.') }}</div>
                    </div>
                </div>
            </div>
        </div>

        <div class="card border-0 shadow-sm rounded-3">
            <div class="card-body">
                <form method="GET" class="row g-2 align-items-end mb-3">
                    <div class="col-md-3">
                        <label class="form-label fs-12 fw-semibold">Status</label>
                        <select name="status" class="form-select form-select-sm">
                            <option value="pending" @selected($status === 'pending')>Menunggu Pembayaran</option>
                            <option value="paid" @selected($status === 'paid')>Lunas</option>
                            <option value="cancelled" @selected($status === 'cancelled')>Dibatalkan</option>
                            <option value="all" @selected($status === 'all')>Semua</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fs-12 fw-semibold">Supplier</label>
                        <select name="supplierCode" class="form-select form-select-sm">
                            <option value="">Semua Supplier</option>
                            @foreach ($suppliers as $supplier)
                                <option value="{{ $supplier->code }}" @selected(request('supplierCode') === $supplier->code)>{{ $supplier->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label fs-12 fw-semibold">Dari Tgl Nota Pembelian</label>
                        <input type="date" name="purchaseStartDate" class="form-control form-control-sm" value="{{ request('purchaseStartDate') }}">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label fs-12 fw-semibold">Sampai Tgl Nota Pembelian</label>
                        <input type="date" name="purchaseEndDate" class="form-control form-control-sm" value="{{ request('purchaseEndDate') }}">
                    </div>
                    <div class="col-md-1">
                        <button type="submit" class="btn btn-outline-primary btn-sm rounded-pill px-3">Tampilkan</button>
                    </div>
                    <div class="col-md-3">
                        <div class="text-muted fs-12">Periode tagihan mengikuti tanggal nota pembelian (PO) di dalam nota, bukan tanggal nota pembayaran dibuat/dibayar.</div>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label fs-12 fw-semibold">Dari Tgl Buat Nota</label>
                        <input type="date" name="startDate" class="form-control form-control-sm" value="{{ request('startDate') }}">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label fs-12 fw-semibold">Sampai Tgl Buat Nota</label>
                        <input type="date" name="endDate" class="form-control form-control-sm" value="{{ request('endDate') }}">
                    </div>
                </form>

                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead>
                            <tr>
                                <th>No Nota</th>
                                <th>Tanggal Buat</th>
                                <th>Periode Tgl Nota Pembelian</th>
                                <th>Supplier</th>
                                <th class="text-center">Jumlah PO</th>
                                <th class="text-end">Total</th>
                                <th>Status</th>
                                <th>Tanggal Bayar</th>
                                <th class="text-end">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($notas as $nota)
                                <tr>
                                    <td class="fw-semibold">{{ $nota->code }}</td>
                                    <td>{{ $nota->created_at?->format('d-m-Y') }}</td>
                                    <td>
                                        @php
                                            $purchaseDates = $nota->details
                                                ->map(fn ($detail) => $detail->purchase?->date ? \Illuminate\Support\Carbon::parse($detail->purchase->date) : null)
                                                ->filter();
                                        @endphp
                                        @if ($purchaseDates->isEmpty())
                                            -
                                        @elseif ($purchaseDates->min()->isSameDay($purchaseDates->max()))
                                            {{ $purchaseDates->min()->format('d-m-Y') }}
                                        @else
                                            {{ $purchaseDates->min()->format('d-m-Y') }} s/d {{ $purchaseDates->max()->format('d-m-Y') }}
                                        @endif
                                    </td>
                                    <td>{{ $nota->supplier?->name ?? $nota->supplierCode }}</td>
                                    <td class="text-center">{{ $nota->details->count() }}</td>
                                    <td class="text-end">Rp {{ number_format($nota->totalAmount, 0, ',', '.') }}</td>
                                    <td>
                                        @if ($nota->status === 'pending')
                                            <span class="badge bg-warning text-dark">Menunggu Pembayaran</span>
                                        @elseif ($nota->status === 'paid')
                                            <span class="badge bg-success">Lunas</span>
                                        @else
                                            <span class="badge bg-secondary">Dibatalkan</span>
                                        @endif
                                    </td>
                                    <td>{{ $nota->paidDate ? \Illuminate\Support\Carbon::parse($nota->paidDate)->format('d-m-Y') : '-' }}</td>
                                    <td class="text-end">
                                        <a href="{{ route($view . 'show', $nota->code) }}" class="btn btn-sm btn-outline-primary rounded-pill px-3">
                                            {{ $nota->status === 'pending' ? 'Lihat & Bayar' : 'Lihat' }}
                                        </a>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="9" class="text-center text-muted py-4">Belum ada nota pada filter ini.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
@endsection
