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
            <div class="card-header bg-white py-3 border-bottom" style="border-color: #e2e8f0;">
                <h4 class="mb-1 fw-bold text-dark d-flex align-items-center gap-2">
                    <i class="mdi mdi-file-document-plus-outline text-primary fs-20"></i>
                    Buat Potongan Pajak Vendor
                </h4>
                <small class="text-muted">Pilih vendor dan nota yang tercakup, lalu isi data bukti potong PPh-nya</small>
            </div>

            <div class="card-body p-4">
                @include('partials.alert')
                @include('report.vendor-tax-deduction.partials.form')
            </div>
        </div>
    </div>
@endsection

@push('script')
    @include('report.partials.maintenance-report-script')
@endpush
