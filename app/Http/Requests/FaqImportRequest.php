<?php

namespace App\Http\Requests;

/**
 * Pratinjau impor FAQ: hanya berkasnya (aturan sama dengan impor SKU: .xlsx/.csv, ukuran maksimal).
 * Izin (write_faq) dicek oleh middleware EnsurePermission di rute.
 */
class FaqImportRequest extends ImportSkuRequest {}
