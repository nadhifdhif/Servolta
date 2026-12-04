<?php

namespace Tests\Unit;

use App\Support\FaqImportAnalyzer;
use App\Support\SpreadsheetException;
use PHPUnit\Framework\TestCase;

class FaqImportAnalyzerTest extends TestCase
{
    private function rec(int $line, string $sku, string $question, string $answer): array
    {
        return [
            'line' => $line,
            'sku' => \App\Support\SkuImportAnalyzer::cleanSku($sku),
            'question' => FaqImportAnalyzer::cleanQuestion($question),
            'answer' => FaqImportAnalyzer::cleanAnswer($answer),
        ];
    }

    /** @return array<string, array{id: int, name: string}> */
    private function products(array $skus = ['BRD-0001', 'BRD-0002']): array
    {
        $out = [];
        foreach ($skus as $i => $sku) {
            $out[$sku] = ['id' => $i + 1, 'name' => 'Produk '.$sku];
        }

        return $out;
    }

    /** @param list<array{0: string, 1: string}> $pairs */
    private function faqs(int $productId, array $pairs): array
    {
        $list = [];
        foreach ($pairs as $i => [$question, $answer]) {
            $list[] = ['id' => $productId * 100 + $i + 1, 'question' => $question, 'answer' => $answer];
        }

        return [$productId => $list];
    }

    // ------------------------------------------------------------ pembersihan

    public function test_clean_answer_keeps_line_breaks_but_tidies_them(): void
    {
        $raw = "  Langkah 1  \r\nLangkah 2\u{00A0}\r\n\r\n\r\n\r\nLangkah 3\u{200B}   \n";

        $this->assertSame("Langkah 1\nLangkah 2\n\nLangkah 3", FaqImportAnalyzer::cleanAnswer($raw));
        $this->assertSame('', FaqImportAnalyzer::cleanAnswer(" \n\u{00A0} \n"));
        $this->assertSame("a\nb", FaqImportAnalyzer::cleanAnswer("a\rb"));
    }

    public function test_clean_question_is_single_line(): void
    {
        $this->assertSame('Apakah ready stok?', FaqImportAnalyzer::cleanQuestion("  Apakah \n ready\u{00A0}stok?  "));
    }

    public function test_question_key_ignores_case_spaces_and_punctuation(): void
    {
        $same = ['Berapa garansinya?', 'berapa  garansinya ?', 'BERAPA GARANSINYA', 'Berapa, garansinya!'];
        foreach ($same as $q) {
            $this->assertSame('berapagaransinya', FaqImportAnalyzer::questionKey($q), $q);
        }
        $this->assertNotSame(FaqImportAnalyzer::questionKey('Berapa garansinya?'), FaqImportAnalyzer::questionKey('Berapa harganya?'));
        $this->assertSame('', FaqImportAnalyzer::questionKey('?!...'));
        $this->assertSame('apakah12vbisa', FaqImportAnalyzer::questionKey('Apakah 12V bisa?'));
    }

    public function test_answer_key_ignores_whitespace_but_not_case(): void
    {
        $this->assertSame(FaqImportAnalyzer::answerKey("Satu  dua\n\ntiga "), FaqImportAnalyzer::answerKey('Satu dua tiga'));
        $this->assertNotSame(FaqImportAnalyzer::answerKey('Satu dua'), FaqImportAnalyzer::answerKey('SATU dua'));
    }

    // -------------------------------------------------------- judul kolom

    public function test_detects_columns_in_any_order_and_reports_ignored_ones(): void
    {
        $columns = FaqImportAnalyzer::detectColumns([
            1 => [0 => 'Laporan FAQ'],
            3 => [0 => 'SKU', 1 => 'NAME', 2 => 'QUESTION', 3 => 'ANSWER', 4 => 'CROSS', 5 => 'UP', 6 => 'SUGGEST NAME'],
            4 => [0 => 'A-1'],
        ]);

        $this->assertSame(3, $columns['header']);
        $this->assertSame([0, 2, 3], [$columns['sku'], $columns['question'], $columns['answer']]);
        $this->assertSame(['NAME', 'CROSS', 'UP', 'SUGGEST NAME'], $columns['ignored']);
    }

    public function test_indonesian_header_names_work(): void
    {
        $columns = FaqImportAnalyzer::detectColumns([1 => [0 => 'Jawaban', 1 => 'Kode Barang', 2 => ' Pertanyaan ']]);

        $this->assertSame([1, 2, 0], [$columns['sku'], $columns['question'], $columns['answer']]);
        $this->assertSame([], $columns['ignored']);
    }

    public function test_missing_columns_are_named_with_what_was_read(): void
    {
        try {
            FaqImportAnalyzer::detectColumns([1 => [0 => 'SKU', 1 => 'NAME', 2 => 'QUESTION'], 2 => [0 => 'A', 1 => 'B', 2 => 'C']]);
            $this->fail('seharusnya gagal');
        } catch (SpreadsheetException $e) {
            $this->assertStringContainsString('"Jawaban" (ANSWER) tidak ditemukan', $e->getMessage());
            $this->assertStringNotContainsString('"SKU" tidak', $e->getMessage());
            $this->assertStringContainsString('"QUESTION"', $e->getMessage());
        }

        try {
            FaqImportAnalyzer::detectColumns([1 => [0 => 'Barang', 1 => 'Harga']]);
            $this->fail('seharusnya gagal');
        } catch (SpreadsheetException $e) {
            $this->assertStringContainsString('"SKU", "Pertanyaan" (QUESTION), "Jawaban" (ANSWER) tidak ditemukan', $e->getMessage());
        }

        $this->expectException(SpreadsheetException::class);
        FaqImportAnalyzer::detectColumns([]);
    }

    public function test_extract_records_skips_header_and_fully_empty_rows(): void
    {
        $rows = [
            1 => [0 => 'SKU', 1 => 'QUESTION', 2 => 'ANSWER'],
            2 => [0 => ' brd-0001 ', 1 => ' Apakah  ready? ', 2 => "Ready kak.  \n"],
            4 => [5 => 'catatan di kolom lain'],
            5 => [0 => 'BRD-0001'],
            6 => [2 => 'Jawaban tanpa pertanyaan'],
        ];

        $records = FaqImportAnalyzer::extractRecords($rows, ['header' => 1, 'sku' => 0, 'question' => 1, 'answer' => 2]);

        $this->assertSame([
            ['line' => 2, 'sku' => 'BRD-0001', 'question' => 'Apakah ready?', 'answer' => 'Ready kak.'],
            ['line' => 5, 'sku' => 'BRD-0001', 'question' => '', 'answer' => ''],
            ['line' => 6, 'sku' => '', 'question' => '', 'answer' => 'Jawaban tanpa pertanyaan'],
        ], $records);
    }

    // ------------------------------------------------------------- analisis

    public function test_new_same_and_changed(): void
    {
        $faqs = $this->faqs(1, [['Berapa garansinya?', '1 tahun.'], ['Apakah ready?', 'Ready kak.']]);

        $r = FaqImportAnalyzer::analyze([
            $this->rec(2, 'BRD-0001', 'berapa  garansinya ?', "1  tahun."),   // sama (tanda baca/spasi diabaikan)
            $this->rec(3, 'BRD-0001', 'Apakah ready?', 'Ready, stok banyak.'), // berubah
            $this->rec(4, 'BRD-0001', 'Apakah bisa COD?', 'Bisa kak.'),        // baru
        ], $this->products(), $faqs);

        $this->assertSame('same', $r[0]['status']);
        $this->assertFalse($r[0]['selected']);
        $this->assertSame(101, $r[0]['existing_id']);

        $this->assertSame('changed', $r[1]['status']);
        $this->assertFalse($r[1]['selected'], 'perubahan jawaban tidak dipilih otomatis');
        $this->assertSame(102, $r[1]['existing_id']);
        $this->assertSame('Ready kak.', $r[1]['existing_answer']);
        $this->assertSame('Ready, stok banyak.', $r[1]['answer']);

        $this->assertSame('new', $r[2]['status']);
        $this->assertTrue($r[2]['selected']);
        $this->assertNull($r[2]['existing_id']);
        $this->assertSame('Produk BRD-0001', $r[2]['product_name']);
    }

    public function test_the_same_question_for_another_product_is_new(): void
    {
        $faqs = $this->faqs(1, [['Apakah ready?', 'Ready.']]);

        $r = FaqImportAnalyzer::analyze([$this->rec(2, 'BRD-0002', 'Apakah ready?', 'Ready.')], $this->products(), $faqs);

        $this->assertSame('new', $r[0]['status']);
    }

    public function test_answer_differing_only_in_whitespace_is_same_but_in_case_is_changed(): void
    {
        $faqs = $this->faqs(1, [['Q satu?', "Langkah 1\nLangkah 2"], ['Q dua?', 'Ready kak']]);

        $r = FaqImportAnalyzer::analyze([
            $this->rec(2, 'BRD-0001', 'Q satu?', "Langkah 1   Langkah 2"),
            $this->rec(3, 'BRD-0001', 'Q dua?', 'READY kak'),
        ], $this->products(), $faqs);

        $this->assertSame(['same', 'changed'], array_column($r, 'status'));
    }

    public function test_row_problems(): void
    {
        $r = FaqImportAnalyzer::analyze([
            $this->rec(2, '', 'Q?', 'A.'),
            $this->rec(3, 'BRD-0001', '', 'A.'),
            $this->rec(4, 'BRD-0001', 'Q?', ''),
            $this->rec(5, 'XXX-9', 'Q?', 'A.'),
            $this->rec(6, 'BRD-0001', str_repeat('q', 501), 'A.'),
            $this->rec(7, 'BRD-0001', str_repeat('q', 500), 'A.'),
            $this->rec(8, 'BRD-0001', 'Q8?', str_repeat('a', 5001)),
            $this->rec(9, 'BRD-0001', 'Q9?', str_repeat('a', 5000)),
            $this->rec(10, 'BRD-0001', '?!...', 'A.'),
        ], $this->products(), []);

        $this->assertSame(
            [2 => 'problem', 3 => 'problem', 4 => 'problem', 5 => 'problem', 6 => 'problem', 7 => 'new', 8 => 'problem', 9 => 'new', 10 => 'problem'],
            array_column($r, 'status', 'line'),
        );
        $this->assertSame('SKU kosong.', $r[0]['message']);
        $this->assertSame('Pertanyaan kosong.', $r[1]['message']);
        $this->assertSame('Jawaban kosong.', $r[2]['message']);
        $this->assertSame('SKU tidak terdaftar. Tambahkan produknya dulu lewat Impor SKU.', $r[3]['message']);
        $this->assertSame('Pertanyaan lebih dari 500 karakter.', $r[4]['message']);
        $this->assertSame('Jawaban lebih dari 5.000 karakter.', $r[6]['message']);
        $this->assertSame('Pertanyaan tidak berisi huruf atau angka.', $r[8]['message']);
        foreach ($r as $row) {
            if ($row['status'] === 'problem') {
                $this->assertFalse($row['selected']);
            }
        }
    }

    public function test_identical_duplicates_are_processed_once_and_conflicts_block_every_occurrence(): void
    {
        $dup = FaqImportAnalyzer::analyze([
            $this->rec(2, 'BRD-0001', 'Apakah ready?', 'Ready.'),
            $this->rec(3, 'BRD-0001', 'apakah ready', 'Ready.'),
        ], $this->products(), []);
        $this->assertSame(['new', 'same'], array_column($dup, 'status'));
        $this->assertStringContainsString('baris 2', $dup[1]['message']);
        $this->assertNull($dup[0]['warning'], 'duplikat persis bukan salah salin');
        $this->assertNull($dup[1]['warning']);

        $conflict = FaqImportAnalyzer::analyze([
            $this->rec(2, 'BRD-0001', 'Apakah sudah termasuk kabel?', 'Jawaban satu.'),
            $this->rec(3, 'BRD-0001', 'Lain?', 'Jawaban lain.'),
            $this->rec(5, 'BRD-0001', 'Apakah sudah termasuk kabel?', 'Jawaban dua.'),
        ], $this->products(), []);
        $this->assertSame(['problem', 'new', 'problem'], array_column($conflict, 'status'));
        $this->assertStringContainsString('baris 2, 5 dengan jawaban berbeda', $conflict[0]['message']);

        // Pertanyaan yang sama untuk SKU berbeda bukan duplikat.
        $other = FaqImportAnalyzer::analyze([
            $this->rec(2, 'BRD-0001', 'Apakah ready?', 'Ready.'),
            $this->rec(3, 'BRD-0002', 'Apakah ready?', 'Habis.'),
        ], $this->products(), []);
        $this->assertSame(['new', 'new'], array_column($other, 'status'));
    }

    public function test_identical_answer_for_different_questions_gives_a_warning(): void
    {
        $faqs = $this->faqs(1, [['Pertanyaan lama?', 'Jawaban yang sudah ada.']]);

        $r = FaqImportAnalyzer::analyze([
            $this->rec(2, 'BRD-0001', 'Kenapa port tidak terdeteksi?', 'Cek kabel dan driver.'),
            $this->rec(3, 'BRD-0001', 'Apakah bisa untuk HID?', 'Cek kabel  dan driver.'),
            $this->rec(4, 'BRD-0001', 'Pertanyaan baru?', 'Jawaban yang sudah ada.'),
            $this->rec(5, 'BRD-0001', 'Sendirian?', 'Jawaban unik.'),
            $this->rec(6, 'BRD-0002', 'Kenapa port tidak terdeteksi?', 'Cek kabel dan driver.'),
        ], $this->products(), $faqs);

        $this->assertSame('Jawaban sama persis dengan baris 3 (pertanyaan berbeda)', $r[0]['warning']);
        $this->assertSame('Jawaban sama persis dengan baris 2 (pertanyaan berbeda)', $r[1]['warning']);
        $this->assertSame('Jawaban sama persis dengan FAQ lain milik produk ini', $r[2]['warning']);
        $this->assertNull($r[3]['warning']);
        $this->assertNull($r[4]['warning'], 'produk lain tidak dihitung');
        $this->assertSame(['new', 'new', 'new', 'new', 'new'], array_column($r, 'status'));
    }

    public function test_several_stored_faqs_with_the_same_question_prefer_an_identical_answer(): void
    {
        $faqs = $this->faqs(1, [['Garansi?', 'Satu tahun.'], ['garansi', 'Dua tahun.']]);

        $same = FaqImportAnalyzer::analyze([$this->rec(2, 'BRD-0001', 'Garansi?', 'Dua tahun.')], $this->products(), $faqs);
        $this->assertSame('same', $same[0]['status']);

        $changed = FaqImportAnalyzer::analyze([$this->rec(2, 'BRD-0001', 'Garansi?', 'Tiga tahun.')], $this->products(), $faqs);
        $this->assertSame('changed', $changed[0]['status']);
        $this->assertSame(101, $changed[0]['existing_id'], 'yang pertama (id terkecil) diperbarui');
    }

    public function test_output_text_is_capped_for_oversized_values(): void
    {
        $r = FaqImportAnalyzer::analyze([$this->rec(2, 'BRD-0001', 'Q?', str_repeat('a', 20000))], $this->products(), []);

        $this->assertSame('problem', $r[0]['status']);
        $this->assertSame(5001, mb_strlen($r[0]['answer']));
    }

    public function test_plan_writes_only_rows_whose_status_still_matches_what_the_user_saw(): void
    {
        $records = [
            $this->rec(2, 'BRD-0001', 'Apakah ready?', 'Ready, stok banyak.'),
            $this->rec(3, 'BRD-0001', 'Apakah bisa COD?', 'Bisa kak.'),
            $this->rec(4, 'BRD-0002', 'Apakah bisa COD?', 'Bisa.'),
        ];
        $products = $this->products();

        // Keadaan saat pratinjau: baris 2 berubah; 3 dan 4 baru.
        $at_preview = FaqImportAnalyzer::analyze($records, $products, $this->faqs(1, [['Apakah ready?', 'Ready kak.']]));
        $this->assertSame(['changed', 'new', 'new'], array_column($at_preview, 'status'));

        // Saat Simpan, keadaan sama: semua ditulis.
        $same = FaqImportAnalyzer::plan($at_preview, [3, 4], [2], $products);
        $this->assertSame(0, $same['skipped']);
        $this->assertSame([['product_id' => 1, 'question' => 'Apakah bisa COD?', 'answer' => 'Bisa kak.'], ['product_id' => 2, 'question' => 'Apakah bisa COD?', 'answer' => 'Bisa.']], $same['inserts']);
        $this->assertSame([['id' => 101, 'question' => 'Apakah ready?', 'answer' => 'Ready, stok banyak.']], $same['updates']);

        // Sejak pratinjau: orang lain membuat FAQ COD untuk BRD-0001 (jawaban lain) dan sudah memperbarui "ready".
        $later = $this->faqs(1, [['Apakah ready?', 'Ready, stok banyak.'], ['Apakah bisa COD?', 'Jawaban orang lain.']]);
        $stale = FaqImportAnalyzer::plan(FaqImportAnalyzer::analyze($records, $products, $later), [3, 4], [2], $products);

        $this->assertSame(2, $stale['skipped'], 'baris 2 kini "sama", baris 3 kini "berubah": keduanya tidak ditulis');
        $this->assertSame([['product_id' => 2, 'question' => 'Apakah bisa COD?', 'answer' => 'Bisa.']], $stale['inserts']);
        $this->assertSame([], $stale['updates']);
    }

    public function test_plan_ignores_unknown_same_problem_and_duplicate_lines(): void
    {
        $records = [
            $this->rec(2, 'BRD-0001', 'Q satu?', 'A1.'),
            $this->rec(3, 'XXX-9', 'Q?', 'A.'),
            $this->rec(4, 'BRD-0001', 'Q satu', 'A1.'),
        ];
        $products = $this->products();
        $rows = FaqImportAnalyzer::analyze($records, $products, []);

        $plan = FaqImportAnalyzer::plan($rows, [2, 2, 3, 4, 999], [2, 3], $products);

        $this->assertCount(1, $plan['inserts'], 'baris 2 ditulis sekali walau dikirim dua kali');
        $this->assertSame([], $plan['updates']);
        $this->assertSame(5, $plan['skipped'], '3 (bermasalah), 4 (duplikat), 999 (tidak ada), serta 2 dan 3 yang dikirim sebagai "berubah"');
    }

    public function test_real_world_sample_from_the_faq_file(): void
    {
        $r = FaqImportAnalyzer::analyze([
            $this->rec(2, 'BRD-0001', 'Apakah perlu menginstal driver terlebih dahulu?', 'Untuk Board ini biasanya tidak perlu kak.'),
            $this->rec(3, 'BRD-0001', 'Apakah sudah termasuk kabel?', 'Perbedaan untuk produk tersebut yaitu pada bagian IC serial komunikasinya.'),
            $this->rec(4, 'BRD-0001', 'Apakah produk ini original?', 'Untuk IC yang dipakai adalah IC Original.'),
            $this->rec(5, 'BRD-0001', 'Apakah sudah termasuk kabel?', 'Untuk Produk ini sudah include dengan kabel datanya.'),
            $this->rec(6, 'BRD-0001', 'Kenapa port tidak terdeteksi?', "Kita bantu untuk troubleshoot-nya yakak.\nLangkah Pertama>> Ada kemungkinan driver tidak otomatis terinstal."),
            $this->rec(7, 'BRD-0001', 'Apakah bisa digunakan untuk HID?', "Kita bantu untuk troubleshoot-nya yakak.\nLangkah Pertama>> Ada kemungkinan driver tidak otomatis terinstal."),
        ], $this->products(), []);

        $this->assertSame(['new', 'problem', 'new', 'problem', 'new', 'new'], array_column($r, 'status'));
        $this->assertStringContainsString('baris 3, 5', $r[1]['message']);
        $this->assertStringContainsString('baris 7', (string) $r[4]['warning']);
        $this->assertStringContainsString('baris 6', (string) $r[5]['warning']);
        $this->assertNull($r[0]['warning']);
    }
}
