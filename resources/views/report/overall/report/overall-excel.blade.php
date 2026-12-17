<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <title>Laporan Keseluruhan</title>
</head>

<body>
    @php
        $startLabel = $startDate ? \Carbon\Carbon::parse($startDate)->format('d-m-Y') : '-';
        $endLabel = $endDate ? \Carbon\Carbon::parse($endDate)->format('d-m-Y') : '-';
        $statusLabel = fn (?string $status): string => match ($status) {
            'paid' => 'Lunas',
            'unpaid' => 'Belum Lunas',
            default => 'Semua',
        };
        $factoryStatusLabel = $statusLabel($factoryStatus ?? null);
        $vendorStatusLabel = $statusLabel($vendorStatus ?? null);
        $searchText = trim((string) ($search ?? ''));
        $totalRows = $totalRows ?? $rows->count();
        $totals = $totals ?? app(\App\Services\Report\OverallReportService::class)->sumRows($rows);
        $printedAt = now()->format('d-m-Y H:i');
    @endphp

    <table>
        <thead>
            <tr>
                <th colspan="37">LAPORAN KESELURUHAN — REKAP END-TO-END ORDER</th>
            </tr>
            <tr>
                <th colspan="37">
                    Periode Muat: {{ $startLabel }} s/d {{ $endLabel }}  |  No. Kendaraan: {{ $plateNumber ?: 'Semua' }}  |  Pabrik: {{ $customerName ?? 'Semua' }}  |  Pemilik Kendaraan: {{ $fleetCompanyName ?? 'Semua' }}  |  Status Pabrik: {{ $factoryStatusLabel }}  |  Status Vendor: {{ $vendorStatusLabel }}@if ($searchText !== '')  |  Pencarian: {{ $searchText }}@endif  |  Total Order: {{ number_format($totalRows, 0, ',', '.') }}  |  Dicetak: {{ $printedAt }}
                </th>
            </tr>
            <tr>
                <th rowspan="2">No</th>
                <th colspan="8">INFO ORDER</th>
                <th colspan="11">PABRIK (PIUTANG)</th>
                <th colspan="4">KOMISI</th>
                <th colspan="11">CUSTOMER / NOTA PEMBAYARAN VENDOR</th>
                <th colspan="2">RINGKASAN</th>
            </tr>
            <tr>
                <th>Tanggal Muat</th>
                <th>No. Kendaraan</th>
                <th>Pabrik</th>
                <th>Jenis Barang</th>
                <th>Dari</th>
                <th>Tujuan</th>
                <th>Pemilik Kendaraan</th>
                <th>Nama Ekspedisi di Pabrik</th>

                <th>Tonase</th>
                <th>Ongkos</th>
                <th>Biaya Ditagihkan</th>
                <th>Jumlah</th>
                <th>Pajak</th>
                <th>Klaim</th>
                <th>Total Jumlah</th>
                <th>No. Invoice</th>
                <th>DP</th>
                <th>Tgl Bayar</th>
                <th>Lunas/Belum</th>

                <th>Nama</th>
                <th>Komisi</th>
                <th>Tgl Bayar</th>
                <th>Lunas/Belum</th>

                <th>Tonase Barang</th>
                <th>Ongkos Barang</th>
                <th>Biaya Ditagihkan</th>
                <th>Jumlah Harga</th>
                <th>Pajak</th>
                <th>Total Jumlah</th>
                <th>Tgl Terima SJ</th>
                <th>No. Nota Pembayaran</th>
                <th>DP</th>
                <th>Tgl Bayar</th>
                <th>Lunas/Belum</th>

                <th>Untung</th>
                <th>Keterangan</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $row)
                <tr>
                    <td>{{ $loop->iteration }}</td>
                    <td>{{ $row['order_date'] }}</td>
                    <td>{{ $row['plate_number'] }}</td>
                    <td>{{ $row['customer_name'] }}</td>
                    <td>{{ $row['material_name'] }}</td>
                    <td>{{ $row['origin'] }}</td>
                    <td>{{ $row['destination'] }}</td>
                    <td>{{ $row['fleet_owner'] }}</td>
                    <td>{{ $row['expedition_name'] }}</td>

                    <td>{{ $row['factory_tonase'] }}</td>
                    <td>{{ $row['factory_oa'] }}</td>
                    <td>{{ $row['factory_on_charge'] }}</td>
                    <td>{{ $row['factory_amount'] }}</td>
                    <td>{{ $row['factory_tax'] }}</td>
                    <td>{{ $row['factory_claim'] }}</td>
                    <td>{{ $row['factory_total'] }}</td>
                    <td>{{ $row['factory_invoice_no'] }}</td>
                    <td>{{ $row['factory_dp'] }}</td>
                    <td>{{ $row['factory_payment_date'] }}</td>
                    <td>{{ $row['factory_status'] }}</td>

                    <td>{{ $row['commission_name'] }}</td>
                    <td>{{ $row['commission_amount'] }}</td>
                    <td>{{ $row['commission_payment_date'] }}</td>
                    <td>{{ $row['commission_status'] }}</td>

                    <td>{{ $row['vendor_tonase'] }}</td>
                    <td>{{ $row['vendor_oa'] }}</td>
                    <td>{{ $row['vendor_on_charge'] }}</td>
                    <td>{{ $row['vendor_amount'] }}</td>
                    <td>{{ $row['vendor_tax'] }}</td>
                    <td>{{ $row['vendor_total'] }}</td>
                    <td>{{ $row['vendor_return_date'] }}</td>
                    <td>{{ $row['vendor_nota_no'] }}</td>
                    <td>{{ $row['vendor_dp'] }}</td>
                    <td>{{ $row['vendor_payment_date'] }}</td>
                    <td>{{ $row['vendor_status'] }}</td>

                    <td>{{ $row['profit'] }}</td>
                    <td>{{ $row['notes'] }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="37">Tidak ada data</td>
                </tr>
            @endforelse
            <tr>
                <td colspan="9">GRAND TOTAL</td>
                <td>{{ $totals['factory_tonase'] }}</td>
                <td>{{ $totals['factory_oa'] }}</td>
                <td>{{ $totals['factory_on_charge'] }}</td>
                <td>{{ $totals['factory_amount'] }}</td>
                <td>{{ $totals['factory_tax'] }}</td>
                <td>{{ $totals['factory_claim'] }}</td>
                <td>{{ $totals['factory_total'] }}</td>
                <td></td>
                <td>{{ $totals['factory_dp'] }}</td>
                <td colspan="3"></td>
                <td>{{ $totals['commission_amount'] }}</td>
                <td colspan="2"></td>
                <td>{{ $totals['vendor_tonase'] }}</td>
                <td>{{ $totals['vendor_oa'] }}</td>
                <td>{{ $totals['vendor_on_charge'] }}</td>
                <td>{{ $totals['vendor_amount'] }}</td>
                <td>{{ $totals['vendor_tax'] }}</td>
                <td>{{ $totals['vendor_total'] }}</td>
                <td colspan="2"></td>
                <td>{{ $totals['vendor_dp'] }}</td>
                <td colspan="2"></td>
                <td>{{ $totals['profit'] }}</td>
                <td></td>
            </tr>
        </tbody>
    </table>
</body>

</html>
