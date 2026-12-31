<?php

namespace App\Support;

use ZipArchive;

/**
 * Pemeriksa berkas unggahan impor (SKU dan FAQ). Hanya .xlsx dan .csv yang diterima, dan yang dinilai
 * adalah ISI berkasnya, bukan hanya namanya: `shell.php` yang diganti nama menjadi `data.csv` atau
 * `data.xlsx` ditolak di sini.
 *
 * Tiga lapis, semuanya murni (tanpa Laravel) supaya mudah dites:
 *   1. inspectName():    ekstensi akhir harus xlsx/csv, dan tidak ada bagian nama seperti .php/.py/.exe
 *                        (mencegah `a.php.csv`), tanpa karakter kontrol atau NUL.
 *   2. inspectContent(): .xlsx harus benar-benar zip (tanda "PK") berstruktur Excel tanpa entri
 *                        skrip/executable; .csv harus teks (bukan biner, bukan skrip/markup, bukan jenis
 *                        berkas lain yang diganti nama).
 *   3. SpreadsheetReader tetap menolak isi yang bukan tabel SKU/FAQ yang sah (kolom wajib tidak ada).
 *
 * Catatan keamanan: berkas unggahan TIDAK PERNAH disimpan di folder publik dan TIDAK PERNAH dijalankan.
 * Server hanya membaca nilai selnya, lalu berkas sementara dibuang. Pemeriksaan ini lapisan tambahan.
 */
final class UploadGuard
{
    public const ALLOWED_EXTENSIONS = ['xlsx', 'csv'];

    /** Ekstensi yang tidak boleh muncul di bagian mana pun dari nama (mis. `data.php.csv`). */
    private const DANGEROUS_EXTENSIONS = [
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'pht', 'phps', 'phar',
        'py', 'pyc', 'pyw', 'pyo', 'rb', 'pl', 'cgi', 'sh', 'bash', 'zsh', 'bat', 'cmd', 'ps1', 'psm1', 'vbs', 'wsf',
        'exe', 'dll', 'so', 'com', 'scr', 'msi', 'lnk', 'jar', 'war', 'class',
        'js', 'mjs', 'jsx', 'ts', 'html', 'htm', 'xhtml', 'hta', 'svg', 'asp', 'aspx', 'jsp', 'htaccess',
        'xlsm', 'xlsb', 'xltm', 'xls',
    ];

    /** Ekstensi yang tidak boleh ada di antara isi .xlsx (berkas Excel asli tidak memuatnya). */
    private const DANGEROUS_ENTRY_EXTENSIONS = [
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'pht', 'phps', 'phar',
        'py', 'pyc', 'pyw', 'rb', 'pl', 'cgi', 'sh', 'bash', 'zsh', 'bat', 'cmd', 'ps1', 'vbs', 'wsf',
        'exe', 'dll', 'so', 'com', 'scr', 'msi', 'lnk', 'jar', 'js', 'mjs', 'html', 'htm', 'hta', 'asp', 'aspx', 'jsp',
    ];

    /** Tanda awal berkas biner yang sering diganti nama menjadi .csv. */
    private const BINARY_SIGNATURES = [
        "PK\x03\x04" => 'berkas zip/Office (.xlsx, .docx, dan sejenisnya)',
        "PK\x05\x06" => 'berkas zip',
        "\xD0\xCF\x11\xE0" => 'berkas Office lama (.xls/.doc). Simpan ulang sebagai .xlsx atau .csv',
        '%PDF-' => 'berkas PDF',
        "\x89PNG" => 'gambar',
        'GIF87a' => 'gambar',
        'GIF89a' => 'gambar',
        "\xFF\xD8\xFF" => 'gambar',
        "MZ\x90\x00" => 'program Windows',
        "\x7FELF" => 'program Linux',
        "\xCF\xFA\xED\xFE" => 'program',
        "\xCA\xFE\xBA\xBE" => 'program',
        "Rar!\x1A\x07" => 'arsip',
        "7z\xBC\xAF" => 'arsip',
        "\x1F\x8B" => 'arsip',
        'SQLite format 3' => 'basis data',
    ];

    /** Jenis isi (finfo) yang jelas bukan tabel teks. Teks biasa (text/plain, text/csv) lolos. */
    private const ALLOWED_TEXT_MIMES = [
        'application/csv', 'application/x-csv', 'application/vnd.ms-excel', 'application/octet-stream', 'inode/x-empty',
    ];

    private const DENIED_TEXT_MIMES = [
        'text/html', 'text/xml', 'text/x-php', 'text/x-script.php', 'text/x-python', 'text/x-script.python',
        'text/x-shellscript', 'text/x-perl', 'text/x-script.perl', 'text/x-ruby', 'text/x-script.ruby',
        'text/javascript', 'text/x-java', 'text/x-c', 'text/x-c++', 'text/x-msdos-batch',
    ];

    private const HEAD_BYTES = 8192;

    private const MAX_ZIP_ENTRIES = 1000;

    private const MAX_UNPACKED_BYTES = 200 * 1024 * 1024;

    /** Pesan kesalahan (bahasa Indonesia), atau null bila nama dan isi berkas lolos. */
    public static function inspect(string $path, string $originalName): ?string
    {
        $extension = strtolower(pathinfo(str_replace('\\', '/', $originalName), PATHINFO_EXTENSION));

        return self::inspectName($originalName) ?? self::inspectContent($path, $extension);
    }

    public static function inspectName(string $originalName): ?string
    {
        if ($originalName === '' || preg_match('/[\x00-\x1F\x7F]/', $originalName) === 1 || strlen($originalName) > 255) {
            return 'Nama berkas tidak valid.';
        }

        $base = basename(str_replace('\\', '/', $originalName));
        $parts = explode('.', strtolower($base));
        $extension = count($parts) > 1 ? end($parts) : '';

        if (! in_array($extension, self::ALLOWED_EXTENSIONS, true)) {
            return 'Format berkas harus .xlsx atau .csv.';
        }

        // Bagian nama sebelum ekstensi akhir: "data.php.csv" -> "php" berbahaya. Nama biasa seperti
        // "SKU 20.11.2026.csv" lolos karena "11" dan "2026" bukan ekstensi berbahaya.
        foreach (array_slice($parts, 1, -1) as $part) {
            if (in_array($part, self::DANGEROUS_EXTENSIONS, true)) {
                return 'Nama berkas mencurigakan (memuat ".'.$part.'"). Ganti namanya menjadi nama biasa.';
            }
        }

        return null;
    }

    public static function inspectContent(string $path, string $extension): ?string
    {
        return match (strtolower($extension)) {
            'xlsx' => self::inspectXlsx($path),
            'csv' => self::inspectCsv($path),
            default => 'Format berkas harus .xlsx atau .csv.',
        };
    }

    // ----------------------------------------------------------------- xlsx

    private static function inspectXlsx(string $path): ?string
    {
        $invalid = 'Berkas bukan .xlsx yang valid atau rusak.';

        $head = self::head($path, 4);
        if ($head === null || $head !== "PK\x03\x04") {
            return $invalid; // tidak berawalan tanda zip: skrip, teks, atau berkas lain yang diganti nama
        }

        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return $invalid;
        }

        try {
            if ($zip->numFiles > self::MAX_ZIP_ENTRIES) {
                return 'Isi berkas .xlsx tidak wajar (terlalu banyak bagian).';
            }

            $unpacked = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if ($stat === false) {
                    return $invalid;
                }
                $name = str_replace('\\', '/', (string) $stat['name']);

                if (str_starts_with($name, '/') || in_array('..', explode('/', $name), true)) {
                    return 'Berkas .xlsx mengandung jalur yang tidak diizinkan.';
                }
                $entryExtension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                if (in_array($entryExtension, self::DANGEROUS_ENTRY_EXTENSIONS, true)) {
                    return 'Berkas .xlsx mengandung berkas yang tidak diizinkan ("'.basename($name).'").';
                }
                $unpacked += (int) $stat['size'];
                if ($unpacked > self::MAX_UNPACKED_BYTES) {
                    return 'Isi berkas .xlsx terlalu besar untuk dibaca.';
                }
            }
        } finally {
            $zip->close();
        }

        return null;
    }

    // ------------------------------------------------------------------ csv

    private static function inspectCsv(string $path): ?string
    {
        $head = self::head($path, self::HEAD_BYTES);
        if ($head === null) {
            return 'Berkas tidak bisa dibaca.';
        }
        if ($head === '') {
            return null; // kosong: pembaca yang melaporkan "tidak ada baris"
        }

        foreach (self::BINARY_SIGNATURES as $signature => $kind) {
            if (str_starts_with($head, $signature)) {
                return 'Isi berkas ini bukan CSV (terdeteksi '.$kind.' yang diganti nama menjadi .csv).';
            }
        }

        $utf16 = str_starts_with($head, "\xFF\xFE") || str_starts_with($head, "\xFE\xFF");
        $text = ltrim(str_starts_with($head, "\xEF\xBB\xBF") ? substr($head, 3) : $head);

        if (! $utf16) {
            if (str_contains($head, "\0")) {
                return 'Isi berkas ini biner, bukan teks CSV.';
            }
            // Karakter kontrol selain tab/baris baru: ciri biner. Teks wajar nyaris tidak punya.
            $control = preg_match_all('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $head);
            if ($control !== false && $control > max(2, (int) (strlen($head) * 0.02))) {
                return 'Isi berkas ini biner, bukan teks CSV.';
            }
            if (str_starts_with($text, '#!') || str_starts_with($text, '<')) {
                return 'Isi berkas ini skrip atau markup (HTML/XML/PHP), bukan CSV.';
            }
        }

        return self::inspectMime($path);
    }

    private static function inspectMime(string $path): ?string
    {
        if (! function_exists('finfo_open')) {
            return null;
        }
        $finfo = @finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo === false) {
            return null;
        }
        $mime = strtolower((string) @finfo_file($finfo, $path));
        finfo_close($finfo);

        if ($mime === '') {
            return null;
        }
        if (in_array($mime, self::DENIED_TEXT_MIMES, true)) {
            return 'Isi berkas ini terdeteksi sebagai skrip atau markup ('.$mime.'), bukan CSV.';
        }
        if (str_starts_with($mime, 'text/') || in_array($mime, self::ALLOWED_TEXT_MIMES, true)) {
            return null;
        }

        return 'Isi berkas ini bukan teks CSV (terdeteksi '.$mime.').';
    }

    private static function head(string $path, int $bytes): ?string
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return null;
        }
        $data = fread($handle, $bytes);
        fclose($handle);

        return $data === false ? null : $data;
    }
}
