<?php

namespace App\Support;

/**
 * Logika murni impor SKU (tanpa database): membersihkan nilai, mengenali judul kolom, dan menentukan
 * status tiap baris terhadap produk yang sudah ada. Aturan SKU dan nama SAMA dengan form SKU
 * (ProductRequest) dan dicerminkan di frontend (src/lib/skuImport.js) untuk mode contoh.
 */
final class SkuImportAnalyzer
{
    public const SKU_PATTERN = '/^[A-Z0-9][A-Z0-9._\-\/]*$/';

    public const SKU_MAX = 50;

    public const NAME_MAX = 300;

    /** Judul kolom yang dikenali (huruf kecil, tanpa spasi/tanda baca). */
    private const SKU_HEADERS = ['sku', 'kode', 'kodesku', 'kodebarang', 'kodeproduk', 'kodeitem'];

    private const NAME_HEADERS = ['name', 'nama', 'namabarang', 'namaproduk', 'namaitem', 'productname', 'itemname'];

    /** Judul kolom dicari di sekian baris pertama (mengizinkan judul laporan di atas tabel). */
    private const HEADER_SEARCH_ROWS = 20;

    /**
     * Nilai sel dirapikan: karakter lebar-nol dibuang; spasi, tab, baris baru, dan spasi khusus (mis. NBSP)
     * menjadi satu spasi biasa; spasi tepi dibuang.
     */
    public static function cleanText(string $value): string
    {
        $value = preg_replace('/[\x{200B}-\x{200D}\x{2060}\x{FEFF}]/u', '', $value) ?? $value;
        $value = preg_replace('/[\p{Z}\s]+/u', ' ', $value) ?? $value;

        return trim($value);
    }

    public static function cleanSku(string $value): string
    {
        return strtoupper(self::cleanText($value));
    }

    /**
     * Kunci kemiripan SKU: pemisah dibuang dan nol di depan angka (setelah huruf) dihapus,
     * jadi BRD-001, BRD-0001, dan BRD1 dianggap mirip.
     */
    public static function similarKey(string $sku): string
    {
        $key = preg_replace('/[^A-Z0-9]/', '', strtoupper($sku)) ?? '';

        return preg_replace('/(?<=[A-Z])0+(?=[0-9])/', '', $key) ?? $key;
    }

    /**
     * Mencari baris judul dan kolom SKU/nama.
     *
     * @param  array<int, array<int, string>>  $rows  baris (keyed nomor baris) dari SpreadsheetReader
     * @return array{header: int, sku: int, name: int}
     *
     * @throws SpreadsheetException
     */
    public static function detectColumns(array $rows): array
    {
        $checked = 0;
        foreach ($rows as $number => $cells) {
            if (++$checked > self::HEADER_SEARCH_ROWS) {
                break;
            }

            $sku = $name = null;
            foreach ($cells as $col => $text) {
                $key = preg_replace('/[^a-z0-9]/', '', mb_strtolower(self::cleanText($text))) ?? '';
                if ($sku === null && in_array($key, self::SKU_HEADERS, true)) {
                    $sku = $col;
                } elseif ($name === null && in_array($key, self::NAME_HEADERS, true)) {
                    $name = $col;
                }
            }

            if ($sku !== null && $name !== null) {
                return ['header' => (int) $number, 'sku' => $sku, 'name' => $name];
            }
        }

        $first = $rows === [] ? [] : array_map(self::cleanText(...), reset($rows));
        $seen = $first === [] ? '' : ' Judul yang terbaca di baris pertama: '.implode(', ', array_map(fn ($h) => '"'.mb_strimwidth($h, 0, 30, '…').'"', array_slice($first, 0, 6))).'.';

        throw new SpreadsheetException('Kolom SKU dan Nama Produk tidak ditemukan.'.$seen.' Beri judul kolom "SKU" dan "Nama Produk".');
    }

    /**
     * Baris data (di bawah judul) sebagai daftar rekaman. Baris yang SKU dan namanya sama-sama kosong dilewati.
     *
     * @param  array<int, array<int, string>>  $rows
     * @param  array{header: int, sku: int, name: int}  $columns
     * @return list<array{line: int, sku: string, name: string}>
     */
    public static function extractRecords(array $rows, array $columns): array
    {
        $records = [];
        foreach ($rows as $number => $cells) {
            if ($number <= $columns['header']) {
                continue;
            }
            $sku = self::cleanSku($cells[$columns['sku']] ?? '');
            $name = self::cleanText($cells[$columns['name']] ?? '');
            if ($sku === '' && $name === '') {
                continue;
            }
            $records[] = ['line' => (int) $number, 'sku' => $sku, 'name' => $name];
        }

        return $records;
    }

    /**
     * Menentukan status tiap baris.
     *
     * @param  list<array{line: int, sku: string, name: string}>  $records
     * @param  array<string, array{id: int, name: string}>  $existing  produk yang sudah ada, kunci = SKU huruf besar
     * @return list<array{line: int, sku: string, name: string, status: string, selected: bool, existing_id: int|null, existing_name: string|null, message: string|null, warning: string|null}>
     */
    public static function analyze(array $records, array $existing): array
    {
        // 1) Kemunculan tiap SKU di berkas (untuk mendeteksi duplikat).
        $occurrences = [];
        foreach ($records as $record) {
            if ($record['sku'] !== '') {
                $occurrences[$record['sku']][] = $record;
            }
        }

        // 2) Indeks kemiripan: SKU dan nama dari database ditambah dari berkas (hanya baris yang formatnya sah).
        $skuIndex = [];
        $nameIndex = [];
        foreach ($existing as $sku => $product) {
            $skuIndex[self::similarKey((string) $sku)][(string) $sku] = true;
            $nameIndex[mb_strtolower(self::cleanText($product['name']))][(string) $sku] = true;
        }
        foreach ($records as $record) {
            if (self::formatProblem($record['sku'], $record['name']) === null) {
                $skuIndex[self::similarKey($record['sku'])][$record['sku']] = true;
                $nameIndex[mb_strtolower($record['name'])][$record['sku']] = true;
            }
        }

        // 3) Status per baris.
        $results = [];
        $firstLine = []; // sku => baris pertama yang memuatnya, untuk pesan duplikat
        foreach ($records as $record) {
            ['line' => $line, 'sku' => $sku, 'name' => $name] = $record;

            $base = [
                'line' => $line,
                'sku' => mb_substr($sku, 0, 255),
                'name' => mb_substr($name, 0, 500),
                'selected' => false,
                'existing_id' => null,
                'existing_name' => null,
                'message' => null,
                'warning' => null,
            ];

            $problem = self::formatProblem($sku, $name);
            if ($problem === null && count($occurrences[$sku]) > 1) {
                $problem = self::duplicateProblem($occurrences[$sku], $name);
            }
            if ($problem !== null) {
                $results[] = ['status' => 'problem', 'message' => $problem] + $base;

                continue;
            }

            if (count($occurrences[$sku]) > 1 && isset($firstLine[$sku])) {
                // Duplikat persis dari baris sebelumnya: tidak perlu diproses lagi.
                $results[] = ['status' => 'same', 'message' => 'Duplikat dalam berkas (sama dengan baris '.$firstLine[$sku].'), dilewati.'] + $base;

                continue;
            }
            $firstLine[$sku] = $line;

            $found = $existing[$sku] ?? null;
            if ($found === null) {
                $results[] = [
                    'status' => 'new',
                    'selected' => true,
                    'warning' => self::warning($sku, $name, $skuIndex, $nameIndex),
                ] + $base;
            } elseif (self::cleanText($found['name']) === $name) {
                $results[] = ['status' => 'same', 'existing_id' => $found['id']] + $base;
            } else {
                $results[] = [
                    'status' => 'changed',
                    'existing_id' => $found['id'],
                    'existing_name' => mb_substr(self::cleanText($found['name']), 0, 500),
                    'message' => 'Nama berbeda dari yang tersimpan.',
                ] + $base;
            }
        }

        return $results;
    }

    /** Pelanggaran aturan SKU/nama (sama dengan ProductRequest), atau null bila sah. */
    private static function formatProblem(string $sku, string $name): ?string
    {
        if ($sku === '') {
            return 'SKU kosong.';
        }
        if ($name === '') {
            return 'Nama produk kosong.';
        }
        if (mb_strlen($sku) > self::SKU_MAX) {
            return 'SKU lebih dari '.self::SKU_MAX.' karakter.';
        }
        if (! preg_match(self::SKU_PATTERN, $sku)) {
            return 'SKU hanya boleh huruf, angka, titik, garis bawah, strip, dan garis miring.';
        }
        if (mb_strlen($name) > self::NAME_MAX) {
            return 'Nama produk lebih dari '.self::NAME_MAX.' karakter.';
        }

        return null;
    }

    /**
     * SKU yang sama muncul lebih dari sekali: bermasalah bila ada nama yang berbeda (tidak bisa
     * dipilih mana yang benar). Duplikat dengan nama persis sama bukan masalah (null).
     *
     * @param  list<array{line: int, sku: string, name: string}>  $group
     */
    private static function duplicateProblem(array $group, string $name): ?string
    {
        $names = array_unique(array_column($group, 'name'));
        if (count($names) === 1) {
            return null;
        }

        $lines = array_column($group, 'line');
        $shown = array_slice($lines, 0, 5);

        return 'SKU muncul di baris '.implode(', ', $shown).(count($lines) > 5 ? ', …' : '').' dengan nama berbeda.';
    }

    /**
     * Peringatan (bukan penolakan) untuk SKU baru: mirip SKU lain, atau namanya sama dengan produk lain.
     *
     * @param  array<string, array<string, true>>  $skuIndex
     * @param  array<string, array<string, true>>  $nameIndex
     */
    private static function warning(string $sku, string $name, array $skuIndex, array $nameIndex): ?string
    {
        $notes = [];

        $similar = array_values(array_filter(
            array_keys($skuIndex[self::similarKey($sku)] ?? []),
            fn ($other) => (string) $other !== $sku,
        ));
        if ($similar !== []) {
            $notes[] = 'Mirip dengan SKU '.implode(', ', array_slice($similar, 0, 2));
        }

        $sameName = array_values(array_filter(
            array_keys($nameIndex[mb_strtolower($name)] ?? []),
            fn ($other) => (string) $other !== $sku,
        ));
        if ($sameName !== []) {
            $notes[] = 'Nama sama dengan SKU '.implode(', ', array_slice($sameName, 0, 2));
        }

        return $notes === [] ? null : mb_strimwidth(implode('; ', $notes), 0, 250, '…');
    }
}
