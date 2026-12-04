<?php

namespace App\Services;

use App\Models\Faq;
use App\Models\Product;
use App\Support\FaqImportAnalyzer;
use App\Support\ImportStateException;
use App\Support\SpreadsheetException;
use App\Support\SpreadsheetReader;
use Illuminate\Support\Facades\DB;

/**
 * Impor FAQ dari Excel/CSV TANPA penyimpanan di server: berkas dibaca dan dianalisis pada setiap permintaan,
 * lalu dilepas dari memori. Tidak ada tabel penampung.
 *
 *   preview(): membaca + menganalisis berkas, mengembalikan semua baris. Tidak menulis apa pun.
 *   commit():  membaca berkas YANG SAMA lagi, menganalisis ulang terhadap isi database saat itu, lalu
 *              menulis hanya baris terpilih yang statusnya masih sama dengan yang dilihat pengguna.
 *              Data baris dari browser tidak pernah dipercaya; hanya nomor baris yang dipilih.
 */
final class FaqImportService
{
    /** Parameter per query pencarian (di bawah batas lama SQLite, 999). */
    private const LOOKUP_CHUNK = 400;

    /** Baris per INSERT faqs: 5 kolom x 100 = 500 parameter. */
    private const INSERT_CHUNK = 100;

    /**
     * @return array{filename: string, total_rows: int, counts: array<string, int>, warnings: int, ignored_columns: list<string>, rows: list<array<string, mixed>>}
     *
     * @throws SpreadsheetException
     */
    public function preview(string $path, string $originalName): array
    {
        ['records' => $records, 'ignored' => $ignored] = $this->read($path, $originalName);

        $products = $this->products($records);
        $rows = FaqImportAnalyzer::analyze($records, $products, $this->faqs($products));

        $counts = ['new' => 0, 'same' => 0, 'changed' => 0, 'problem' => 0];
        $warnings = 0;
        foreach ($rows as $row) {
            $counts[$row['status']]++;
            if ($row['warning'] !== null) {
                $warnings++;
            }
        }

        return [
            'filename' => $this->safeName($originalName),
            'total_rows' => count($rows),
            'counts' => $counts,
            'warnings' => $warnings,
            'ignored_columns' => $ignored,
            'rows' => $rows,
        ];
    }

    /**
     * @param  list<int>  $newLines  nomor baris (di spreadsheet) yang dilihat pengguna sebagai "baru" dan dipilih
     * @param  list<int>  $changedLines  idem untuk "berubah"
     * @return array{created: int, updated: int, skipped: int}
     *
     * @throws SpreadsheetException
     * @throws ImportStateException
     */
    public function commit(string $path, string $originalName, array $newLines, array $changedLines): array
    {
        $newLines = array_values(array_unique(array_map('intval', $newLines)));
        $changedLines = array_values(array_unique(array_map('intval', $changedLines)));

        if ($newLines === [] && $changedLines === []) {
            throw new ImportStateException('Belum ada baris yang dipilih.', 422);
        }

        ['records' => $records] = $this->read($path, $originalName);

        return DB::transaction(function () use ($records, $newLines, $changedLines) {
            // Produk yang disentuh dikunci supaya dua penyimpanan bersamaan tidak menulis ganda.
            $products = $this->products($records, lock: true);
            $rows = FaqImportAnalyzer::analyze($records, $products, $this->faqs($products));

            // Baris mana yang boleh ditulis diputuskan oleh FaqImportAnalyzer::plan (murni, ada tesnya).
            $plan = FaqImportAnalyzer::plan($rows, $newLines, $changedLines, $products);
            $now = now();

            foreach ($plan['updates'] as $update) {
                Faq::query()->whereKey($update['id'])->update([
                    'question' => $update['question'],
                    'answer' => $update['answer'],
                    'updated_at' => $now,
                ]);
            }

            $inserts = array_map(fn (array $insert) => $insert + ['created_at' => $now, 'updated_at' => $now], $plan['inserts']);
            foreach (array_chunk($inserts, self::INSERT_CHUNK) as $chunk) {
                DB::table('faqs')->insert($chunk);
            }

            return [
                'created' => count($plan['inserts']),
                'updated' => count($plan['updates']),
                'skipped' => $plan['skipped'],
            ];
        });
    }

    /**
     * @return array{records: list<array{line: int, sku: string, question: string, answer: string}>, ignored: list<string>}
     *
     * @throws SpreadsheetException
     */
    private function read(string $path, string $originalName): array
    {
        $max = (int) config('servolta.import_max_rows', 5000);
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        // Longgar +50 untuk baris judul/catatan di atas tabel; batas sebenarnya dicek pada baris data.
        $rows = SpreadsheetReader::read($path, $extension, $max + 50);
        $columns = FaqImportAnalyzer::detectColumns($rows);
        $records = FaqImportAnalyzer::extractRecords($rows, $columns);

        if ($records === []) {
            throw new SpreadsheetException('Tidak ada baris data di bawah judul kolom.');
        }
        if (count($records) > $max) {
            throw new SpreadsheetException(sprintf(
                'Berkas berisi %s baris data; batas per impor %s baris. Bagi menjadi beberapa berkas.',
                number_format(count($records), 0, ',', '.'),
                number_format($max, 0, ',', '.'),
            ));
        }

        return ['records' => $records, 'ignored' => $columns['ignored']];
    }

    /**
     * Produk yang dirujuk berkas: kunci = SKU huruf besar.
     *
     * @param  list<array{sku: string}>  $records
     * @return array<string, array{id: int, name: string}>
     */
    private function products(array $records, bool $lock = false): array
    {
        $skus = [];
        foreach ($records as $record) {
            if ($record['sku'] !== '') {
                $skus[$record['sku']] = true;
            }
        }

        $found = [];
        foreach (array_chunk(array_keys($skus), self::LOOKUP_CHUNK) as $chunk) {
            $chunk = array_map('strval', $chunk);
            $query = Product::query()->whereRaw('UPPER(sku) in ('.implode(',', array_fill(0, count($chunk), '?')).')', $chunk);
            foreach ($query->get(['id', 'sku', 'name']) as $product) {
                $found[strtoupper($product->sku)] = ['id' => $product->id, 'name' => $product->name];
            }
        }

        if ($lock && $found !== []) {
            $ids = array_column($found, 'id');
            sort($ids);
            foreach (array_chunk($ids, self::LOOKUP_CHUNK) as $chunk) {
                Product::query()->whereIn('id', $chunk)->orderBy('id')->lockForUpdate()->get(['id']);
            }
        }

        return $found;
    }

    /**
     * FAQ tersimpan milik produk-produk itu, per id produk.
     *
     * @param  array<string, array{id: int, name: string}>  $products
     * @return array<int, list<array{id: int, question: string, answer: string}>>
     */
    private function faqs(array $products): array
    {
        $byProduct = [];
        foreach (array_chunk(array_column($products, 'id'), self::LOOKUP_CHUNK) as $chunk) {
            foreach (Faq::query()->whereIn('product_id', $chunk)->orderBy('id')->get(['id', 'product_id', 'question', 'answer']) as $faq) {
                $byProduct[$faq->product_id][] = ['id' => $faq->id, 'question' => $faq->question, 'answer' => $faq->answer];
            }
        }

        return $byProduct;
    }

    /** Nama berkas untuk ditampilkan: tanpa jalur dan karakter kontrol, maksimal 255 karakter. */
    private function safeName(string $name): string
    {
        $base = basename(str_replace('\\', '/', $name));
        $clean = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $base);
        $clean = trim($clean ?? '');

        return $clean === '' ? 'berkas' : mb_substr($clean, 0, 255);
    }
}
