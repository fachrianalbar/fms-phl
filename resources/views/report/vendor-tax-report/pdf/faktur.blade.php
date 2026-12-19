<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <title>Laporan Pajak Vendor — Faktur Pajak</title>
    <style>
        @page { margin: 10px; }
        body { font-family: Arial, sans-serif; margin: 0; padding: 0; background-color: #fff; color: #0f172a; }
        h1 { text-align: center; font-size: 14px; margin: 0 0 6px; text-transform: uppercase; letter-spacing: 0.4px; }
        .info { margin-bottom: 6px; font-size: 9px; text-align: center; color: #334155; }
        .kpi-table { width: 100%; border-collapse: collapse; margin-bottom: 8px; }
        .kpi-table td { border: 1px solid #cbd5e1; background-color: #f8fafc; padding: 4px 6px; font-size: 8.5px; text-align: center; width: 25%; }
        .kpi-label { font-size: 7.5px; color: #64748b; text-transform: uppercase; }
        .kpi-val { font-size: 10.5px; font-weight: bold; color: #0f172a; margin-top: 2px; }
        table.data { width: 100%; border-collapse: collapse; }
        table.data th, table.data td { border: 1px solid #94a3b8; padding: 3px 4px; font-size: 7.5px; vertical-align: top; }
        table.data th { background-color: #4f46e5; color: #fff; font-weight: bold; text-align: center; }
        tr.group-row td { background-color: #eef2ff; font-weight: bold; color: #1e293b; }
        tr.detail-row td { background-color: #ffffff; color: #475569; }
        tr.total-row td { background-color: #e2e8f0; font-weight: bold; color: #0f172a; }
        .text-center { text-align: center; }
        .text-left { text-align: left; }
        .text-right { text-align: right; }
        .note { font-size: 6.5px; color: #92400e; font-weight: normal; }
    </style>
</head>

<body>
    @php
        $startLabel = $startDate ? \Carbon\Carbon::parse($startDate)->format('d-m-Y') : '-';
        $endLabel = $endDate ? \Carbon\Carbon::parse($endDate)->format('d-m-Y') : '-';
        $statusLabel = match ($fileStatus) {
            'has_file' => 'Ada File',
            'no_file' => 'Belum Upload',
            default => 'Semua Status',
        };
    @endphp

    <h1>LAPORAN PAJAK VENDOR — FAKTUR PAJAK</h1>
    <div class="info">
        <strong>Vendor:</strong> {{ $vendorName ?? 'Semua' }} |
        <strong>Status Dokumen:</strong> {{ $statusLabel }} |
        <strong>Periode Nota:</strong> {{ $startLabel }} s/d {{ $endLabel }}
    </div>

    <table class="kpi-table">
        <tr>
            <td>
                <div class="kpi-label">Total No Faktur Pajak</div>
                <div class="kpi-val">{{ number_format($stats['group_count'], 0, ',', '.') }} Grup ({{ number_format($stats['item_count'], 0, ',', '.') }} Nota)</div>
            </td>
            <td>
                <div class="kpi-label">Total DPP</div>
                <div class="kpi-val">Rp {{ number_format($stats['total_dpp'], 0, ',', '.') }}</div>
            </td>
            <td>
                <div class="kpi-label">Total Tonase</div>
                <div class="kpi-val">{{ number_format($stats['total_tonase'], 2, ',', '.') }}</div>
            </td>
            <td>
                <div class="kpi-label">Status Dokumen</div>
                <div class="kpi-val">{{ number_format($stats['with_file_count'], 0, ',', '.') }} Ada File | {{ number_format($stats['without_file_count'], 0, ',', '.') }} Belum Upload</div>
            </td>
        </tr>
    </table>

    <table class="data">
        <thead>
            <tr>
                <th style="width: 4%;">No</th>
                <th style="width: 11%;">No Faktur Pajak</th>
                <th style="width: 9%;">No Nota</th>
                <th style="width: 8%;">Tgl / Periode</th>
                <th style="width: 13%;">Nama Vendor</th>
                <th style="width: 9%;">NPWP</th>
                <th style="width: 7%;">Tgl Pesanan</th>
                <th style="width: 8%;">Muatan</th>
                <th style="width: 5%;">Tonase</th>
                <th style="width: 6%;">OA</th>
                <th style="width: 7%;">DPP</th>
                <th style="width: 6%;">Tgl Bayar</th>
                <th style="width: 7%;">Dokumen</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($groups as $gIndex => $group)
                @php
                    $notes = [];
                    if ($group->is_multi_party) { $notes[] = 'Multi Vendor'; }
                    if ($group->is_multi_file) { $notes[] = 'Multi File'; }
                    if ($group->out_of_filter_count > 0) { $notes[] = '+'.$group->out_of_filter_count.' di luar filter'; }
                @endphp
                <tr class="group-row">
                    <td class="text-center">{{ $gIndex + 1 }}</td>
                    <td class="text-left">
                        {{ $group->number }}
                        @if ($notes !== [])
                            <div class="note">{{ implode(' • ', $notes) }}</div>
                        @endif
                    </td>
                    <td class="text-center">{{ $group->nota_count }} Nota</td>
                    <td class="text-center">{{ $group->nota_date_range }}</td>
                    <td class="text-left">{{ $group->vendor_names }}</td>
                    <td class="text-center">{{ $group->npwps }}</td>
                    <td></td>
                    <td></td>
                    <td class="text-right">{{ number_format((float) $group->total_tonase, 2, ',', '.') }}</td>
                    <td></td>
                    <td class="text-right">Rp {{ number_format((float) $group->total_dpp, 0, ',', '.') }}</td>
                    <td></td>
                    <td class="text-center">{{ $group->has_file ? 'Ada File ('.$group->file_count.')' : 'Belum Upload' }}</td>
                </tr>

                @foreach ($group->items as $dIndex => $item)
                    <tr class="detail-row">
                        <td class="text-center">&nbsp;&nbsp;&rarr; {{ $dIndex + 1 }}</td>
                        <td></td>
                        <td class="text-left">{{ $item['nota_number'] }}</td>
                        <td class="text-center">{{ $item['nota_date'] }}</td>
                        <td class="text-left">{{ $item['vendor_name'] }}</td>
                        <td class="text-center">{{ $item['npwp'] }}</td>
                        <td class="text-center">{{ $item['order_date'] }}</td>
                        <td class="text-left">{{ $item['material_name'] }}</td>
                        <td class="text-right">{{ number_format((float) $item['tonase'], 2, ',', '.') }}</td>
                        <td class="text-right">Rp {{ number_format((float) $item['oa'], 0, ',', '.') }}</td>
                        <td class="text-right">Rp {{ number_format((float) $item['dpp'], 0, ',', '.') }}</td>
                        <td class="text-center">{{ $item['last_payment_date'] }}</td>
                        <td class="text-center">{{ $item['file_url'] ? 'Ada File' : '-' }}</td>
                    </tr>
                @endforeach
            @empty
                <tr>
                    <td colspan="13" class="text-center">Tidak ada data faktur pajak vendor sesuai filter.</td>
                </tr>
            @endforelse
            <tr class="total-row">
                <td colspan="2" class="text-right">GRAND TOTAL ({{ $stats['group_count'] }} Grup)</td>
                <td class="text-center">{{ $stats['item_count'] }} Nota</td>
                <td colspan="5"></td>
                <td class="text-right">{{ number_format($stats['total_tonase'], 2, ',', '.') }}</td>
                <td></td>
                <td class="text-right">Rp {{ number_format($stats['total_dpp'], 0, ',', '.') }}</td>
                <td></td>
                <td class="text-center">{{ $stats['without_file_count'] }} Belum Upload</td>
            </tr>
        </tbody>
    </table>
</body>

</html>
