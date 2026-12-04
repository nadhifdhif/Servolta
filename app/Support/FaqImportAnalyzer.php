<?php

namespace App\Support;

/**
 * Logika murni impor FAQ (tanpa database): mengenali judul kolom, membersihkan teks, dan menentukan status
 * tiap baris terhadap produk dan FAQ yang sudah ada. Aturan panjang sama dengan FaqRequest (pertanyaan 500,
 * jawaban 5.000 karakter) dan dicerminkan di frontend (src/lib/faqImport.js) untuk mode contoh.
 */
final class FaqImportAnalyzer
{
    public const QUESTION_MAX = 500;

    public const ANSWER_MAX = 5000;

    private const SKU_HEADERS = ['sku', 'kode', 'kodesku', 'kodebarang', 'kodeproduk', 'kodeitem'];

    private const QUESTION_HEADERS = ['question', 'pertanyaan', 'tanya'];

    private const ANSWER_HEADERS = ['answer', 'jawaban', 'jawab'];

    private const HEADER_SEARCH_ROWS = 20;

    // ------------------------------------------------------------ pembersihan

    /** Pertanyaan satu baris: spasi berlebih dan karakter lebar-nol dibuang. */
    public static function cleanQuestion(string $value): string
    {
        return SkuImportAnalyzer::cleanText($value);
    }

    /**
     * Jawaban boleh berbaris-baris (format dipertahankan): akhir baris dirapikan, baris kosong berturut-turut
     * dibatasi satu, karakter lebar-nol dibuang, NBSP menjadi spasi, lalu spasi tepi dibuang.
     */
    public static function cleanAnswer(string $value): string
    {
        $value = preg_replace('/[\x{200B}-\x{200D}\x{2060}\x{FEFF}]/u', '', $value) ?? $value;
        $value = preg_replace('/[\x{00A0}]/u', ' ', $value) ?? $value;
        $value = preg_replace('/[\x{2028}\x{2029}]/u', "\n", $value) ?? $value;
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        $value = implode("\n", array_map('rtrim', explode("\n", $value)));
        $value = trim($value);

        return preg_replace("/\n{3,}/", "\n\n", $value) ?? $value;
    }

    /** Kunci pertanyaan: huruf kecil, hanya huruf dan angka ("Garansi nya?" dan "garansi  nya ?" sama). */
    public static function questionKey(string $question): string
    {
        return preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($question)) ?? '';
    }

    /** Kunci jawaban: selisih spasi dan baris baru diabaikan, huruf besar-kecil dibedakan. */
    public static function answerKey(string $answer): string
    {
        return preg_replace('/\s+/u', ' ', trim($answer)) ?? $answer;
    }

    // ------------------------------------------------------------ judul kolom

    /**
     * Mencari baris judul dan kolom SKU, pertanyaan, dan jawaban. Kolom lain (NAME, CROSS, UP, ...) dilaporkan
     * sebagai `ignored` supaya pengguna tahu apa yang tidak ikut diimpor.
     *
     * @param  array<int, array<int, string>>  $rows
     * @return array{header: int, sku: int, question: int, answer: int, ignored: list<string>}
     *
     * @throws SpreadsheetException
     */
    public static function detectColumns(array $rows): array
    {
        $best = null;
        $checked = 0;

        foreach ($rows as $number => $cells) {
            if (++$checked > self::HEADER_SEARCH_ROWS) {
                break;
            }

            $found = ['sku' => null, 'question' => null, 'answer' => null];
            foreach ($cells as $col => $text) {
                $key = preg_replace('/[^a-z0-9]/', '', mb_strtolower(SkuImportAnalyzer::cleanText($text))) ?? '';
                if ($found['sku'] === null && in_array($key, self::SKU_HEADERS, true)) {
                    $found['sku'] = $col;
                } elseif ($found['question'] === null && in_array($key, self::QUESTION_HEADERS, true)) {
                    $found['question'] = $col;
                } elseif ($found['answer'] === null && in_array($key, self::ANSWER_HEADERS, true)) {
                    $found['answer'] = $col;
                }
            }

            $hits = count(array_filter($found, fn ($c) => $c !== null));
            if ($hits === 3) {
                $used = array_values($found);
                $ignored = [];
                foreach ($cells as $col => $text) {
                    $clean = SkuImportAnalyzer::cleanText($text);
                    if ($clean !== '' && ! in_array($col, $used, true)) {
                        $ignored[] = mb_strimwidth($clean, 0, 40, '…');
                    }
                }

                return ['header' => (int) $number, 'sku' => $found['sku'], 'question' => $found['question'], 'answer' => $found['answer'], 'ignored' => $ignored];
            }
            if ($best === null || $hits > $best['hits']) {
                $best = ['hits' => $hits, 'found' => $found, 'cells' => $cells];
            }
        }

        $missing = [];
        foreach (['sku' => '"SKU"', 'question' => '"Pertanyaan" (QUESTION)', 'answer' => '"Jawaban" (ANSWER)'] as $key => $label) {
            if ($best === null || $best['found'][$key] === null) {
                $missing[] = $label;
            }
        }
        $first = $rows === [] ? [] : array_map(SkuImportAnalyzer::cleanText(...), reset($rows));
        $seen = array_filter($first, fn ($h) => $h !== '');
        $read = $seen === [] ? '' : ' Judul yang terbaca di baris pertama: '.implode(', ', array_map(fn ($h) => '"'.mb_strimwidth($h, 0, 30, '…').'"', array_slice($seen, 0, 7))).'.';

        throw new SpreadsheetException('Kolom '.implode(', ', $missing).' tidak ditemukan.'.$read.' Judul yang dibutuhkan: SKU, QUESTION, dan ANSWER.');
    }

    /**
     * Baris data di bawah judul; baris yang SKU, pertanyaan, dan jawabannya kosong semua dilewati.
     *
     * @param  array<int, array<int, string>>  $rows
     * @param  array{header: int, sku: int, question: int, answer: int}  $columns
     * @return list<array{line: int, sku: string, question: string, answer: string}>
     */
    public static function extractRecords(array $rows, array $columns): array
    {
        $records = [];
        foreach ($rows as $number => $cells) {
            if ($number <= $columns['header']) {
                continue;
            }
            $sku = SkuImportAnalyzer::cleanSku($cells[$columns['sku']] ?? '');
            $question = self::cleanQuestion($cells[$columns['question']] ?? '');
            $answer = self::cleanAnswer($cells[$columns['answer']] ?? '');
            if ($sku === '' && $question === '' && $answer === '') {
                continue;
            }
            $records[] = ['line' => (int) $number, 'sku' => $sku, 'question' => $question, 'answer' => $answer];
        }

        return $records;
    }

    // ----------------------------------------------------------------- analisis

    /**
     * Menentukan status tiap baris.
     *
     * @param  list<array{line: int, sku: string, question: string, answer: string}>  $records
     * @param  array<string, array{id: int, name: string}>  $products  kunci = SKU huruf besar
     * @param  array<int, list<array{id: int, question: string, answer: string}>>  $faqs  FAQ tersimpan per id produk
     * @return list<array{line: int, sku: string, product_name: string|null, question: string, answer: string, status: string, selected: bool, existing_id: int|null, existing_answer: string|null, message: string|null, warning: string|null}>
     */
    public static function analyze(array $records, array $products, array $faqs): array
    {
        // 1) Pemeriksaan bentuk tiap baris + kunci.
        $checked = [];
        foreach ($records as $i => $record) {
            $problem = self::fieldProblem($record, $products);
            $checked[$i] = [
                'problem' => $problem,
                'qkey' => $problem === null ? self::questionKey($record['question']) : '',
                'akey' => self::answerKey($record['answer']),
            ];
            if ($problem === null && $checked[$i]['qkey'] === '') {
                $checked[$i]['problem'] = 'Pertanyaan tidak berisi huruf atau angka.';
            }
        }

        // 2) Kemunculan (SKU + pertanyaan) dan (SKU + jawaban) di berkas, hanya dari baris yang sah.
        $byQuestion = [];
        $byAnswer = [];
        foreach ($records as $i => $record) {
            if ($checked[$i]['problem'] !== null) {
                continue;
            }
            $byQuestion[$record['sku'].'|'.$checked[$i]['qkey']][] = $i;
            $byAnswer[$record['sku'].'|'.$checked[$i]['akey']][] = $i;
        }

        // 3) FAQ tersimpan, diindeks per produk.
        $stored = [];
        foreach ($faqs as $productId => $list) {
            foreach ($list as $faq) {
                $stored[$productId]['q'][self::questionKey($faq['question'])][] = $faq;
                $stored[$productId]['a'][self::answerKey($faq['answer'])][] = $faq;
            }
        }

        // 4) Status per baris.
        $results = [];
        $firstOfGroup = [];
        foreach ($records as $i => $record) {
            $sku = $record['sku'];
            $product = $products[$sku] ?? null;
            $base = [
                'line' => $record['line'],
                'sku' => mb_substr($sku, 0, 255),
                'product_name' => $product['name'] ?? null,
                'question' => mb_substr($record['question'], 0, self::QUESTION_MAX + 1),
                'answer' => mb_substr($record['answer'], 0, self::ANSWER_MAX + 1),
                'selected' => false,
                'existing_id' => null,
                'existing_answer' => null,
                'message' => null,
                'warning' => null,
            ];

            if ($checked[$i]['problem'] !== null) {
                $results[] = ['status' => 'problem', 'message' => $checked[$i]['problem']] + $base;

                continue;
            }

            $group = $byQuestion[$sku.'|'.$checked[$i]['qkey']];
            if (count($group) > 1) {
                $answers = array_unique(array_map(fn ($j) => $checked[$j]['akey'], $group));
                if (count($answers) > 1) {
                    $lines = array_map(fn ($j) => $records[$j]['line'], $group);
                    $shown = implode(', ', array_slice($lines, 0, 5)).(count($lines) > 5 ? ', …' : '');
                    $results[] = ['status' => 'problem', 'message' => 'Pertanyaan yang sama muncul di baris '.$shown.' dengan jawaban berbeda.'] + $base;

                    continue;
                }
                if (isset($firstOfGroup[$sku.'|'.$checked[$i]['qkey']])) {
                    $results[] = ['status' => 'same', 'message' => 'Duplikat dalam berkas (sama dengan baris '.$firstOfGroup[$sku.'|'.$checked[$i]['qkey']].'), dilewati.'] + $base;

                    continue;
                }
                $firstOfGroup[$sku.'|'.$checked[$i]['qkey']] = $record['line'];
            }

            $productId = $product['id'];
            $sameQuestion = $stored[$productId]['q'][$checked[$i]['qkey']] ?? [];

            if ($sameQuestion === []) {
                $results[] = [
                    'status' => 'new',
                    'selected' => true,
                    'warning' => self::warning($i, $sku, $productId, $checked, $records, $byAnswer, $stored),
                ] + $base;

                continue;
            }

            foreach ($sameQuestion as $faq) {
                if (self::answerKey($faq['answer']) === $checked[$i]['akey']) {
                    $results[] = ['status' => 'same', 'existing_id' => $faq['id']] + $base;

                    continue 2;
                }
            }

            $results[] = [
                'status' => 'changed',
                'existing_id' => $sameQuestion[0]['id'],
                'existing_answer' => mb_substr($sameQuestion[0]['answer'], 0, self::ANSWER_MAX + 1),
                'message' => 'Jawaban berbeda dari yang tersimpan.',
                'warning' => self::warning($i, $sku, $productId, $checked, $records, $byAnswer, $stored),
            ] + $base;
        }

        return $results;
    }

    /**
     * Rencana penulisan dari baris yang dipilih pengguna. `$rows` adalah hasil analyze() terhadap isi database
     * SAAT INI (bukan saat pratinjau): baris hanya ditulis bila statusnya masih sama dengan yang dilihat
     * pengguna ("baru" untuk daftar baru, "berubah" untuk daftar berubah). Sisanya dilewati, jadi pekerjaan
     * orang lain sejak pratinjau tidak ditimpa.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<int>  $newLines
     * @param  list<int>  $changedLines
     * @param  array<string, array{id: int, name: string}>  $products
     * @return array{inserts: list<array{product_id: int, question: string, answer: string}>, updates: list<array{id: int, question: string, answer: string}>, skipped: int}
     */
    public static function plan(array $rows, array $newLines, array $changedLines, array $products): array
    {
        $byLine = [];
        foreach ($rows as $row) {
            $byLine[$row['line']] = $row;
        }

        $inserts = [];
        $updates = [];
        $skipped = 0;

        foreach (array_values(array_unique($newLines)) as $line) {
            $row = $byLine[$line] ?? null;
            if ($row === null || $row['status'] !== 'new') {
                $skipped++;

                continue;
            }
            $inserts[] = ['product_id' => $products[$row['sku']]['id'], 'question' => $row['question'], 'answer' => $row['answer']];
        }

        foreach (array_values(array_unique($changedLines)) as $line) {
            $row = $byLine[$line] ?? null;
            if ($row === null || $row['status'] !== 'changed') {
                $skipped++;

                continue;
            }
            $updates[] = ['id' => $row['existing_id'], 'question' => $row['question'], 'answer' => $row['answer']];
        }

        return ['inserts' => $inserts, 'updates' => $updates, 'skipped' => $skipped];
    }

    /**
     * @param  array{line: int, sku: string, question: string, answer: string}  $record
     * @param  array<string, array{id: int, name: string}>  $products
     */
    private static function fieldProblem(array $record, array $products): ?string
    {
        if ($record['sku'] === '') {
            return 'SKU kosong.';
        }
        if ($record['question'] === '') {
            return 'Pertanyaan kosong.';
        }
        if ($record['answer'] === '') {
            return 'Jawaban kosong.';
        }
        if (! isset($products[$record['sku']])) {
            return 'SKU tidak terdaftar. Tambahkan produknya dulu lewat Impor SKU.';
        }
        if (mb_strlen($record['question']) > self::QUESTION_MAX) {
            return 'Pertanyaan lebih dari '.self::QUESTION_MAX.' karakter.';
        }
        if (mb_strlen($record['answer']) > self::ANSWER_MAX) {
            return 'Jawaban lebih dari '.number_format(self::ANSWER_MAX, 0, ',', '.').' karakter.';
        }

        return null;
    }

    /**
     * Peringatan (bukan penolakan): jawaban persis sama dengan jawaban lain untuk pertanyaan yang berbeda,
     * di berkas yang sama atau di FAQ tersimpan milik produk itu. Biasanya tanda salah salin.
     *
     * @param  array<int, array{problem: string|null, qkey: string, akey: string}>  $checked
     * @param  list<array{line: int, sku: string, question: string, answer: string}>  $records
     * @param  array<string, list<int>>  $byAnswer
     * @param  array<int, array<string, array<string, list<array{id: int, question: string, answer: string}>>>>  $stored
     */
    private static function warning(int $i, string $sku, int $productId, array $checked, array $records, array $byAnswer, array $stored): ?string
    {
        $notes = [];
        $akey = $checked[$i]['akey'];
        $qkey = $checked[$i]['qkey'];

        $otherLines = [];
        foreach ($byAnswer[$sku.'|'.$akey] ?? [] as $j) {
            if ($j !== $i && $checked[$j]['qkey'] !== $qkey) {
                $otherLines[] = $records[$j]['line'];
            }
        }
        if ($otherLines !== []) {
            $notes[] = 'Jawaban sama persis dengan baris '.implode(', ', array_slice($otherLines, 0, 3)).' (pertanyaan berbeda)';
        }

        foreach ($stored[$productId]['a'][$akey] ?? [] as $faq) {
            if (self::questionKey($faq['question']) !== $qkey) {
                $notes[] = 'Jawaban sama persis dengan FAQ lain milik produk ini';
                break;
            }
        }

        return $notes === [] ? null : mb_strimwidth(implode('; ', $notes), 0, 250, '…');
    }
}
