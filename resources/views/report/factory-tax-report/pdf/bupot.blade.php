<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <title>Laporan Pajak Pabrik — Bukti Potong</title>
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

    <h1>LAPORAN PAJAK PABRIK — BUKTI POTONG</h1>
    <div class="info">
        <strong>Pabrik:</strong> {{ $customerName ?? 'Semua' }} |
        <strong>Status Dokumen:</strong> {{ $statusLabel }} |
        <strong>Periode Bukti Potong:</strong> {{ $startLabel }} s/d {{ $endLabel }}
    </div>

    <table class="kpi-table">
        <tr>
            <td>
                <div class="kpi-label">Total No Bukti Potong</div>
                <div class="kpi-val">{{ number_format($stats['group_count'], 0, ',', '.') }} Grup ({{ number_format($stats['item_count'], 0, ',', '.') }} Invoice)</div>
            </td>
            <td>
                <div class="kpi-label">Total DPP</div>
                <div class="kpi-val">Rp {{ number_format($stats['total_dpp'], 0, ',', '.') }}</div>
            </td>
            <td>
                <div class="kpi-label">Total PPh Dipotong</div>
                <div class="kpi-val">Rp {{ number_format($stats['total_pph'], 0, ',', '.') }}</div>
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
                <th style="width: 11%;">No Bukti Potong</th>
                <th style="width: 7%;">Tgl Bupot</th>
                <th style="width: 10%;">No Invoice</th>
                <th style="width: 7%;">Tgl Invoice</th>
                <th style="width: 13%;">Nama Pabrik</th>
                <th style="width: 9%;">NPWP</th>
                <th style="width: 10%;">No Faktur Pajak</th>
                <th style="width: 5%;">Tonase</th>
                <th style="width: 8%;">DPP</th>
                <th style="width: 8%;">Nominal PPh</th>
                <th style="width: 8%;">Dokumen</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($groups as $gIndex => $group)
                @php
                    $notes = [];
                    if ($group->is_multi_party) { $notes[] = 'Multi Pabrik'; }
                    if ($group->is_multi_file) { $notes[] = 'Multi File'; }
                    if ($group->has_legacy) { $notes[] = 'Legacy'; }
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
                    <td class="text-center">{{ $group->withholding_tax_date }}</td>
                    <td class="text-center">{{ $group->invoice_count }} Invoice</td>
                    <td></td>
                    <td class="text-left">{{ $group->customer_names }}</td>
                    <td class="text-center">{{ $group->npwps }}</td>
                    <td></td>
                    <td class="text-right">{{ number_format((float) $group->total_tonase, 2, ',', '.') }}</td>
                    <td class="text-right">Rp {{ number_format((float) $group->total_dpp, 0, ',', '.') }}</td>
                    <td class="text-right">Rp {{ number_format((float) $group->total_pph, 0, ',', '.') }}</td>
                    <td class="text-center">{{ $group->has_file ? 'Ada File ('.$group->file_count.')' : 'Belum Upload' }}</td>
                </tr>

                @foreach ($group->items as $dIndex => $item)
                    <tr class="detail-row">
                        <td class="text-center">&nbsp;&nbsp;&rarr; {{ $dIndex + 1 }}</td>
                        <td></td>
                        <td class="text-center">{{ $item['withholding_tax_date'] }}</td>
                        <td class="text-left">{{ $item['invoice_number'] }}{{ $item['source'] === 'legacy' ? ' (Legacy)' : '' }}</td>
                        <td class="text-center">{{ $item['invoice_date'] }}</td>
                        <td class="text-left">{{ $item['customer_name'] }}</td>
                        <td class="text-center">{{ $item['npwp'] }}</td>
                        <td class="text-left">{{ $item['tax_invoice_number'] }}</td>
                        <td class="text-right">{{ number_format((float) $item['tonase'], 2, ',', '.') }}</td>
                        <td class="text-right">Rp {{ number_format((float) $item['dpp'], 0, ',', '.') }}</td>
                        <td class="text-right">
                            @if ($item['pph_from_header'])
                                <em>Ikut total bupot</em>
                            @else
                                Rp {{ number_format((float) ($item['pph_amount'] ?? 0), 0, ',', '.') }}
                            @endif
                        </td>
                        <td class="text-center">{{ $item['file_url'] ? 'Ada File' : 'Belum Upload' }}</td>
                    </tr>
                @endforeach
            @empty
                <tr>
                    <td colspan="12" class="text-center">Tidak ada data bukti potong pabrik sesuai filter.</td>
                </tr>
            @endforelse
            <tr class="total-row">
                <td colspan="3" class="text-right">GRAND TOTAL ({{ $stats['group_count'] }} Grup)</td>
                <td class="text-center">{{ $stats['item_count'] }} Invoice</td>
                <td colspan="4"></td>
                <td class="text-right">{{ number_format($stats['total_tonase'], 2, ',', '.') }}</td>
                <td class="text-right">Rp {{ number_format($stats['total_dpp'], 0, ',', '.') }}</td>
                <td class="text-right">Rp {{ number_format($stats['total_pph'], 0, ',', '.') }}</td>
                <td class="text-center">{{ $stats['without_file_count'] }} Belum Upload</td>
            </tr>
        </tbody>
    </table>
</body>

</html>
