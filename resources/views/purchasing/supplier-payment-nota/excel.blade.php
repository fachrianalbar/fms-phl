<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Nota Pembayaran Supplier</title>
</head>
<body>
    <table>
        <tr><td colspan="6"><strong>Nota Pembayaran Supplier</strong></td></tr>
        <tr><td>No Nota</td><td colspan="5">{{ $nota->code }}</td></tr>
        <tr><td>Tanggal Buat</td><td colspan="5">{{ $nota->created_at?->format('d-m-Y') }}</td></tr>
        <tr><td colspan="6"><strong>Tujuan Bayar (Supplier)</strong></td></tr>
        <tr><td>Supplier</td><td colspan="5">{{ $nota->supplier?->name ?? $nota->supplierCode }}</td></tr>
        <tr>
            <td>Bank Tujuan</td>
            <td colspan="5">{{ $nota->supplier?->bank_name ?: '- belum diisi di Data Supplier -' }}</td>
        </tr>
        <tr>
            <td>No Rekening Tujuan</td>
            <td colspan="5" style="mso-number-format:'\@'">{{ $nota->supplier?->bank_account_number ?: '- belum diisi di Data Supplier -' }}</td>
        </tr>
        <tr>
            <td>Atas Nama</td>
            <td colspan="5">{{ $nota->supplier?->bank_account_name ?: '- belum diisi di Data Supplier -' }}</td>
        </tr>
        <tr>
            <td>Status</td>
            <td colspan="5">
                @if ($nota->status === 'pending') Menunggu Pembayaran
                @elseif ($nota->status === 'paid') Lunas
                @else Dibatalkan @endif
            </td>
        </tr>
        @if ($nota->description)
            <tr><td>Keterangan</td><td colspan="5">{{ $nota->description }}</td></tr>
        @endif
        <tr><td colspan="6"></td></tr>
        <tr>
            <th>Perusahaan</th>
            <th>No PO</th>
            <th>Tgl Pembelian</th>
            <th>Tgl Pemakaian</th>
            <th>Plat Mobil</th>
            <th>Nominal</th>
        </tr>
        @foreach ($blocks as $block)
            @foreach ($block['rows'] as $row)
                <tr>
                    <td>{{ $loop->first ? $block['label'] : '' }}</td>
                    <td>{{ ($row['showPurchase'] ?? true) ? $row['purchaseCode'] : '' }}</td>
                    <td>{{ ($row['showPurchase'] ?? true) ? $row['dateLabel'] : '' }}</td>
                    <td>{{ $row['usageDateLabel'] ?? '-' }}</td>
                    <td>{{ $row['plate'] }}</td>
                    <td>{{ $row['amount'] }}</td>
                </tr>
            @endforeach
            <tr>
                <td colspan="5"><strong>Total {{ $block['label'] }}</strong></td>
                <td><strong>{{ $block['total'] }}</strong></td>
            </tr>
        @endforeach
        @if (($externalVendorCount ?? 0) > 0)
            <tr>
                <td colspan="5"><strong>Total Vendor Luar ({{ $externalVendorCount }} vendor)</strong></td>
                <td><strong>{{ $externalTotal }}</strong></td>
            </tr>
        @endif
        <tr>
            <td colspan="5"><strong>Grand Total</strong></td>
            <td><strong>{{ $grandTotal }}</strong></td>
        </tr>
        @if ($nota->payments->isNotEmpty())
            <tr><td colspan="6"></td></tr>
            <tr><td colspan="6"><strong>Pembayaran per Perusahaan</strong></td></tr>
            <tr>
                <th>Perusahaan</th>
                <th>Tanggal Bayar</th>
                <th colspan="2">Sumber Dana</th>
                <th>Kode Pembayaran</th>
                <th>Nominal</th>
            </tr>
            @foreach ($nota->payments as $payment)
                <tr>
                    <td>{{ $payment->groupLabel }}</td>
                    <td>{{ $payment->paidDate?->format('d-m-Y') }}</td>
                    <td colspan="2">{{ $payment->userBank ? (($payment->userBank->bank->name ?? 'Bank') . ' ' . $payment->userBank->accountNumber . ' a.n. ' . $payment->userBank->accountName) : '-' }}</td>
                    <td>{{ $payment->batchCode }}</td>
                    <td>{{ $payment->amount }}</td>
                </tr>
            @endforeach
        @endif
    </table>
</body>
</html>
