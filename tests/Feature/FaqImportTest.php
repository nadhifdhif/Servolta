<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Faq;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\XlsxBuilder;
use Tests\TestCase;

/** Impor FAQ tanpa penyimpanan di server. Membutuhkan ekstensi zip PHP (pembaca .xlsx). */
class FaqImportTest extends TestCase
{
    use RefreshDatabase;

    private Product $a;

    private Product $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = Product::query()->create(['sku' => 'BRD-0001', 'name' => 'Arduino Mega']);
        $this->b = Product::query()->create(['sku' => 'BRD-0002', 'name' => 'Arduino Uno']);
        $this->a->faqs()->create(['question' => 'Berapa garansinya?', 'answer' => '1 tahun.']);
        $this->a->faqs()->create(['question' => 'Apakah ready?', 'answer' => 'Ready kak.']);
    }

    private function actAs(UserRole $role): User
    {
        $user = User::factory()->create(['role' => $role]);
        $this->actingAs($user, 'sanctum');

        return $user;
    }

    /** @param array<int, array<int|string, string|int|float|null>> $rows */
    private function xlsx(array $rows, string $name = 'faq.xlsx', array $options = []): UploadedFile
    {
        $path = XlsxBuilder::make($rows, $options);
        $file = UploadedFile::fake()->createWithContent($name, (string) file_get_contents($path));
        @unlink($path);

        return $file;
    }

    private function csv(string $content, string $name = 'faq.csv'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $content);
    }

    private function preview(UploadedFile $file)
    {
        return $this->post('/api/faq-imports/preview', ['file' => $file], ['Accept' => 'application/json']);
    }

    private function commit(UploadedFile $file, array $new = [], array $changed = [])
    {
        return $this->post('/api/faq-imports/commit', ['file' => $file, 'new' => $new, 'changed' => $changed], ['Accept' => 'application/json']);
    }

    /**
     * Baris 2 sama, 3 berubah, 4 dan 5 baru, 6 dan 7 bermasalah, 8 duplikat persis dari baris 4 (sama).
     *
     * @return array<int, array<int, string>>
     */
    private function sample(): array
    {
        return [
            ['SKU', 'QUESTION', 'ANSWER'],
            ['BRD-0001', 'berapa  garansinya ?', '1 tahun.'],
            ['BRD-0001', 'Apakah ready?', 'Ready, stok banyak.'],
            ['BRD-0001', 'Apakah bisa COD?', 'Bisa kak.'],
            ['BRD-0002', 'Apakah bisa COD?', 'Bisa.'],
            ['XXX-9', 'Q?', 'A.'],
            ['BRD-0001', 'Kosong?', ''],
            ['brd-0001', 'APAKAH BISA COD', 'Bisa kak.'],
        ];
    }

    // ------------------------------------------------------------- akses

    public function test_guest_is_rejected(): void
    {
        $this->post('/api/faq-imports/preview', [], ['Accept' => 'application/json'])->assertUnauthorized();
        $this->post('/api/faq-imports/commit', [], ['Accept' => 'application/json'])->assertUnauthorized();
    }

    public function test_intern_cannot_use_the_import(): void
    {
        $this->actAs(UserRole::Intern);

        $this->preview($this->xlsx($this->sample()))->assertForbidden()
            ->assertJsonPath('message', 'Role Anda tidak boleh mengubah FAQ.');
        $this->commit($this->xlsx($this->sample()), [4])->assertForbidden();

        $this->assertDatabaseCount('faqs', 2);
    }

    public function test_staff_spv_and_admin_can_use_it(): void
    {
        foreach ([UserRole::Staff, UserRole::Spv, UserRole::Admin] as $role) {
            $this->actAs($role);
            $this->preview($this->xlsx($this->sample()))->assertOk();
        }
    }

    // --------------------------------------------------------- pratinjau

    public function test_preview_analyses_the_file_without_writing_anything(): void
    {
        $this->actAs(UserRole::Staff);
        $tables = Schema::getTableListing();

        $response = $this->preview($this->xlsx($this->sample(), 'FAQ master 2026.xlsx'))
            ->assertOk()
            ->assertJsonStructure(['data' => [
                'filename', 'total_rows', 'counts' => ['new', 'same', 'changed', 'problem'], 'warnings', 'ignored_columns',
                'rows' => [['line', 'sku', 'product_name', 'question', 'answer', 'status', 'selected', 'existing_id', 'existing_answer', 'message', 'warning']],
            ]])
            ->assertJsonPath('data.filename', 'FAQ master 2026.xlsx')
            ->assertJsonPath('data.total_rows', 7)
            ->assertJsonPath('data.counts', ['new' => 2, 'same' => 2, 'changed' => 1, 'problem' => 2])
            ->assertJsonPath('data.warnings', 0)
            ->assertJsonPath('data.ignored_columns', []);

        $this->assertDatabaseCount('faqs', 2);
        $this->assertSame($tables, Schema::getTableListing(), 'tidak ada tabel penampung');
        $this->assertSame('Ready kak.', Faq::query()->where('question', 'Apakah ready?')->value('answer'));

        $rows = collect($response->json('data.rows'))->keyBy('line');
        $this->assertSame([2, 3, 4, 5, 6, 7, 8], $rows->keys()->all());
        $this->assertSame(['same', 'changed', 'new', 'new', 'problem', 'problem', 'same'], $rows->pluck('status')->values()->all());
        $this->assertFalse($rows[2]['selected']);
        $this->assertFalse($rows[3]['selected'], 'perubahan jawaban tidak dipilih otomatis');
        $this->assertSame('Ready kak.', $rows[3]['existing_answer']);
        $this->assertSame('Ready, stok banyak.', $rows[3]['answer']);
        $this->assertTrue($rows[4]['selected']);
        $this->assertSame('Arduino Mega', $rows[4]['product_name']);
        $this->assertSame('SKU tidak terdaftar. Tambahkan produknya dulu lewat Impor SKU.', $rows[6]['message']);
        $this->assertSame('Jawaban kosong.', $rows[7]['message']);
        $this->assertStringContainsString('baris 4', $rows[8]['message']);
    }

    public function test_columns_that_are_not_imported_are_reported(): void
    {
        $this->actAs(UserRole::Staff);

        $this->preview($this->xlsx([
            ['SKU', 'NAME', 'QUESTION', 'ANSWER', 'CROSS', 'UP', 'SUGGEST NAME'],
            ['BRD-0001', 'Arduino', 'Apakah bisa COD?', 'Bisa.', 'BRD-0002', null, 'ARDUINO UNO'],
        ]))
            ->assertOk()
            ->assertJsonPath('data.ignored_columns', ['NAME', 'CROSS', 'UP', 'SUGGEST NAME'])
            ->assertJsonPath('data.counts.new', 1);
    }

    public function test_multiline_answers_keep_their_line_breaks_in_xlsx_and_csv(): void
    {
        $this->actAs(UserRole::Staff);

        $fromXlsx = $this->preview($this->xlsx([
            ['SKU', 'QUESTION', 'ANSWER'],
            ['BRD-0001', 'Cara reset?', "Langkah 1  \r\nLangkah 2\r\n\r\n\r\nLangkah 3"],
        ]))->assertOk()->json('data.rows.0.answer');
        $this->assertSame("Langkah 1\nLangkah 2\n\nLangkah 3", $fromXlsx);

        $fromCsv = $this->preview($this->csv("SKU;QUESTION;ANSWER\nBRD-0001;Cara reset?;\"Langkah 1\nLangkah 2\"\n"))
            ->assertOk()->json('data.rows.0.answer');
        $this->assertSame("Langkah 1\nLangkah 2", $fromCsv);
    }

    public function test_indonesian_headers_and_title_rows_are_understood(): void
    {
        $this->actAs(UserRole::Staff);

        $this->preview($this->xlsx([
            ['Laporan FAQ 2026'],
            [],
            ['Jawaban', 'Kode Barang', 'Pertanyaan'],
            ['Bisa.', 'BRD-0001', 'Apakah bisa COD?'],
        ]))
            ->assertOk()
            ->assertJsonPath('data.rows.0.line', 4)
            ->assertJsonPath('data.rows.0.status', 'new');
    }

    public function test_identical_answers_for_different_questions_raise_a_warning(): void
    {
        $this->actAs(UserRole::Staff);

        $response = $this->preview($this->xlsx([
            ['SKU', 'QUESTION', 'ANSWER'],
            ['BRD-0001', 'Kenapa port tidak terdeteksi?', "Cek kabel.\nCek driver."],
            ['BRD-0001', 'Apakah bisa digunakan untuk HID?', "Cek kabel.\nCek driver."],
            ['BRD-0002', 'Kenapa port tidak terdeteksi?', "Cek kabel.\nCek driver."],
        ]))->assertOk()->assertJsonPath('data.warnings', 2)->assertJsonPath('data.counts.new', 3);

        $this->assertSame('Jawaban sama persis dengan baris 3 (pertanyaan berbeda)', $response->json('data.rows.0.warning'));
        $this->assertSame('Jawaban sama persis dengan baris 2 (pertanyaan berbeda)', $response->json('data.rows.1.warning'));
        $this->assertNull($response->json('data.rows.2.warning'));
    }

    public function test_conflicting_duplicates_are_blocked(): void
    {
        $this->actAs(UserRole::Staff);

        $response = $this->preview($this->xlsx([
            ['SKU', 'QUESTION', 'ANSWER'],
            ['BRD-0001', 'Apakah sudah termasuk kabel?', 'Jawaban satu.'],
            ['BRD-0001', 'Lain?', 'Jawaban lain.'],
            ['BRD-0001', 'Apakah sudah termasuk kabel?', 'Jawaban dua.'],
        ]))->assertOk()->assertJsonPath('data.counts', ['new' => 1, 'same' => 0, 'changed' => 0, 'problem' => 2]);

        $this->assertStringContainsString('baris 2, 4 dengan jawaban berbeda', $response->json('data.rows.0.message'));
    }

    // ---------------------------------------------------- berkas ditolak

    public function test_upload_validation_errors_are_reported_on_the_file_field(): void
    {
        $this->actAs(UserRole::Staff);

        $this->post('/api/faq-imports/preview', [], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('errors.file.0', 'Pilih berkas .xlsx atau .csv terlebih dahulu.');
        $this->preview(UploadedFile::fake()->createWithContent('faq.pdf', '%PDF-1.4'))
            ->assertStatus(422)->assertJsonPath('errors.file.0', 'Format berkas harus .xlsx atau .csv.');
        $this->preview(UploadedFile::fake()->createWithContent('rusak.xlsx', 'bukan zip'))
            ->assertStatus(422)->assertJsonPath('errors.file.0', 'Berkas bukan .xlsx yang valid atau rusak.');
    }

    public function test_missing_columns_are_named(): void
    {
        $this->actAs(UserRole::Staff);

        $this->preview($this->xlsx([['SKU', 'QUESTION'], ['BRD-0001', 'Q?']]))
            ->assertStatus(422)
            ->assertJsonPath('errors.file.0', fn ($m) => str_contains($m, '"Jawaban" (ANSWER) tidak ditemukan') && str_contains($m, '"QUESTION"'));

        $this->preview($this->xlsx([['SKU', 'QUESTION', 'ANSWER']]))
            ->assertStatus(422)->assertJsonPath('errors.file.0', 'Tidak ada baris data di bawah judul kolom.');
    }

    public function test_the_row_limit_is_enforced(): void
    {
        $this->actAs(UserRole::Staff);
        config(['servolta.import_max_rows' => 3]);

        $rows = [['SKU', 'QUESTION', 'ANSWER'], ['BRD-0001', 'Q1?', 'A1'], ['BRD-0001', 'Q2?', 'A2'], ['BRD-0001', 'Q3?', 'A3']];
        $this->preview($this->xlsx($rows))->assertOk();

        $rows[] = ['BRD-0001', 'Q4?', 'A4'];
        $this->preview($this->xlsx($rows))
            ->assertStatus(422)
            ->assertJsonPath('errors.file.0', 'Berkas berisi 4 baris data; batas per impor 3 baris. Bagi menjadi beberapa berkas.');
    }

    // ------------------------------------------------------------ simpan

    public function test_commit_writes_only_the_selected_rows(): void
    {
        $this->actAs(UserRole::Staff);

        $this->commit($this->xlsx($this->sample()), [4, 5], [3])
            ->assertOk()
            ->assertJsonPath('data.result', ['created' => 2, 'updated' => 1, 'skipped' => 0]);

        $this->assertDatabaseCount('faqs', 4);
        $this->assertSame('Ready, stok banyak.', $this->a->faqs()->where('question', 'Apakah ready?')->value('answer'));
        $this->assertSame('1 tahun.', $this->a->faqs()->where('question', 'Berapa garansinya?')->value('answer'));
        $this->assertSame('Bisa kak.', $this->a->faqs()->where('question', 'Apakah bisa COD?')->value('answer'));
        $this->assertSame('Bisa.', $this->b->faqs()->where('question', 'Apakah bisa COD?')->value('answer'));
        $this->assertDatabaseMissing('faqs', ['answer' => 'A.']);

        // Tampil lewat endpoint FAQ biasa.
        $this->getJson("/api/products/{$this->b->id}/faqs")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.question', 'Apakah bisa COD?');
    }

    public function test_commit_does_not_touch_products(): void
    {
        $this->actAs(UserRole::Staff);

        $this->commit($this->xlsx($this->sample()), [4, 5], [3])->assertOk();

        $this->assertSame(['Arduino Mega', 'Arduino Uno'], Product::query()->orderBy('sku')->pluck('name')->all());
        $this->assertDatabaseCount('products', 2);
        $this->assertDatabaseMissing('products', ['sku' => 'XXX-9']);
    }

    public function test_unselected_rows_stay_untouched(): void
    {
        $this->actAs(UserRole::Staff);

        $this->commit($this->xlsx($this->sample()), [5])->assertOk()->assertJsonPath('data.result', ['created' => 1, 'updated' => 0, 'skipped' => 0]);

        $this->assertDatabaseCount('faqs', 3);
        $this->assertSame('Ready kak.', $this->a->faqs()->where('question', 'Apakah ready?')->value('answer'));
    }

    public function test_commit_requires_a_selection(): void
    {
        $this->actAs(UserRole::Staff);

        $this->post('/api/faq-imports/commit', ['file' => $this->xlsx($this->sample())], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('message', 'Belum ada baris yang dipilih.');
        $this->commit($this->xlsx($this->sample()), [], [])->assertStatus(422)->assertJsonPath('message', 'Belum ada baris yang dipilih.');

        $this->assertDatabaseCount('faqs', 2);
    }

    public function test_rows_that_are_not_new_or_changed_are_skipped_even_if_sent(): void
    {
        $this->actAs(UserRole::Staff);

        // 2 = sama, 6 dan 7 = bermasalah, 8 = duplikat (sama), 3 = berubah (dikirim sebagai "baru"), 999 = tidak ada.
        $this->commit($this->xlsx($this->sample()), [2, 6, 7, 8, 3, 999], [4, 5])
            ->assertOk()
            ->assertJsonPath('data.result', ['created' => 0, 'updated' => 0, 'skipped' => 8]);

        $this->assertDatabaseCount('faqs', 2);
        $this->assertSame('Ready kak.', $this->a->faqs()->where('question', 'Apakah ready?')->value('answer'));
    }

    public function test_conflicting_rows_cannot_be_forced_in(): void
    {
        $this->actAs(UserRole::Staff);
        $rows = [
            ['SKU', 'QUESTION', 'ANSWER'],
            ['BRD-0002', 'Apakah sudah termasuk kabel?', 'Jawaban satu.'],
            ['BRD-0002', 'Apakah sudah termasuk kabel?', 'Jawaban dua.'],
        ];

        $this->commit($this->xlsx($rows), [2, 3])->assertOk()->assertJsonPath('data.result', ['created' => 0, 'updated' => 0, 'skipped' => 2]);

        $this->assertDatabaseCount('faqs', 2);
    }

    public function test_a_row_that_went_stale_since_the_preview_is_skipped_not_overwritten(): void
    {
        $this->actAs(UserRole::Staff);

        // Sejak pratinjau: orang lain membuat FAQ "Apakah bisa COD?" untuk BRD-0001 dengan jawaban lain.
        $this->a->faqs()->create(['question' => 'Apakah bisa COD?', 'answer' => 'Jawaban orang lain.']);

        // Baris 4 yang tadinya "baru" kini "berubah": tidak boleh menimpa pekerjaan orang lain.
        $this->commit($this->xlsx($this->sample()), [4, 5])
            ->assertOk()
            ->assertJsonPath('data.result', ['created' => 1, 'updated' => 0, 'skipped' => 1]);

        $this->assertSame('Jawaban orang lain.', $this->a->faqs()->where('question', 'Apakah bisa COD?')->value('answer'));
        $this->assertSame(1, $this->a->faqs()->where('question', 'Apakah bisa COD?')->count());
        $this->assertSame('Bisa.', $this->b->faqs()->where('question', 'Apakah bisa COD?')->value('answer'));
    }

    public function test_a_changed_row_whose_faq_was_deleted_or_already_updated_is_skipped(): void
    {
        $this->actAs(UserRole::Staff);

        $faq = $this->a->faqs()->where('question', 'Apakah ready?')->firstOrFail();
        $faq->update(['answer' => 'Ready, stok banyak.']); // sudah diperbarui orang lain: kini "sama"
        $this->commit($this->xlsx($this->sample()), [], [3])->assertOk()->assertJsonPath('data.result', ['created' => 0, 'updated' => 0, 'skipped' => 1]);

        $faq->delete(); // dihapus: baris 3 kini "baru", bukan "berubah"
        $this->commit($this->xlsx($this->sample()), [], [3])->assertOk()->assertJsonPath('data.result', ['created' => 0, 'updated' => 0, 'skipped' => 1]);
        $this->assertDatabaseMissing('faqs', ['question' => 'Apakah ready?']);
    }

    public function test_saving_the_same_selection_twice_does_not_duplicate(): void
    {
        $this->actAs(UserRole::Staff);

        $this->commit($this->xlsx($this->sample()), [4, 5], [3])->assertOk()->assertJsonPath('data.result.created', 2);
        $this->commit($this->xlsx($this->sample()), [4, 5], [3])
            ->assertOk()
            ->assertJsonPath('data.result', ['created' => 0, 'updated' => 0, 'skipped' => 3]);

        $this->assertDatabaseCount('faqs', 4);
    }

    public function test_commit_input_validation(): void
    {
        $this->actAs(UserRole::Staff);
        $file = fn () => $this->xlsx($this->sample());

        $this->post('/api/faq-imports/commit', ['file' => $file(), 'new' => 'abc'], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('new');
        $this->commit($file(), ['a'])->assertStatus(422)->assertJsonValidationErrors('new.0');
        $this->commit($file(), [0])->assertStatus(422)->assertJsonValidationErrors('new.0');
        $this->commit($file(), [4, 4])->assertStatus(422);
        $this->commit($file(), [], ['x'])->assertStatus(422)->assertJsonValidationErrors('changed.0');

        config(['servolta.import_max_rows' => 2]);
        $this->commit($file(), [2, 3, 4])->assertStatus(422)->assertJsonValidationErrors('new');

        $this->assertDatabaseCount('faqs', 2);
    }

    public function test_csv_files_work_for_commit_too(): void
    {
        $this->actAs(UserRole::Staff);
        $csv = "SKU;QUESTION;ANSWER\nBRD-0002;Cara reset?;\"Langkah 1\nLangkah 2\"\nBRD-0002;Garansi?;1 tahun.\n";

        $this->commit($this->csv($csv), [2, 3])->assertOk()->assertJsonPath('data.result.created', 2);

        $this->assertSame("Langkah 1\nLangkah 2", $this->b->faqs()->where('question', 'Cara reset?')->value('answer'));
    }

    // ------------------------------------------------------- skala nyata

    public function test_a_large_file_is_previewed_and_saved_in_one_go(): void
    {
        $this->actAs(UserRole::Staff);
        $skus = [];
        for ($i = 1; $i <= 300; $i++) {
            $skus[] = ['sku' => sprintf('BULK-%04d', $i), 'name' => "Produk {$i}", 'created_at' => now(), 'updated_at' => now()];
        }
        DB::table('products')->insert($skus);

        $answer = str_repeat('Jawaban panjang untuk contoh. ', 14);
        $rows = [['SKU', 'QUESTION', 'ANSWER']];
        for ($n = 0; $n < 2100; $n++) {
            $rows[] = [sprintf('BULK-%04d', ($n % 300) + 1), 'Pertanyaan nomor '.intdiv($n, 300).'?', $answer.$n];
        }

        $this->preview($this->xlsx($rows))
            ->assertOk()
            ->assertJsonPath('data.total_rows', 2100)
            ->assertJsonPath('data.counts', ['new' => 2100, 'same' => 0, 'changed' => 0, 'problem' => 0]);

        $lines = range(2, 2101);
        $this->commit($this->xlsx($rows), $lines)->assertOk()->assertJsonPath('data.result', ['created' => 2100, 'updated' => 0, 'skipped' => 0]);
        $this->assertDatabaseCount('faqs', 2102); // 2 awal + 2100

        $this->preview($this->xlsx($rows))->assertOk()->assertJsonPath('data.counts', ['new' => 0, 'same' => 2100, 'changed' => 0, 'problem' => 0]);
    }
}
