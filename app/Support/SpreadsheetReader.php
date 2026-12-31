<?php

namespace App\Support;

use DOMDocument;
use DOMElement;
use SimpleXMLElement;
use XMLReader;
use ZipArchive;

/**
 * Pembaca ringan untuk .xlsx dan .csv. Hanya mengambil NILAI sel dari sheet pertama yang tampil;
 * rumus, gaya, makro, dan sheet lain diabaikan. Tidak bergantung pada Laravel.
 *
 * Hasil: baris keyed nomor baris spreadsheet (mulai 1), tiap baris berupa [indeks kolom => teks]
 * (kolom dimulai 0, sel kosong tidak disertakan).
 *
 * @phpstan-type Rows array<int, array<int, string>>
 */
final class SpreadsheetReader
{
    /** Batas ukuran satu bagian XML setelah dibuka dari zip (melindungi dari "zip bomb"). */
    private const MAX_PART_BYTES = 10 * 1024 * 1024;

    private const REL_NS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /**
     * @param  int  $maxRows  batas baris yang tidak kosong; lebih dari itu ditolak
     * @return array<int, array<int, string>>
     */
    public static function read(string $path, string $extension, int $maxRows = 5050): array
    {
        $extension = strtolower($extension);
        if (! in_array($extension, ['xlsx', 'csv', 'txt'], true)) {
            throw new SpreadsheetException('Format berkas tidak didukung. Gunakan .xlsx atau .csv.');
        }

        // Lapis kedua setelah validasi unggahan: isi berkas harus sesuai jenisnya (bukan skrip/biner yang
        // diganti nama), apa pun jalur yang memanggil pembaca ini.
        $problem = UploadGuard::inspectContent($path, $extension === 'xlsx' ? 'xlsx' : 'csv');
        if ($problem !== null) {
            throw new SpreadsheetException($problem);
        }

        return $extension === 'xlsx' ? self::readXlsx($path, $maxRows) : self::readCsv($path, $maxRows);
    }

    // ------------------------------------------------------------------ xlsx

    /**
     * @return array<int, array<int, string>>
     */
    private static function readXlsx(string $path, int $maxRows): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new SpreadsheetException('Berkas bukan .xlsx yang valid atau rusak.');
        }

        try {
            if ($zip->locateName('[Content_Types].xml') === false || $zip->locateName('xl/workbook.xml') === false) {
                throw new SpreadsheetException('Berkas bukan .xlsx yang valid atau rusak.');
            }
            if ($zip->locateName('xl/vbaProject.bin') !== false) {
                throw new SpreadsheetException('Berkas berisi makro dan tidak diterima. Simpan sebagai .xlsx biasa.');
            }

            $sheetPath = self::firstSheetPath($zip);
            $strings = $zip->locateName('xl/sharedStrings.xml') !== false
                ? self::sharedStrings(self::part($zip, 'xl/sharedStrings.xml'))
                : [];

            return self::sheetRows(self::part($zip, $sheetPath), $strings, $maxRows);
        } finally {
            $zip->close();
        }
    }

    /** Isi satu bagian zip sebagai teks XML; menolak yang terlalu besar atau memakai DOCTYPE/ENTITY. */
    private static function part(ZipArchive $zip, string $name): string
    {
        $stat = $zip->statName($name);
        if ($stat === false) {
            throw new SpreadsheetException('Berkas .xlsx tidak lengkap (bagian "'.$name.'" tidak ada).');
        }
        if ($stat['size'] > self::MAX_PART_BYTES) {
            throw new SpreadsheetException('Isi berkas terlalu besar untuk dibaca.');
        }

        $xml = $zip->getFromName($name);
        if ($xml === false) {
            throw new SpreadsheetException('Berkas .xlsx rusak.');
        }
        if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            throw new SpreadsheetException('Berkas .xlsx mengandung struktur yang tidak diizinkan.');
        }

        return $xml;
    }

    private static function firstSheetPath(ZipArchive $zip): string
    {
        $workbook = self::simpleXml(self::part($zip, 'xl/workbook.xml'));
        $targets = [];
        if ($zip->locateName('xl/_rels/workbook.xml.rels') !== false) {
            $rels = self::simpleXml(self::part($zip, 'xl/_rels/workbook.xml.rels'));
            foreach ($rels->Relationship ?? [] as $rel) {
                $targets[(string) $rel['Id']] = (string) $rel['Target'];
            }
        }

        $chosen = null;
        foreach ($workbook->sheets->sheet ?? [] as $sheet) {
            $rid = self::relationId($sheet, $workbook->getDocNamespaces(true));
            $state = (string) ($sheet['state'] ?? 'visible');
            if (! isset($targets[$rid])) {
                continue;
            }
            $chosen ??= $targets[$rid]; // cadangan bila semua sheet tersembunyi
            if ($state === 'visible') {
                $chosen = $targets[$rid];
                break;
            }
        }

        $path = $chosen !== null ? self::resolve($chosen) : 'xl/worksheets/sheet1.xml';
        if ($zip->locateName($path) === false) {
            throw new SpreadsheetException('Sheet pertama pada berkas .xlsx tidak ditemukan.');
        }

        return $path;
    }

    /**
     * Atribut r:id sebuah <sheet>. Namespace relasi standar dicoba dulu, lalu semua namespace lain
     * yang dideklarasikan dokumen (varian "Strict Open XML" memakai alamat namespace yang berbeda).
     *
     * @param  array<string, string>  $namespaces
     */
    private static function relationId(SimpleXMLElement $sheet, array $namespaces): string
    {
        foreach ([self::REL_NS, ...array_values($namespaces)] as $ns) {
            $id = (string) ($sheet->attributes($ns)['id'] ?? '');
            if ($id !== '') {
                return $id;
            }
        }

        return '';
    }

    /** "worksheets/sheet1.xml" -> "xl/worksheets/sheet1.xml"; "/xl/..." dan "../" ditangani. */
    private static function resolve(string $target): string
    {
        $parts = [];
        $full = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/'.$target;
        foreach (explode('/', $full) as $segment) {
            if ($segment === '..') {
                array_pop($parts);
            } elseif ($segment !== '' && $segment !== '.') {
                $parts[] = $segment;
            }
        }

        return implode('/', $parts);
    }

    private static function simpleXml(string $xml): SimpleXMLElement
    {
        $previous = libxml_use_internal_errors(true);
        $parsed = simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($parsed === false) {
            throw new SpreadsheetException('Berkas .xlsx rusak.');
        }

        return $parsed;
    }

    /**
     * @return list<string>
     */
    private static function sharedStrings(string $xml): array
    {
        $reader = self::xmlReader($xml);
        $doc = new DOMDocument;
        $strings = [];

        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'si') {
                $node = $reader->expand($doc);
                $strings[] = $node instanceof DOMElement ? self::textOf($node) : '';
            }
        }
        $reader->close();
        if (self::clearXmlErrors()) {
            throw new SpreadsheetException('Berkas .xlsx rusak.');
        }

        return $strings;
    }

    /** Teks sebuah <si>/<is>: gabungan <t> langsung dan <t> di dalam <r>; teks fonetik (<rPh>) dilewati. */
    private static function textOf(DOMElement $node): string
    {
        $text = '';
        foreach ($node->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }
            if ($child->localName === 't') {
                $text .= $child->textContent;
            } elseif ($child->localName === 'r') {
                foreach ($child->childNodes as $run) {
                    if ($run instanceof DOMElement && $run->localName === 't') {
                        $text .= $run->textContent;
                    }
                }
            }
        }

        return $text;
    }

    /**
     * @param  list<string>  $strings
     * @return array<int, array<int, string>>
     */
    private static function sheetRows(string $xml, array $strings, int $maxRows): array
    {
        $reader = self::xmlReader($xml);
        $doc = new DOMDocument;
        $rows = [];
        $nextRow = 1;

        while ($reader->read()) {
            if ($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'row') {
                continue;
            }
            $node = $reader->expand($doc);
            if (! $node instanceof DOMElement) {
                continue;
            }

            $number = (int) $node->getAttribute('r');
            if ($number < 1) {
                $number = $nextRow;
            }
            $nextRow = $number + 1;

            $cells = [];
            $nextCol = 0;
            foreach ($node->childNodes as $cell) {
                if (! $cell instanceof DOMElement || $cell->localName !== 'c') {
                    continue;
                }
                $ref = $cell->getAttribute('r');
                $col = $ref !== '' ? self::columnIndex($ref) : $nextCol;
                $nextCol = $col + 1;

                $value = self::cellValue($cell, $strings);
                if ($value !== '') {
                    $cells[$col] = $value;
                }
            }

            if ($cells !== []) {
                $rows[$number] = $cells;
                if (count($rows) > $maxRows) {
                    $reader->close();
                    self::clearXmlErrors();
                    throw new SpreadsheetException('Berkas berisi terlalu banyak baris.');
                }
            }
        }
        $reader->close();

        if (self::clearXmlErrors()) {
            throw new SpreadsheetException('Berkas .xlsx rusak.');
        }

        return $rows;
    }

    /** @param list<string> $strings */
    private static function cellValue(DOMElement $cell, array $strings): string
    {
        $type = $cell->getAttribute('t');

        if ($type === 'inlineStr') {
            foreach ($cell->childNodes as $child) {
                if ($child instanceof DOMElement && $child->localName === 'is') {
                    return self::textOf($child);
                }
            }

            return '';
        }

        $raw = '';
        foreach ($cell->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === 'v') {
                $raw = $child->textContent;
                break;
            }
        }

        return match ($type) {
            's' => $strings[(int) $raw] ?? '',
            'b' => $raw === '1' ? 'TRUE' : ($raw === '' ? '' : 'FALSE'),
            'e' => '', // sel galat (#N/A dsb.) dianggap kosong
            default => $raw, // 'str' (hasil rumus teks), 'n' / tanpa tipe (angka apa adanya)
        };
    }

    /** "AB12" -> 27 (A=0). */
    private static function columnIndex(string $ref): int
    {
        $index = 0;
        foreach (str_split(strtoupper($ref)) as $char) {
            if ($char < 'A' || $char > 'Z') {
                break;
            }
            $index = $index * 26 + (ord($char) - 64);
        }

        return max(0, $index - 1);
    }

    private static function xmlReader(string $xml): XMLReader
    {
        libxml_use_internal_errors(true);
        $reader = XMLReader::XML($xml, null, LIBXML_NONET | LIBXML_COMPACT);
        if ($reader === false) {
            throw new SpreadsheetException('Berkas .xlsx rusak.');
        }

        return $reader;
    }

    /** @return bool apakah ada galat XML sejak terakhir dibersihkan */
    private static function clearXmlErrors(): bool
    {
        $had = false;
        foreach (libxml_get_errors() as $error) {
            if ($error->level >= LIBXML_ERR_ERROR) {
                $had = true;
            }
        }
        libxml_clear_errors();
        libxml_use_internal_errors(false);

        return $had;
    }

    // ------------------------------------------------------------------- csv

    /**
     * @return array<int, array<int, string>>
     */
    private static function readCsv(string $path, int $maxRows): array
    {
        $raw = @file_get_contents($path);
        if ($raw === false) {
            throw new SpreadsheetException('Berkas tidak bisa dibaca.');
        }

        $text = self::toUtf8($raw);
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $delimiter = self::detectDelimiter($text);

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $text);
        rewind($handle);

        $rows = [];
        $number = 0;
        // escape '' = tanpa karakter escape (sesuai RFC 4180; juga menghindari peringatan di PHP 8.4).
        while (($record = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
            $number++;
            $cells = [];
            foreach ($record as $col => $value) {
                $value = (string) $value;
                if (trim($value) !== '') {
                    $cells[$col] = $value;
                }
            }
            if ($cells === []) {
                continue;
            }
            $rows[$number] = $cells;
            if (count($rows) > $maxRows) {
                fclose($handle);
                throw new SpreadsheetException('Berkas berisi terlalu banyak baris.');
            }
        }
        fclose($handle);

        return $rows;
    }

    private static function toUtf8(string $raw): string
    {
        if (str_starts_with($raw, "\xFF\xFE")) { // UTF-16 LE (mis. "Teks Unicode" dari Excel)
            return mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16LE');
        }
        if (str_starts_with($raw, "\xFE\xFF")) { // UTF-16 BE
            return mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16BE');
        }
        if (str_starts_with($raw, "\xEF\xBB\xBF")) { // UTF-8 dengan BOM
            $raw = substr($raw, 3);
        }
        if (! mb_check_encoding($raw, 'UTF-8')) {
            // Excel di Windows sering menyimpan CSV dalam Windows-1252.
            return mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
        }

        return $raw;
    }

    /**
     * Pemisah dipilih dari beberapa baris pertama (di luar tanda kutip): yang jumlahnya SAMA di setiap
     * baris. Nama produk yang memuat koma tidak merusak pilihan, karena jumlah komanya berubah-ubah.
     * Bila lebih dari satu yang konsisten, urutan prioritas: tab, titik koma, koma, garis tegak.
     */
    private static function detectDelimiter(string $text): string
    {
        $order = ["\t", ';', ',', '|'];
        $perLine = [];
        $counts = array_fill_keys($order, 0);
        $inQuotes = false;

        foreach (str_split(substr($text, 0, 8000)) as $char) {
            if ($char === '"') {
                $inQuotes = ! $inQuotes;
            } elseif (! $inQuotes && $char === "\n") {
                if (array_sum($counts) > 0) {
                    $perLine[] = $counts;
                }
                $counts = array_fill_keys($order, 0);
                if (count($perLine) >= 5) {
                    break;
                }
            } elseif (! $inQuotes && isset($counts[$char])) {
                $counts[$char]++;
            }
        }
        if ($perLine === [] && array_sum($counts) > 0) {
            $perLine[] = $counts;
        }

        foreach ($order as $candidate) {
            $values = array_column($perLine, $candidate);
            if ($values !== [] && min($values) > 0 && count(array_unique($values)) === 1) {
                return $candidate;
            }
        }

        // Tidak ada yang konsisten: ambil yang total terbanyak (seri -> urutan prioritas, koma menang atas | ).
        $totals = array_fill_keys($order, 0);
        foreach ($perLine as $line) {
            foreach ($order as $candidate) {
                $totals[$candidate] += $line[$candidate];
            }
        }
        arsort($totals);
        $best = array_key_first($totals);

        return $totals[$best] > 0 ? (string) $best : ',';
    }
}
