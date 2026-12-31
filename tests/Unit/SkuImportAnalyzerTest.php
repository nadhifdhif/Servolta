<?php

namespace Tests\Unit;

use App\Support\SkuImportAnalyzer;
use App\Support\SpreadsheetException;
use PHPUnit\Framework\TestCase;

class SkuImportAnalyzerTest extends TestCase
{
    private function rec(int $line, string $sku, string $name): array
    {
        return ['line' => $line, 'sku' => SkuImportAnalyzer::cleanSku($sku), 'name' => SkuImportAnalyzer::cleanText($name)];
    }

    /**
     * @param  array<string, string>  $existing  sku => nama
     * @return array<string, array{id: int, name: string}>
     */
    private function existing(array $existing): array
    {
        $out = [];
        $id = 0;
        foreach ($existing as $sku => $name) {
            $out[strtoupper((string) $sku)] = ['id' => ++$id, 'name' => $name];
        }

        return $out;
    }

    // ------------------------------------------------------------ pembersihan

    public function test_clean_text_handles_nbsp_zero_width_newlines_and_repeated_spaces(): void
    {
        $this->assertSame('Kabel USB 1 m', SkuImportAnalyzer::cleanText("  Kabel\u{00A0}USB \n\t 1   m\u{200B} "));
        $this->assertSame('BRD-0001', SkuImportAnalyzer::cleanSku(" brd-\u{200B}0001\u{00A0}"));
        $this->assertSame('', SkuImportAnalyzer::cleanText(" \u{00A0}\n "));
    }

    public function test_similar_key_ignores_separators_case_and_leading_zeros(): void
    {
        foreach (['BRD-0001', 'BRD-001', 'BRD1', 'brd 0001', 'BRD.01'] as $sku) {
            $this->assertSame('BRD1', SkuImportAnalyzer::similarKey($sku), $sku);
        }
        $this->assertNotSame(SkuImportAnalyzer::similarKey('BRD-0001'), SkuImportAnalyzer::similarKey('BRD-0010'));
        $this->assertNotSame(SkuImportAnalyzer::similarKey('BRD-0001'), SkuImportAnalyzer::similarKey('ESP-0001'));
        $this->assertSame('A100', SkuImportAnalyzer::similarKey('A-0100'));
    }

    // -------------------------------------------------------- judul kolom

    public function test_detects_columns_by_header_in_any_order_with_extra_columns(): void
    {
        $columns = SkuImportAnalyzer::detectColumns([
            1 => [0 => 'Harga', 1 => 'Nama Produk', 2 => 'Stok', 3 => 'SKU'],
            2 => [0 => '1000', 1 => 'X', 3 => 'A-1'],
        ]);

        $this->assertSame(['header' => 1, 'sku' => 3, 'name' => 1], $columns);
    }

    public function test_recognizes_header_aliases_and_title_rows_above_the_table(): void
    {
        foreach ([['sku', 'name'], ['Kode Barang', 'Nama Barang'], ['KODE', 'NAMA'], ['SKU', 'Nama Produk'], [' sku ', ' NAMA  PRODUK ']] as [$a, $b]) {
            $columns = SkuImportAnalyzer::detectColumns([
                1 => [0 => 'Laporan master barang'],
                3 => [0 => $a, 1 => $b],
            ]);
            $this->assertSame(['header' => 3, 'sku' => 0, 'name' => 1], $columns, "{$a} / {$b}");
        }
    }

    public function test_missing_columns_explain_what_was_found(): void
    {
        try {
            SkuImportAnalyzer::detectColumns([1 => [0 => 'Barang', 1 => 'Harga'], 2 => [0 => 'A', 1 => '1']]);
            $this->fail('seharusnya gagal');
        } catch (SpreadsheetException $e) {
            $this->assertStringContainsString('"Barang"', $e->getMessage());
            $this->assertStringContainsString('"Harga"', $e->getMessage());
            $this->assertStringContainsString('"SKU" dan "Nama Produk"', $e->getMessage());
        }

        $this->expectException(SpreadsheetException::class);
        SkuImportAnalyzer::detectColumns([1 => [0 => 'SKU']]); // hanya satu dari dua kolom
    }

    public function test_extract_records_skips_header_empty_rows_and_keeps_line_numbers(): void
    {
        $rows = [
            1 => [0 => 'Judul'],
            2 => [0 => 'SKU', 1 => 'Nama Produk'],
            3 => [0 => ' brd-0001 ', 1 => ' Arduino   Mega '],
            5 => [2 => 'catatan saja'],
            6 => [0 => 'BRD-0002'],
            7 => [1 => 'Tanpa SKU'],
        ];

        $records = SkuImportAnalyzer::extractRecords($rows, ['header' => 2, 'sku' => 0, 'name' => 1]);

        $this->assertSame([
            ['line' => 3, 'sku' => 'BRD-0001', 'name' => 'Arduino Mega'],
            ['line' => 6, 'sku' => 'BRD-0002', 'name' => ''],
            ['line' => 7, 'sku' => '', 'name' => 'Tanpa SKU'],
        ], $records);
    }

    // ------------------------------------------------------------- analisis

    public function test_new_same_and_changed_rows(): void
    {
        $existing = $this->existing(['BRD-0001' => 'Arduino Mega', 'BRD-0002' => 'Arduino Uno']);

        $results = SkuImportAnalyzer::analyze([
            $this->rec(2, 'BRD-0001', 'Arduino Mega'),
            $this->rec(3, 'brd-0002', 'Arduino UNO R3'),
            $this->rec(4, 'BRD-0003', 'Arduino Nano'),
        ], $existing);

        $this->assertSame('same', $results[0]['status']);
        $this->assertFalse($results[0]['selected']);
        $this->assertSame(1, $results[0]['existing_id']);

        $this->assertSame('changed', $results[1]['status']);
        $this->assertFalse($results[1]['selected'], 'perubahan nama tidak dipilih otomatis');
        $this->assertSame('Arduino Uno', $results[1]['existing_name']);
        $this->assertSame('Arduino UNO R3', $results[1]['name']);
        $this->assertSame(2, $results[1]['existing_id']);

        $this->assertSame('new', $results[2]['status']);
        $this->assertTrue($results[2]['selected']);
        $this->assertNull($results[2]['existing_id']);
    }

    public function test_name_difference_in_case_only_counts_as_changed(): void
    {
        $results = SkuImportAnalyzer::analyze(
            [$this->rec(2, 'BRD-0003', 'ARDUINO NANO V3')],
            $this->existing(['BRD-0003' => 'Arduino Nano V3']),
        );

        $this->assertSame('changed', $results[0]['status']);
    }

    public function test_whitespace_only_difference_in_stored_name_is_same(): void
    {
        $results = SkuImportAnalyzer::analyze(
            [$this->rec(2, 'BRD-0003', 'Arduino Nano V3')],
            $this->existing(['BRD-0003' => "Arduino  Nano\u{00A0}V3 "]),
        );

        $this->assertSame('same', $results[0]['status']);
    }

    public function test_problems_follow_the_same_rules_as_the_sku_form(): void
    {
        $results = SkuImportAnalyzer::analyze([
            $this->rec(2, '', 'Tanpa SKU'),
            $this->rec(3, 'BRD-0001', ''),
            $this->rec(4, 'BRD 0001', 'Spasi di tengah'),
            $this->rec(5, '-BRD', 'Diawali strip'),
            $this->rec(6, 'BRD#1', 'Simbol'),
            $this->rec(7, str_repeat('A', 51), 'SKU kepanjangan'),
            $this->rec(8, str_repeat('A', 50), 'SKU pas 50'),
            $this->rec(9, 'OK-1', str_repeat('n', 301)),
            $this->rec(10, 'OK-2', str_repeat('n', 300)),
            $this->rec(11, 'A.B_C-D/E', 'Karakter yang boleh'),
        ], []);

        $this->assertSame(
            [2 => 'problem', 3 => 'problem', 4 => 'problem', 5 => 'problem', 6 => 'problem', 7 => 'problem', 8 => 'new', 9 => 'problem', 10 => 'new', 11 => 'new'],
            array_column($results, 'status', 'line'),
        );
        $this->assertSame('SKU kosong.', $results[0]['message']);
        $this->assertSame('Nama produk kosong.', $results[1]['message']);
        $this->assertStringContainsString('huruf, angka', $results[2]['message']);
        $this->assertStringContainsString('50 karakter', $results[5]['message']);
        $this->assertStringContainsString('300 karakter', $results[7]['message']);
        foreach ($results as $row) {
            if ($row['status'] === 'problem') {
                $this->assertFalse($row['selected']);
            }
        }
    }

    public function test_identical_duplicate_rows_are_processed_once(): void
    {
        $results = SkuImportAnalyzer::analyze([
            $this->rec(2, 'BRD-0001', 'Arduino Mega'),
            $this->rec(3, 'BRD-0002', 'Arduino Uno'),
            $this->rec(4, 'brd-0001', 'Arduino Mega'),
        ], []);

        $this->assertSame('new', $results[0]['status']);
        $this->assertSame('same', $results[2]['status']);
        $this->assertFalse($results[2]['selected']);
        $this->assertStringContainsString('baris 2', $results[2]['message']);
    }

    public function test_duplicate_sku_with_different_names_marks_every_occurrence_as_problem(): void
    {
        $results = SkuImportAnalyzer::analyze([
            $this->rec(2, 'BRD-0001', 'Arduino Mega'),
            $this->rec(3, 'BRD-0002', 'Arduino Uno'),
            $this->rec(9, 'BRD-0001', 'Arduino Mega R3'),
        ], []);

        $this->assertSame('problem', $results[0]['status']);
        $this->assertSame('problem', $results[2]['status']);
        $this->assertSame('new', $results[1]['status']);
        $this->assertStringContainsString('baris 2, 9', $results[0]['message']);
        $this->assertStringContainsString('nama berbeda', $results[2]['message']);
    }

    public function test_similar_sku_and_same_name_produce_warnings_only_for_new_rows(): void
    {
        $existing = $this->existing(['BRD-0001' => 'Arduino Mega', 'ESP-0012' => 'ESP32 DevKit']);

        $results = SkuImportAnalyzer::analyze([
            $this->rec(2, 'BRD-001', 'Papan baru'),       // mirip BRD-0001 yang sudah ada
            $this->rec(3, 'XYZ-9', 'esp32  devkit'),      // nama sama dengan ESP-0012
            $this->rec(4, 'NEW-1', 'Berdiri sendiri'),    // mirip NEW-01 di berkas yang sama
            $this->rec(5, 'NEW-01', 'Dua mirip'),
            $this->rec(6, 'BRD-0001', 'Arduino Mega'),    // sama: tidak diberi peringatan
            $this->rec(7, 'LONE-1', 'Tidak ada yang mirip'),
        ], $existing);

        $this->assertSame('new', $results[0]['status']);
        $this->assertSame('Mirip dengan SKU BRD-0001', $results[0]['warning']);
        $this->assertSame('Nama sama dengan SKU ESP-0012', $results[1]['warning']);
        $this->assertSame('Mirip dengan SKU NEW-01', $results[2]['warning']);
        $this->assertSame('Mirip dengan SKU NEW-1', $results[3]['warning']);
        $this->assertNull($results[4]['warning']);
        $this->assertNull($results[5]['warning']);
    }

    public function test_a_row_is_never_similar_to_itself_and_numeric_looking_skus_work(): void
    {
        $same = SkuImportAnalyzer::analyze(
            [$this->rec(2, '12345', 'Angka murni')],
            $this->existing(['12345' => 'Angka murni']),
        );
        $this->assertSame('same', $same[0]['status']);
        $this->assertNull($same[0]['warning']);

        $new = SkuImportAnalyzer::analyze([$this->rec(2, '777', 'Baru')], $this->existing(['12345' => 'Angka murni']));
        $this->assertSame('new', $new[0]['status']);
        $this->assertNull($new[0]['warning']);
    }

    public function test_stored_values_are_truncated_to_column_sizes(): void
    {
        $results = SkuImportAnalyzer::analyze([$this->rec(2, str_repeat('A', 400), str_repeat('n', 900))], []);

        $this->assertSame('problem', $results[0]['status']);
        $this->assertSame(255, strlen($results[0]['sku']));
        $this->assertSame(500, strlen($results[0]['name']));
    }

    public function test_real_world_sample_from_the_master_file(): void
    {
        $existing = $this->existing(['BRD-0001' => 'Arduino Mega 2560 R3 ATmega 16U2 Compatible Board + Kabel USB – Pengembangan Proyek Elektronik']);

        $results = SkuImportAnalyzer::analyze([
            $this->rec(2, 'BRD-0001', 'Arduino Mega 2560 R3 ATmega 16U2 Compatible Board + Kabel USB – Pengembangan Proyek Elektronik'),
            $this->rec(3, 'BRD-0002', 'Arduino UNO R3 ATMEGA328P ATMEGA 16U2 Compatible Board + Kabel USB'),
            $this->rec(4, 'BRD-0003', 'ARDUINO NANO V3 ATMEGA328P CH340C 5V BOARD'),
        ], $existing);

        $this->assertSame(['same', 'new', 'new'], array_column($results, 'status'));
        $this->assertSame([null, null, null], array_column($results, 'warning'));
    }
}
