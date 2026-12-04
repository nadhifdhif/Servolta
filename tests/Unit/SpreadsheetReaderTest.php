<?php

namespace Tests\Unit;

use App\Support\SpreadsheetException;
use App\Support\SpreadsheetReader;
use PHPUnit\Framework\TestCase;
use Tests\Support\XlsxBuilder;

class SpreadsheetReaderTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    private function tmp(string $content, string $suffix = '.csv'): string
    {
        $path = tempnam(sys_get_temp_dir(), 'rd').$suffix;
        file_put_contents($path, $content);

        return $this->files[] = $path;
    }

    private function xlsx(array $rows, array $options = []): string
    {
        return $this->files[] = XlsxBuilder::make($rows, $options);
    }

    private function fails(callable $fn, string $contains): void
    {
        try {
            $fn();
        } catch (SpreadsheetException $e) {
            $this->assertStringContainsString($contains, $e->getMessage());

            return;
        }
        $this->fail('SpreadsheetException tidak dilempar (diharapkan memuat: '.$contains.')');
    }

    // ---------------------------------------------------------------- xlsx

    public function test_reads_rows_by_spreadsheet_row_number_and_skips_empty_cells(): void
    {
        $path = $this->xlsx([
            ['SKU', 'Nama Produk'],
            ['BRD-0001', 'Arduino Mega'],
            [],
            ['BRD-0002', null, 'catatan'],
        ]);

        $rows = SpreadsheetReader::read($path, 'xlsx');

        $this->assertSame([1, 2, 4], array_keys($rows));
        $this->assertSame([0 => 'SKU', 1 => 'Nama Produk'], $rows[1]);
        $this->assertSame([0 => 'BRD-0001', 1 => 'Arduino Mega'], $rows[2]);
        $this->assertSame([0 => 'BRD-0002', 2 => 'catatan'], $rows[4]);
    }

    public function test_column_letters_map_to_indexes(): void
    {
        $rows = SpreadsheetReader::read($this->xlsx([['A' => 'a', 'C' => 'c', 'AA' => 'aa']]), 'xlsx');

        $this->assertSame([0 => 'a', 2 => 'c', 26 => 'aa'], $rows[1]);
    }

    public function test_inline_strings_and_numbers(): void
    {
        $rows = SpreadsheetReader::read($this->xlsx([['KODE', 'Qty'], ['A-1', 25], ['A-2', 1.5]], ['inline' => true]), 'xlsx');

        $this->assertSame('A-1', $rows[2][0]);
        $this->assertSame('25', $rows[2][1]);
        $this->assertSame('1.5', $rows[3][1]);
    }

    public function test_rich_text_runs_are_joined_and_phonetic_text_is_ignored(): void
    {
        $rows = SpreadsheetReader::read($this->xlsx([['SKU', 'Nama Produk'], ['BRD-0001', 'Kabel USB']], ['rich' => true]), 'xlsx');

        $this->assertSame('Kabel USB', $rows[2][1]);
        $this->assertSame('BRD-0001', $rows[2][0]);
    }

    public function test_reads_the_first_visible_sheet_not_a_hidden_one(): void
    {
        $rows = SpreadsheetReader::read($this->xlsx([['SKU', 'Nama Produk'], ['REAL-1', 'Asli']], ['hidden_first' => true]), 'xlsx');

        $this->assertSame('REAL-1', $rows[2][0]);
        $this->assertStringNotContainsString('DECOY', json_encode($rows));
    }

    public function test_special_characters_and_unicode_are_preserved(): void
    {
        $name = 'Arduino Mega + Kabel USB – Pengembangan "Proyek" <Elektronik> & lain';
        $rows = SpreadsheetReader::read($this->xlsx([['SKU', 'Nama Produk'], ['BRD-0001', $name]]), 'xlsx');

        $this->assertSame($name, $rows[2][1]);
    }

    public function test_an_empty_sheet_gives_no_rows(): void
    {
        $this->assertSame([], SpreadsheetReader::read($this->xlsx([]), 'xlsx'));
    }

    public function test_rejects_files_that_are_not_real_xlsx(): void
    {
        $this->fails(fn () => SpreadsheetReader::read($this->tmp('ini bukan zip', '.xlsx'), 'xlsx'), 'bukan .xlsx');
        $this->fails(fn () => SpreadsheetReader::read($this->tmp('', '.xlsx'), 'xlsx'), 'bukan .xlsx');
    }

    public function test_rejects_macros_doctype_and_unknown_formats(): void
    {
        $this->fails(fn () => SpreadsheetReader::read($this->xlsx([['a']], ['macro' => true]), 'xlsx'), 'makro');
        $this->fails(fn () => SpreadsheetReader::read($this->xlsx([['a']], ['doctype' => true]), 'xlsx'), 'tidak diizinkan');
        $this->fails(fn () => SpreadsheetReader::read($this->tmp('a,b'), 'xls'), 'tidak didukung');
        $this->fails(fn () => SpreadsheetReader::read($this->tmp('a,b'), 'pdf'), 'tidak didukung');
    }

    public function test_rejects_too_many_rows(): void
    {
        $rows = [['SKU', 'Nama Produk']];
        for ($i = 1; $i <= 30; $i++) {
            $rows[] = ["S-{$i}", "Produk {$i}"];
        }

        $this->fails(fn () => SpreadsheetReader::read($this->xlsx($rows), 'xlsx', 20), 'terlalu banyak baris');
        $this->assertCount(31, SpreadsheetReader::read($this->xlsx($rows), 'xlsx', 31));
    }

    // ----------------------------------------------------------------- csv

    public function test_csv_with_comma_semicolon_tab_and_pipe(): void
    {
        foreach ([',', ';', "\t", '|'] as $delimiter) {
            $csv = "SKU{$delimiter}Nama Produk\nBRD-0001{$delimiter}Arduino Mega\nBRD-0002{$delimiter}Arduino Uno\n";
            $rows = SpreadsheetReader::read($this->tmp($csv), 'csv');

            $this->assertSame([0 => 'SKU', 1 => 'Nama Produk'], $rows[1], json_encode($delimiter));
            $this->assertSame('Arduino Uno', $rows[3][1], json_encode($delimiter));
        }
    }

    public function test_semicolon_csv_whose_names_contain_commas_is_not_misread(): void
    {
        // Total koma (6) lebih banyak daripada titik koma (4), tetapi jumlah koma berubah-ubah per baris.
        $csv = "SKU;Nama Produk\nBRD-0001;Kabel, USB, 1 meter, hitam, 2 buah\nBRD-0002;Adaptor 12V, 5A, 1 buah\nBRD-0003;Board\n";

        $rows = SpreadsheetReader::read($this->tmp($csv), 'csv');

        $this->assertSame([0 => 'BRD-0001', 1 => 'Kabel, USB, 1 meter, hitam, 2 buah'], $rows[2]);
        $this->assertSame('BRD-0003', $rows[4][0]);
        $this->assertSame('Nama Produk', $rows[1][1]);
    }

    public function test_when_two_delimiters_are_equally_consistent_tab_then_semicolon_then_comma_win(): void
    {
        $this->assertSame([0 => 'SKU', 1 => 'Nama,Produk'], SpreadsheetReader::read($this->tmp("SKU;Nama,Produk\nA;B,C\n"), 'csv')[1]);
        $this->assertSame([0 => 'SKU,Nama', 1 => 'Produk'], SpreadsheetReader::read($this->tmp("SKU,Nama\tProduk\nA,B\tC\n"), 'csv')[1]);
        $this->assertSame([0 => 'tanpa pemisah'], SpreadsheetReader::read($this->tmp("tanpa pemisah\nsama sekali\n"), 'csv')[1]);
    }

    public function test_quoted_fields_with_delimiters_quotes_and_newlines(): void
    {
        $csv = "SKU,Nama Produk\nBRD-0001,\"Arduino, Mega \"\"R3\"\"\"\nBRD-0002,\"Dua\nbaris\"\n";

        $rows = SpreadsheetReader::read($this->tmp($csv), 'csv');

        $this->assertSame('Arduino, Mega "R3"', $rows[2][1]);
        $this->assertSame("Dua\nbaris", $rows[3][1]);
    }

    public function test_utf8_bom_windows_1252_and_utf16_are_converted(): void
    {
        $utf8 = "SKU;Nama Produk\nA-1;Kabel – Ä ü\n";

        $withBom = SpreadsheetReader::read($this->tmp("\xEF\xBB\xBF".$utf8), 'csv');
        $this->assertSame('Kabel – Ä ü', $withBom[2][1]);
        $this->assertSame('SKU', $withBom[1][0], 'BOM tidak boleh menempel pada judul');

        $cp1252 = mb_convert_encoding("SKU;Nama Produk\nA-1;Café Ñandú\n", 'Windows-1252', 'UTF-8');
        $this->assertSame('Café Ñandú', SpreadsheetReader::read($this->tmp($cp1252), 'csv')[2][1]);

        $utf16 = "\xFF\xFE".mb_convert_encoding("SKU\tNama Produk\nA-1\tKabel USB\n", 'UTF-16LE', 'UTF-8');
        $rows = SpreadsheetReader::read($this->tmp($utf16), 'csv');
        $this->assertSame('Kabel USB', $rows[2][1]);
        $this->assertSame('SKU', $rows[1][0]);
    }

    public function test_csv_blank_lines_and_windows_line_endings(): void
    {
        $rows = SpreadsheetReader::read($this->tmp("SKU,Nama Produk\r\n\r\nA-1,Satu\r\n,\r\nA-2,Dua\r\n"), 'csv');

        $this->assertSame([1, 3, 5], array_keys($rows));
        $this->assertSame('Dua', $rows[5][1]);
    }

    public function test_csv_too_many_rows_and_empty_file(): void
    {
        $csv = "SKU,Nama Produk\n".implode("\n", array_map(fn ($i) => "S-{$i},Produk {$i}", range(1, 30)))."\n";

        $this->fails(fn () => SpreadsheetReader::read($this->tmp($csv), 'csv', 10), 'terlalu banyak baris');
        $this->assertSame([], SpreadsheetReader::read($this->tmp(''), 'csv'));
    }
}
