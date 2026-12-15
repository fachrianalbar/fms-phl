<div class="modal fade" id="factoryFakturModal" tabindex="-1" aria-labelledby="factoryFakturModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow" style="border-radius: 14px; overflow: hidden;">
            <div class="modal-header border-bottom py-3">
                <div>
                    <h5 class="modal-title fw-bold mb-0 d-flex align-items-center gap-2" id="factoryFakturModalLabel">
                        <i class="mdi mdi-file-document-outline text-primary fs-20"></i>
                        Input Faktur Pajak
                    </h5>
                    <small class="text-muted" id="factoryFakturModalSubtitle">-</small>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>

            <form id="factoryFakturForm">
                @csrf
                <input type="hidden" id="factoryFakturInvoiceId" value="">

                <div class="modal-body p-4">
                    <div id="factoryFakturAlert" class="alert alert-danger d-none py-2 px-3 small mb-3"></div>

                    <label class="form-label fw-semibold small" for="faktur_tax_invoice_number">No Faktur Pajak</label>
                    <input type="text" class="form-control" id="faktur_tax_invoice_number" name="tax_invoice_number"
                        maxlength="100" placeholder="Masukkan nomor faktur pajak">
                    <div class="form-text">Nomor faktur pajak (PPN) untuk invoice ini. Bukti potong PPh diinput lewat tombol Bukti Potong.</div>

                    <label class="form-label fw-semibold small mt-3" for="factoryFakturFile">Upload PDF Bukti Faktur Pajak</label>
                    <input type="file" class="form-control" id="factoryFakturFile" name="file" accept=".pdf,.jpg,.jpeg,.png">
                    <div class="form-text" id="factoryFakturFileCurrent"></div>
                </div>

                <div class="modal-footer border-top py-3">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-primary d-inline-flex align-items-center gap-1" id="btnSaveFactoryFaktur">
                        <i class="mdi mdi-content-save-outline"></i> Simpan Faktur Pajak
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
