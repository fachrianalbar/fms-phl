# Step 01: Buka Pilihan Bank di Modal Generate Nota Vendor

- **Plan Utama:** [vendor-nota-bank-selection-and-auto-payment-bank.md](../vendor-nota-bank-selection-and-auto-payment-bank.md)
- **Prasyarat:** Tidak ada
- **Status:** `done`

## Tujuan Langkah

Mengembalikan dropdown **Akun Bank Pembayaran** (`#notaUserBankCode`) pada modal **Generate Nota Pembayaran** di halaman `/vendor/order/waiting` agar aktif dan bebas dipilih oleh user untuk menentukan rekening tujuan transfer ke vendor, serta memperjelas helper text pada modal agar tidak rancu dengan rekening sumber dana.

## Daftar File yang Disentuh

- `[MODIFY]` `resources/views/vendor/order/waiting.blade.php`
- `[MODIFY]` `resources/views/vendor/invoice/partials/modals.blade.php`

## Action Checklist & Detail Perubahan

- [ ] **1. Hapus auto-select & kunci `disabled` pada `#notaUserBankCode` di `resources/views/vendor/order/waiting.blade.php`**
  - Pada handler klik `#generateNotaBtn` (sekitar baris 815–837), ganti blok auto-select + `prop('disabled', true)` menjadi reset bersih yang memastikan dropdown selalu aktif:
    ```javascript
    // Reset pilihan rekening tujuan pembayaran nota dan pastikan dapat dipilih bebas.
    $('#notaUserBankCode').prop('disabled', false).val('').trigger('change');
    ```
  - Pada fungsi `loadBankData()` (sekitar baris 430–435), sederhanakan penambahan `<option>` (atribut `option.dataset.accountName` tidak diperlukan lagi di modal Generate Nota):
    ```javascript
    response.forEach(function (bank) {
        const bankLabel = (bank.bank_name || 'Unknown Bank') + ' - ' + (bank.account_number || '-') + ' (' + (bank.account_name || '-') + ')';
        bankSelect.append(new Option(bankLabel, bank.code || ''));
    });
    ```
  - Pada handler submit `#generate-nota-form` (sekitar baris 1038–1048), hapus workaround buka-kunci sementara sebelum membentuk `FormData`:
    ```javascript
    $.ajax({
        url: $('#generate-nota-form').attr('action'),
        type: 'POST',
        data: new FormData($('#generate-nota-form')[0]),
        processData: false,
        contentType: false,
        dataType: 'json',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        ...
    ```

- [ ] **2. Perjelas teks bantu di `resources/views/vendor/invoice/partials/modals.blade.php`**
  - Pada section **Akun Bank Pembayaran** dalam `#nota-modal` (sekitar baris 888–889), ubah teks bantu dari:
    ```html
    <small class="form-text text-muted"><i class="mdi mdi-information-outline me-1"></i>Pilih
        rekening perusahaan yang dituju untuk pembayaran nota ini</small>
    ```
    menjadi:
    ```html
    <small class="form-text text-muted"><i class="mdi mdi-information-outline me-1"></i>Pilih
        rekening tujuan pembayaran yang akan dicetak pada nota ini</small>
    ```

## Kriteria Selesai & Verifikasi Langkah

- Tidak ada lagi `notaBankMap` maupun penguncian `notaBankSelect.prop('disabled', true)` di `resources/views/vendor/order/waiting.blade.php`.
- Jalankan cek Blade compile:
  ```bash
  php artisan view:clear && php artisan view:cache
  ```
- Pastikan view `vendor.order.waiting` dan `vendor.invoice.partials.modals` ter-compile tanpa error.
