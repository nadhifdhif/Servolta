<?php

namespace App\Services;

use App\Models\ImportBatch;
use App\Models\ImportRow;
use App\Models\Product;
use App\Models\User;
use App\Support\ImportStateException;
use App\Support\SkuImportAnalyzer;
use App\Support\SpreadsheetException;
use App\Support\SpreadsheetReader;
use Illuminate\Support\Facades\DB;

/**
 * Impor SKU dari Excel/CSV dalam dua tahap: analyze() membaca berkas dan menyimpan pratinjau ke tabel
 * penampung (belum menyentuh tabel products); commit() menulis baris yang dipilih ke products.
 */
final class SkuImportService
{
    /** Baris per INSERT penampung: 10 kolom x 80 = 800 parameter (di bawah batas lama SQLite, 999). */
    private const INSERT_CHUNK = 80;

    /** Baris per kelompok saat simpan: INSERT produk memakai 5 kolom x 150 = 750 parameter. */
    private const COMMIT_CHUNK = 150;

    /**
     * @throws SpreadsheetException bila berkas tidak bisa dibaca atau tidak sesuai
     */
    public function analyze(string $path, string $originalName, User $user): ImportBatch
    {
        $max = (int) config('servolta.import_max_rows', 5000);
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        // Longgar +50 untuk baris judul/catatan di atas tabel; batas sebenarnya dicek pada baris data di bawah.
        $rows = SpreadsheetReader::read($path, $extension, $max + 50);
        $columns = SkuImportAnalyzer::detectColumns($rows);
        $records = SkuImportAnalyzer::extractRecords($rows, $columns);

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

        $results = SkuImportAnalyzer::analyze($records, $this->existingProducts());

        return DB::transaction(function () use ($results, $originalName, $user) {
            $batch = ImportBatch::query()->create([
                'user_id' => $user->id,
                'kind' => 'sku',
                'filename' => $this->safeName($originalName),
                'status' => ImportBatch::PREVIEW,
                'total_rows' => count($results),
            ]);

            foreach (array_chunk($results, self::INSERT_CHUNK) as $chunk) {
                ImportRow::query()->insert(array_map(fn (array $row) => ['import_batch_id' => $batch->id] + $row, $chunk));
            }

            return $batch;
        });
    }

    /**
     * Menandai baris sebagai dipilih / tidak. Hanya baris baru dan berubah yang bisa dipilih.
     *
     * @param  list<int>|null  $ids
     * @param  string|null  $status  'new' | 'changed' | 'all'
     *
     * @throws ImportStateException
     */
    public function select(ImportBatch $batch, bool $selected, ?array $ids, ?string $status): int
    {
        $this->assertOpen($batch);

        $query = $batch->rows()->whereIn('status', [ImportRow::NEW, ImportRow::CHANGED]);
        if ($ids !== null) {
            $query->whereIn('id', $ids);
        }
        if ($status !== null && $status !== 'all') {
            $query->where('status', $status);
        }

        return $query->update(['selected' => $selected]);
    }

    /**
     * Menulis baris yang dipilih ke products dalam satu transaksi. Setiap baris diperiksa ulang terhadap
     * isi database saat ini (data bisa berubah sejak pratinjau): yang sudah tidak cocok dilewati.
     *
     * @throws ImportStateException
     */
    public function commit(ImportBatch $batch): ImportBatch
    {
        return DB::transaction(function () use ($batch) {
            // Dikunci agar dua klik "Simpan" bersamaan tidak menulis dua kali.
            $locked = ImportBatch::query()->lockForUpdate()->findOrFail($batch->id);
            $this->assertOpen($locked);

            $selected = fn () => $locked->rows()
                ->where('selected', true)
                ->whereIn('status', [ImportRow::NEW, ImportRow::CHANGED]);

            if ($selected()->doesntExist()) {
                throw new ImportStateException('Belum ada baris yang dipilih.', 422);
            }

            $created = $updated = $skipped = 0;
            $now = now();

            $selected()->chunkById(self::COMMIT_CHUNK, function ($rows) use (&$created, &$updated, &$skipped, $now) {
                $skus = $rows->pluck('sku')->map(fn ($sku) => strtoupper($sku))->all();
                $found = Product::query()
                    ->whereRaw('UPPER(sku) in ('.implode(',', array_fill(0, count($skus), '?')).')', $skus)
                    ->get(['id', 'sku', 'name'])
                    ->keyBy(fn (Product $product) => strtoupper($product->sku));

                $toInsert = [];
                foreach ($rows as $row) {
                    $product = $found->get(strtoupper($row->sku));

                    if ($row->status === ImportRow::NEW) {
                        if ($product !== null) {
                            $skipped++; // SKU ini baru dibuat orang lain sejak pratinjau

                            continue;
                        }
                        $toInsert[] = ['sku' => $row->sku, 'name' => $row->name, 'specs' => null, 'created_at' => $now, 'updated_at' => $now];

                        continue;
                    }

                    // Baris "berubah": perbarui nama hanya bila produknya masih ada dan namanya memang masih berbeda.
                    if ($product === null || SkuImportAnalyzer::cleanText($product->name) === $row->name) {
                        $skipped++;

                        continue;
                    }
                    Product::query()->whereKey($product->id)->update(['name' => $row->name, 'updated_at' => $now]);
                    $updated++;
                }

                if ($toInsert !== []) {
                    // INSERT ... ON CONFLICT DO NOTHING: dua impor yang berpacu tidak membuat galat transaksi.
                    $inserted = DB::table('products')->insertOrIgnore($toInsert);
                    $created += $inserted;
                    $skipped += count($toInsert) - $inserted;
                }
            });

            $locked->update([
                'status' => ImportBatch::COMMITTED,
                'committed_at' => $now,
                'result' => ['created' => $created, 'updated' => $updated, 'skipped' => $skipped],
            ]);

            return $locked->refresh();
        });
    }

    /**
     * Membatalkan pratinjau: baris penampung dibuang, produk tidak disentuh.
     *
     * @throws ImportStateException
     */
    public function discard(ImportBatch $batch): void
    {
        DB::transaction(function () use ($batch) {
            $locked = ImportBatch::query()->lockForUpdate()->findOrFail($batch->id);
            if (! $locked->isPreview()) {
                throw new ImportStateException($locked->status === ImportBatch::COMMITTED
                    ? 'Impor yang sudah disimpan tidak bisa dibatalkan.'
                    : 'Impor ini sudah dibatalkan.');
            }

            $locked->rows()->delete();
            $locked->update(['status' => ImportBatch::DISCARDED]);
        });
    }

    /** Pratinjau hanya boleh diubah/disimpan selagi berstatus preview dan belum kedaluwarsa. */
    private function assertOpen(ImportBatch $batch): void
    {
        if ($batch->status === ImportBatch::COMMITTED) {
            throw new ImportStateException('Impor ini sudah disimpan.');
        }
        if ($batch->status === ImportBatch::DISCARDED) {
            throw new ImportStateException('Impor ini sudah dibatalkan.');
        }
        if ($batch->isExpired()) {
            throw new ImportStateException('Pratinjau sudah kedaluwarsa (lebih dari '.config('servolta.import_preview_hours', 24).' jam). Unggah ulang berkasnya.');
        }
    }

    /**
     * Semua produk yang ada: kunci = SKU huruf besar.
     *
     * @return array<string, array{id: int, name: string}>
     */
    private function existingProducts(): array
    {
        $existing = [];
        foreach (Product::query()->get(['id', 'sku', 'name']) as $product) {
            $existing[strtoupper($product->sku)] = ['id' => $product->id, 'name' => $product->name];
        }

        return $existing;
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
