<div class="modal fade" id="factoryTaxModal" tabindex="-1" aria-labelledby="factoryTaxModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content border-0 shadow" style="border-radius: 14px; overflow: hidden;">
            <div class="modal-header border-bottom py-3">
                <div>
                    <h5 class="modal-title fw-bold mb-0 d-flex align-items-center gap-2" id="factoryTaxModalLabel">
                        <i class="mdi mdi-file-document-edit-outline text-primary fs-20"></i>
                        Input Bukti Potong PPh
                    </h5>
                    <small class="text-muted" id="factoryTaxModalSubtitle">-</small>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>

            <form id="factoryTaxForm" enctype="multipart/form-data">
                @csrf
                <input type="hidden" id="factoryTaxInvoiceId" value="">

                <div class="modal-body p-4">
                    <div id="factoryTaxAlert" class="alert alert-danger d-none py-2 px-3 small mb-3"></div>

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label fw-semibold small" for="withholding_tax_number">No Bukti Potong</label>
                            <input type="text" class="form-control" id="withholding_tax_number" name="withholding_tax_number"
                                maxlength="100" placeholder="Masukkan nomor bukti potong" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold small" for="withholding_tax_date">Tgl Bukti Potong</label>
                            <input type="text" class="form-control" id="withholding_tax_date"
                                name="withholding_tax_date" placeholder="YYYY-MM-DD" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold small" for="tax_invoice_number">No Faktur Pajak (invoice ini)</label>
                            <input type="text" class="form-control" id="tax_invoice_number" name="tax_invoice_number"
                                maxlength="100" placeholder="Masukkan nomor faktur pajak">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold small" for="factoryTaxFile">Upload PDF Bukti Potong</label>
                            <input type="file" class="form-control" id="factoryTaxFile" name="file" accept=".pdf,.jpg,.jpeg,.png">
                            <div class="form-text" id="factoryTaxCurrentFile"></div>
                        </div>
                    </div>

                    <div class="mt-4">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <label class="form-label fw-semibold small mb-0">Invoice yang tercakup bukti potong ini</label>
                            <span class="small text-muted">Total PPh: <strong id="factoryTaxTotal">Rp 0</strong></span>
                        </div>
                        <div class="table-responsive border rounded" style="max-height: 300px; overflow-y: auto;">
                            <table class="table table-sm align-middle mb-0">
                                <thead class="table-light" style="position: sticky; top: 0;">
                                    <tr>
                                        <th style="width: 36px;"></th>
                                        <th>Invoice</th>
                                        <th>Tanggal</th>
                                        <th class="text-end">DPP</th>
                                        <th style="width: 170px;">Nominal PPh</th>
                                    </tr>
                                </thead>
                                <tbody id="factoryTaxInvoiceList">
                                    <tr><td colspan="5" class="text-center text-muted py-3">Memuat invoice...</td></tr>
                                </tbody>
                            </table>
                        </div>
                        <div class="form-text">Centang beberapa invoice bila satu bukti potong mencakup banyak invoice. Nominal terisi otomatis dari PPh invoice dan bisa diubah.</div>
                    </div>
                </div>

                <div class="modal-footer border-top py-3">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-primary d-inline-flex align-items-center gap-1" id="btnSaveFactoryTax">
                        <i class="mdi mdi-content-save-outline"></i> Simpan Bukti Potong
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
