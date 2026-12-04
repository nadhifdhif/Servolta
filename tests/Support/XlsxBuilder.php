<?php

namespace Tests\Support;

use ZipArchive;

/**
 * Membuat berkas .xlsx minimal untuk tes (tanpa pustaka luar). Meniru struktur yang dihasilkan Excel
 * dan Google Sheets: sharedStrings, sel kosong yang dilewati, dan sheet yang urutannya bisa diatur.
 */
final class XlsxBuilder
{
    /**
     * @param  array<int, array<int|string, string|int|float|null>>  $rows  baris pertama = baris 1; sel null/'' dilewati.
     *                                                                       Kunci kolom = indeks 0.. atau huruf ("A", "C").
     * @param  array{inline?: bool, hidden_first?: bool, macro?: bool, doctype?: bool, rich?: bool}  $options
     * @return string path berkas sementara (hapus sendiri di akhir tes)
     */
    public static function make(array $rows, array $options = []): string
    {
        $inline = $options['inline'] ?? false;
        $strings = [];
        $sheetData = '';

        foreach (array_values($rows) as $r => $cells) {
            $number = $r + 1;
            $xmlCells = '';
            foreach ($cells as $col => $value) {
                if ($value === null || $value === '') {
                    continue;
                }
                $ref = (is_int($col) ? self::letters($col) : strtoupper($col)).$number;
                if (is_int($value) || is_float($value)) {
                    $xmlCells .= '<c r="'.$ref.'"><v>'.$value.'</v></c>';
                } elseif ($inline) {
                    $xmlCells .= '<c r="'.$ref.'" t="inlineStr"><is><t xml:space="preserve">'.self::esc($value).'</t></is></c>';
                } else {
                    $index = array_search($value, $strings, true);
                    if ($index === false) {
                        $strings[] = $value;
                        $index = count($strings) - 1;
                    }
                    $xmlCells .= '<c r="'.$ref.'" t="s"><v>'.$index.'</v></c>';
                }
            }
            $sheetData .= '<row r="'.$number.'">'.$xmlCells.'</row>';
        }

        $ns = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"';
        $sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet '.$ns.'><sheetData>'.$sheetData.'</sheetData></worksheet>';
        if ($options['doctype'] ?? false) {
            $sheetXml = str_replace('?><worksheet', '?><!DOCTYPE x [<!ENTITY a "b">]><worksheet', $sheetXml);
        }

        $sst = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><sst '.$ns.' count="'.count($strings).'" uniqueCount="'.count($strings).'">';
        foreach ($strings as $text) {
            if ($options['rich'] ?? false) {
                // Teks kaya: dipecah jadi dua "run", plus teks fonetik yang harus diabaikan.
                $half = intdiv(max(1, strlen($text)), 2);
                $sst .= '<si><r><t xml:space="preserve">'.self::esc(substr($text, 0, $half)).'</t></r>'
                    .'<r><t xml:space="preserve">'.self::esc(substr($text, $half)).'</t></r>'
                    .'<rPh sb="0" eb="1"><t>ABAIKAN</t></rPh></si>';
            } else {
                $sst .= '<si><t xml:space="preserve">'.self::esc($text).'</t></si>';
            }
        }
        $sst .= '</sst>';

        $hiddenFirst = $options['hidden_first'] ?? false;
        // Bila hidden_first: sheet1 tersembunyi (berisi data pengecoh), data asli ada di sheet2.
        $sheets = $hiddenFirst
            ? '<sheet name="Rahasia" sheetId="1" state="hidden" r:id="rId1"/><sheet name="Data" sheetId="2" r:id="rId2"/>'
            : '<sheet name="Feuille 1" sheetId="1" r:id="rId1"/>';
        $workbook = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook '.$ns.' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>'.$sheets.'</sheets></workbook>';
        $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .($hiddenFirst ? '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/>' : '')
            .'<Relationship Id="rId9" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/></Relationships>';

        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', $workbook);
        $zip->addFromString('xl/_rels/workbook.xml.rels', $rels);
        $zip->addFromString('xl/sharedStrings.xml', $sst);
        if ($hiddenFirst) {
            $decoy = '<?xml version="1.0" encoding="UTF-8"?><worksheet '.$ns.'><sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>SKU</t></is></c><c r="B1" t="inlineStr"><is><t>Nama Produk</t></is></c></row><row r="2"><c r="A2" t="inlineStr"><is><t>DECOY-1</t></is></c><c r="B2" t="inlineStr"><is><t>Jangan terbaca</t></is></c></row></sheetData></worksheet>';
            $zip->addFromString('xl/worksheets/sheet1.xml', $decoy);
            $zip->addFromString('xl/worksheets/sheet2.xml', $sheetXml);
        } else {
            $zip->addFromString('xl/worksheets/sheet1.xml', $sheetXml);
        }
        if ($options['macro'] ?? false) {
            $zip->addFromString('xl/vbaProject.bin', 'x');
        }
        $zip->close();

        return $path;
    }

    private static function esc(string $text): string
    {
        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /** 0 -> A, 25 -> Z, 26 -> AA. */
    private static function letters(int $index): string
    {
        $out = '';
        for ($n = $index + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $out = chr(65 + ($n - 1) % 26).$out;
        }

        return $out;
    }
}
