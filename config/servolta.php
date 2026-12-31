<?php

return [
    // Masa berlaku token login (jam), dihitung sejak masuk dan TIDAK diperpanjang oleh pemakaian.
    // Setelah itu API membalas 401 dan pengguna harus masuk lagi. Bawaan 10 jam (satu hari kerja).
    'token_hours' => (int) env('AUTH_TOKEN_HOURS', 10),

    // Akun dikunci sementara setelah sekian kali salah sandi beruntun.
    'lockout_attempts' => (int) env('LOCKOUT_ATTEMPTS', 10),
    'lockout_minutes' => (int) env('LOCKOUT_MINUTES', 15),

    // Tolak sandi yang pernah bocor. Butuh koneksi internet dari server; aktifkan di produksi.
    'check_breached_passwords' => (bool) env('PASSWORD_CHECK_BREACHED', false),

    // Impor SKU dari Excel/CSV.
    'import_max_rows' => (int) env('IMPORT_MAX_ROWS', 5000), // baris data per berkas
    'import_max_kb' => (int) env('IMPORT_MAX_KB', 5120), // ukuran berkas
    'import_preview_hours' => (int) env('IMPORT_PREVIEW_HOURS', 24), // pratinjau yang lebih lama harus diunggah ulang
];
