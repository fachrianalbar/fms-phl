<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Nota Pembayaran Supplier {{ $nota->code }}</title>
    <style>
        body { font-family: sans-serif; font-size: 11px; color: #111; }
        h1 { font-size: 16px; margin: 0 0 2px 0; }
        .sub { color: #555; margin-bottom: 10px; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 8px; }
        th, td { border: 1px solid #999; padding: 4px 6px; }
        th { background: #eef2f7; text-align: left; }
        .num { text-align: right; }
        .block-title { font-weight: bold; margin: 12px 0 4px 0; font-size: 12px; }
        .grand { font-weight: bold; font-size: 13px; text-align: right; margin-top: 8px; }
        .sign { margin-top: 36px; }
        .sign table { border: none; }
        .sign td { border: none; width: 33%; text-align: center; padding-top: 48px; }
        .status { display: inline-block; padding: 2px 8px; border: 1px solid #999; }
    </style>
</head>
<body>
    <h1>Nota Pembayaran Supplier</h1>
    <div class="sub">
        PT Putri Hoki Logistik<br>
        No Nota: <strong>{{ $nota->code }}</strong> ·
        Tanggal Buat: {{ $nota->created_at?->format('d-m-Y') }} ·
        Status:
        @if ($nota->status === 'pending') <span class="status">Menunggu Pembayaran</span>
        @elseif ($nota->status === 'paid') <span class="status">Lunas {{ $nota->paidDate ? \Illuminate\Support\Carbon::parse($nota->paidDate)->format('d-m-Y') : '' }}</span>
        @else <span class="status">Dibatalkan</span> @endif
    </div>

    <table>
        <tr>
            <th style="width: 25%;">Supplier</th>
            <td>{{ $nota->supplier?->name ?? $nota->supplierCode }}</td>
            <th style="width: 25%;">Tujuan Bayar</th>
            <td>
                @if ($nota->supplier?->bank_account_number)
                    {{ $nota->supplier->bank_name }} {{ $nota->supplier->bank_account_number }} a.n. {{ $nota->supplier->bank_account_name }}
                @else
                    - belum diisi di Data Supplier -
                @endif
            </td>
        </tr>
        @if ($nota->description)
            <tr><th>Keterangan</th><td colspan="3">{{ $nota->description }}</td></tr>
        @endif
    </table>

    @foreach ($blocks as $block)
        <div class="block-title">{{ $block['label'] }}</div>
        <table>
            <thead>
                <tr>
                    <th style="width: 28%;">No PO</th>
                    <th style="width: 16%;">Tgl Pembelian</th>
                    <th style="width: 16%;">Tgl Pemakaian</th>
                    <th style="width: 20%;">Plat Mobil</th>
                    <th class="num">Nominal</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($block['rows'] as $row)
                    <tr>
                        <td>{{ ($row['showPurchase'] ?? true) ? $row['purchaseCode'] : '' }}</td>
                        <td>{{ ($row['showPurchase'] ?? true) ? $row['dateLabel'] : '' }}</td>
                        <td>{{ $row['usageDateLabel'] ?? '-' }}</td>
                        <td>{{ $row['plate'] }}</td>
                        <td class="num">{{ number_format($row['amount'], 0, ',', '.') }}</td>
                    </tr>
                @endforeach
                <tr>
                    <td colspan="4" class="num"><strong>Total {{ $block['label'] }}</strong></td>
                    <td class="num"><strong>{{ number_format($block['total'], 0, ',', '.') }}</strong></td>
                </tr>
            </tbody>
        </table>
    @endforeach

    @if (($externalVendorCount ?? 0) > 0)
        <div class="grand" style="font-size: 12px;">Total Vendor Luar ({{ $externalVendorCount }} vendor): Rp {{ number_format($externalTotal, 0, ',', '.') }}</div>
    @endif
    <div class="grand">Grand Total: Rp {{ number_format($grandTotal, 0, ',', '.') }}</div>

    <div class="sign">
        <table>
            <tr>
                <td>Dibuat oleh,<br><br><br>( .................... )</td>
                <td>Diajukan ke Kasir,<br><br><br>( .................... )</td>
                <td>Dibayar oleh Kasir,<br><br><br>( .................... )</td>
            </tr>
        </table>
    </div>
</body>
</html>
