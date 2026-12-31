<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Faq;
use App\Models\Product;
use App\Models\SellingSuggestion;
use ZipArchive;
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

        // CROSS, UP, dan SUGGEST NAME sekarang DIPAKAI (saran upselling/cross selling); hanya NAME dan kolom
        // tak dikenal yang diabaikan.
        $this->preview($this->xlsx([
            ['SKU', 'NAME', 'QUESTION', 'ANSWER', 'CROSS', 'UP', 'SUGGEST NAME', 'Catatan'],
            ['BRD-0001', 'Arduino', 'Apakah bisa COD?', 'Bisa.', 'BRD-0002', null, 'ARDUINO UNO', 'x'],
        ]))
            ->assertOk()
            ->assertJsonPath('data.ignored_columns', ['NAME', 'Catatan'])
            ->assertJsonPath('data.has_suggestion_columns', true)
            ->assertJsonPath('data.counts.new', 1)
            ->assertJsonPath('data.suggestion_counts.new', 1);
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
            ->assertJsonPath('data.result', ['created' => 2, 'updated' => 1, 'skipped' => 0, 'suggestions_created' => 0, 'suggestions_skipped' => 0]);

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

        $this->commit($this->xlsx($this->sample()), [5])->assertOk()->assertJsonPath('data.result', ['created' => 1, 'updated' => 0, 'skipped' => 0, 'suggestions_created' => 0, 'suggestions_skipped' => 0]);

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
            ->assertJsonPath('data.result', ['created' => 0, 'updated' => 0, 'skipped' => 8, 'suggestions_created' => 0, 'suggestions_skipped' => 0]);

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

        $this->commit($this->xlsx($rows), [2, 3])->assertOk()->assertJsonPath('data.result', ['created' => 0, 'updated' => 0, 'skipped' => 2, 'suggestions_created' => 0, 'suggestions_skipped' => 0]);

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
            ->assertJsonPath('data.result', ['created' => 1, 'updated' => 0, 'skipped' => 1, 'suggestions_created' => 0, 'suggestions_skipped' => 0]);

        $this->assertSame('Jawaban orang lain.', $this->a->faqs()->where('question', 'Apakah bisa COD?')->value('answer'));
        $this->assertSame(1, $this->a->faqs()->where('question', 'Apakah bisa COD?')->count());
        $this->assertSame('Bisa.', $this->b->faqs()->where('question', 'Apakah bisa COD?')->value('answer'));
    }

    public function test_a_changed_row_whose_faq_was_deleted_or_already_updated_is_skipped(): void
    {
        $this->actAs(UserRole::Staff);

        $faq = $this->a->faqs()->where('question', 'Apakah ready?')->firstOrFail();
        $faq->update(['answer' => 'Ready, stok banyak.']); // sudah diperbarui orang lain: kini "sama"
        $this->commit($this->xlsx($this->sample()), [], [3])->assertOk()->assertJsonPath('data.result', ['created' => 0, 'updated' => 0, 'skipped' => 1, 'suggestions_created' => 0, 'suggestions_skipped' => 0]);

        $faq->delete(); // dihapus: baris 3 kini "baru", bukan "berubah"
        $this->commit($this->xlsx($this->sample()), [], [3])->assertOk()->assertJsonPath('data.result', ['created' => 0, 'updated' => 0, 'skipped' => 1, 'suggestions_created' => 0, 'suggestions_skipped' => 0]);
        $this->assertDatabaseMissing('faqs', ['question' => 'Apakah ready?']);
    }

    public function test_saving_the_same_selection_twice_does_not_duplicate(): void
    {
        $this->actAs(UserRole::Staff);

        $this->commit($this->xlsx($this->sample()), [4, 5], [3])->assertOk()->assertJsonPath('data.result.created', 2);
        $this->commit($this->xlsx($this->sample()), [4, 5], [3])
            ->assertOk()
            ->assertJsonPath('data.result', ['created' => 0, 'updated' => 0, 'skipped' => 3, 'suggestions_created' => 0, 'suggestions_skipped' => 0]);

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

    // ----------------------------------------------- saran (CROSS / UP)

    private function third(): Product
    {
        return Product::query()->create(['sku' => 'ESP-0012', 'name' => 'ESP32 DevKit']);
    }

    /**
     * Mirip berkas asli: SKU, NAME, QUESTION, ANSWER, CROSS, UP, SUGGEST NAME.
     * Baris 2 cross baru, 3 up baru, 4 menunjuk dirinya sendiri, 5 hanya saran (tanpa FAQ), 6 tujuan tak terdaftar,
     * 7 kembar dari baris 2.
     *
     * @return array<int, array<int, string|null>>
     */
    private function withSuggestions(): array
    {
        return [
            ['SKU', 'NAME', 'QUESTION', 'ANSWER', 'CROSS', 'UP', 'SUGGEST NAME'],
            ['BRD-0001', 'Arduino Mega', 'Apakah bisa COD?', 'Bisa kak.', 'BRD-0002', null, 'Arduino Uno'],
            ['BRD-0001', 'Arduino Mega', 'Apakah ada garansi?', 'Ada.', null, 'ESP-0012', 'ESP32 DevKit'],
            ['BRD-0001', 'Arduino Mega', 'Apakah original?', 'Original.', 'BRD-0001', null, 'Arduino Mega'],
            ['BRD-0001', 'Arduino Mega', null, null, 'ESP-0012', null, 'ESP32 DevKit'],
            ['BRD-0001', 'Arduino Mega', 'Apakah ada kabel?', 'Ada.', 'TIDAK-ADA', null, 'Entah'],
            ['BRD-0001', 'Arduino Mega', 'Apakah bisa kirim?', 'Bisa.', 'BRD-0002', null, 'Arduino Uno'],
        ];
    }

    private function commitWithSuggestions(UploadedFile $file, array $new = [], array $changed = [], array $suggestions = [])
    {
        return $this->post('/api/faq-imports/commit', ['file' => $file, 'new' => $new, 'changed' => $changed, 'suggestions' => $suggestions], ['Accept' => 'application/json']);
    }

    public function test_preview_reads_cross_and_up_columns_into_suggestions(): void
    {
        $this->actAs(UserRole::Staff);
        $this->third();

        $response = $this->preview($this->xlsx($this->withSuggestions()))->assertOk();

        $response
            ->assertJsonPath('data.has_suggestion_columns', true)
            ->assertJsonPath('data.ignored_columns', ['NAME'])
            ->assertJsonPath('data.suggestion_counts', ['new' => 3, 'same' => 1, 'problem' => 2])
            ->assertJsonStructure(['data' => ['suggestions' => [['key', 'line', 'sku', 'product_name', 'type', 'target_sku', 'target_name', 'status', 'selected', 'message', 'warning', 'pitch']]]]);

        $rows = collect($response->json('data.suggestions'))->keyBy('key');
        $this->assertSame(['2:cross:1', '3:upsell:1', '4:cross:1', '5:cross:1', '6:cross:1', '7:cross:1'], $rows->keys()->all());
        $this->assertSame(['new', 'new', 'problem', 'new', 'problem', 'same'], $rows->pluck('status')->values()->all());
        $this->assertSame('Arduino Uno', $rows['2:cross:1']['target_name']);
        $this->assertSame('Arduino Mega', $rows['2:cross:1']['product_name']);
        $this->assertTrue($rows['2:cross:1']['selected']);
        $this->assertStringContainsString('Arduino Uno (BRD-0002)', $rows['2:cross:1']['pitch']);
        $this->assertSame('SKU tujuan sama dengan produknya sendiri.', $rows['4:cross:1']['message']);
        $this->assertStringContainsString('SKU tujuan tidak terdaftar', $rows['6:cross:1']['message']);
        $this->assertStringContainsString('sama dengan baris 2', $rows['7:cross:1']['message']);
        $this->assertSame(0, SellingSuggestion::query()->count(), 'pratinjau tidak menulis apa pun');
    }

    public function test_a_row_with_only_suggestions_is_not_a_faq_problem(): void
    {
        $this->actAs(UserRole::Staff);
        $this->third();

        $response = $this->preview($this->xlsx($this->withSuggestions()))->assertOk();

        $this->assertSame([2, 3, 4, 6, 7], collect($response->json('data.rows'))->pluck('line')->all(), 'baris 5 hanya saran: tidak ada baris FAQ');
        $this->assertSame(0, $response->json('data.counts.problem'));
    }

    public function test_a_file_without_cross_and_up_columns_has_no_suggestions(): void
    {
        $this->actAs(UserRole::Staff);

        $this->preview($this->xlsx($this->sample()))->assertOk()
            ->assertJsonPath('data.has_suggestion_columns', false)
            ->assertJsonPath('data.suggestion_counts', ['new' => 0, 'same' => 0, 'problem' => 0])
            ->assertJsonPath('data.suggestions', []);
    }

    public function test_cells_with_several_skus_become_several_suggestions(): void
    {
        $this->actAs(UserRole::Staff);
        $this->third();

        $this->preview($this->xlsx([
            ['SKU', 'QUESTION', 'ANSWER', 'CROSS', 'UP'],
            ['BRD-0001', 'Apakah bisa COD?', 'Bisa kak.', "brd-0002, esp-0012\n", 'ESP-0012;BRD-0002'],
        ]))
            ->assertOk()
            ->assertJsonPath('data.suggestion_counts.new', 4)
            ->assertJsonPath('data.suggestions.1.key', '2:cross:2')
            ->assertJsonPath('data.suggestions.3.key', '2:upsell:2');
    }

    public function test_commit_writes_only_the_selected_suggestions(): void
    {
        $this->actAs(UserRole::Staff);
        $esp = $this->third();

        $this->commitWithSuggestions($this->xlsx($this->withSuggestions()), [], [], ['2:cross:1', '3:upsell:1'])
            ->assertOk()
            ->assertJsonPath('data.result', ['created' => 0, 'updated' => 0, 'skipped' => 0, 'suggestions_created' => 2, 'suggestions_skipped' => 0]);

        $this->assertSame(2, SellingSuggestion::query()->count());
        $cross = SellingSuggestion::query()->where('type', 'cross')->firstOrFail();
        $this->assertSame([$this->a->id, $this->b->id], [$cross->product_id, $cross->target_id]);
        $this->assertStringContainsString('Arduino Uno (BRD-0002)', $cross->pitch);
        $up = SellingSuggestion::query()->where('type', 'upsell')->firstOrFail();
        $this->assertSame([$this->a->id, $esp->id], [$up->product_id, $up->target_id]);
        $this->assertDatabaseCount('faqs', 2);

        // Tidak dipilih = tidak ditulis ("5:cross:1" sah tetapi tidak dikirim).
        $this->assertFalse(SellingSuggestion::query()->where('product_id', $this->a->id)->where('target_id', $esp->id)->where('type', 'cross')->exists());
    }

    public function test_faqs_and_suggestions_are_saved_together_and_shown_on_the_product(): void
    {
        $this->actAs(UserRole::Staff);
        $this->third();

        $this->commitWithSuggestions($this->xlsx($this->withSuggestions()), [2, 3], [], ['2:cross:1', '3:upsell:1', '5:cross:1'])
            ->assertOk()
            ->assertJsonPath('data.result.created', 2)
            ->assertJsonPath('data.result.suggestions_created', 3);

        $this->getJson("/api/products/{$this->a->id}/selling")->assertOk()->assertJsonCount(3, 'data');
    }

    public function test_commit_with_only_suggestions_is_accepted_but_nothing_selected_is_not(): void
    {
        $this->actAs(UserRole::Staff);
        $this->third();

        $this->commitWithSuggestions($this->xlsx($this->withSuggestions()), [], [], ['2:cross:1'])->assertOk();
        $this->commitWithSuggestions($this->xlsx($this->withSuggestions()))->assertStatus(422)->assertJsonPath('message', 'Belum ada baris yang dipilih.');
    }

    public function test_problem_and_duplicate_suggestions_cannot_be_forced_in(): void
    {
        $this->actAs(UserRole::Staff);
        $this->third();

        $this->commitWithSuggestions($this->xlsx($this->withSuggestions()), [], [], ['4:cross:1', '6:cross:1', '7:cross:1', '99:cross:1'])
            ->assertOk()
            ->assertJsonPath('data.result.suggestions_created', 0)
            ->assertJsonPath('data.result.suggestions_skipped', 4);

        $this->assertSame(0, SellingSuggestion::query()->count());
    }

    public function test_a_suggestion_that_already_exists_is_skipped_and_its_message_is_not_overwritten(): void
    {
        $this->actAs(UserRole::Staff);
        $this->third();
        SellingSuggestion::query()->forceCreate(['product_id' => $this->a->id, 'target_id' => $this->b->id, 'type' => 'cross', 'pitch' => 'Pesan tulisan tangan.']);

        $preview = $this->preview($this->xlsx($this->withSuggestions()))->assertOk();
        $this->assertSame('same', collect($preview->json('data.suggestions'))->firstWhere('key', '2:cross:1')['status']);

        $this->commitWithSuggestions($this->xlsx($this->withSuggestions()), [], [], ['2:cross:1', '3:upsell:1'])
            ->assertOk()
            ->assertJsonPath('data.result.suggestions_created', 1)
            ->assertJsonPath('data.result.suggestions_skipped', 1);

        $this->assertSame('Pesan tulisan tangan.', SellingSuggestion::query()->where('target_id', $this->b->id)->where('type', 'cross')->value('pitch'));
        $this->assertSame(2, SellingSuggestion::query()->count());
    }

    public function test_a_suggestion_saved_by_someone_else_since_the_preview_is_not_duplicated(): void
    {
        $this->actAs(UserRole::Staff);
        $this->third();

        $this->preview($this->xlsx($this->withSuggestions()))->assertOk(); // pratinjau: baru
        SellingSuggestion::query()->forceCreate(['product_id' => $this->a->id, 'target_id' => $this->b->id, 'type' => 'cross', 'pitch' => 'Rekan menulis ini.']);

        $this->commitWithSuggestions($this->xlsx($this->withSuggestions()), [], [], ['2:cross:1'])
            ->assertOk()
            ->assertJsonPath('data.result.suggestions_created', 0)
            ->assertJsonPath('data.result.suggestions_skipped', 1);

        $this->assertSame(1, SellingSuggestion::query()->count());
        $this->assertSame('Rekan menulis ini.', SellingSuggestion::query()->value('pitch'));
    }

    public function test_saving_the_same_suggestions_twice_does_not_duplicate(): void
    {
        $this->actAs(UserRole::Staff);
        $this->third();

        $this->commitWithSuggestions($this->xlsx($this->withSuggestions()), [], [], ['2:cross:1', '3:upsell:1'])->assertOk();
        $this->commitWithSuggestions($this->xlsx($this->withSuggestions()), [], [], ['2:cross:1', '3:upsell:1'])
            ->assertOk()->assertJsonPath('data.result.suggestions_created', 0)->assertJsonPath('data.result.suggestions_skipped', 2);

        $this->assertSame(2, SellingSuggestion::query()->count());
    }

    public function test_the_same_target_can_be_both_cross_and_upsell(): void
    {
        $this->actAs(UserRole::Staff);

        $this->commitWithSuggestions($this->xlsx([
            ['SKU', 'QUESTION', 'ANSWER', 'CROSS', 'UP'],
            ['BRD-0001', 'Apakah bisa COD?', 'Bisa kak.', 'BRD-0002', 'BRD-0002'],
        ]), [], [], ['2:cross:1', '2:upsell:1'])->assertOk()->assertJsonPath('data.result.suggestions_created', 2);

        $this->assertSame(['cross', 'upsell'], SellingSuggestion::query()->orderBy('type')->pluck('type')->all());
    }

    public function test_suggestions_work_in_csv_too(): void
    {
        $this->actAs(UserRole::Staff);

        $csv = "SKU;NAME;QUESTION;ANSWER;CROSS;UP;SUGGEST NAME\nBRD-0001;Mega;Apakah bisa COD?;Bisa.;BRD-0002;;Arduino Uno\n";

        $this->commitWithSuggestions($this->csv($csv), [2], [], ['2:cross:1'])
            ->assertOk()->assertJsonPath('data.result.created', 1)->assertJsonPath('data.result.suggestions_created', 1);
    }

    public function test_suggestion_key_validation(): void
    {
        $this->actAs(UserRole::Staff);
        $file = fn () => $this->xlsx($this->withSuggestions());

        $this->post('/api/faq-imports/commit', ['file' => $file(), 'suggestions' => 'abc'], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('suggestions');
        foreach (['2', '2:cross', 'x:cross:1', '2:foo:1', '2:cross:1; DROP', '2:CROSS:1', '-2:cross:1'] as $bad) {
            $this->commitWithSuggestions($file(), [], [], [$bad])->assertStatus(422)->assertJsonValidationErrors('suggestions.0');
        }
        $this->commitWithSuggestions($file(), [], [], ['2:cross:1', '2:cross:1'])->assertStatus(422);

        $this->assertSame(0, SellingSuggestion::query()->count());
    }

    public function test_intern_cannot_save_suggestions(): void
    {
        $this->actAs(UserRole::Intern);

        $this->commitWithSuggestions($this->xlsx($this->withSuggestions()), [], [], ['2:cross:1'])->assertForbidden();
        $this->assertSame(0, SellingSuggestion::query()->count());
    }

    public function test_the_target_limit_per_cell_and_per_file_is_enforced(): void
    {
        $this->actAs(UserRole::Staff);

        $many = implode(',', array_map(fn ($i) => sprintf('P-%03d', $i), range(1, 21)));
        $this->preview($this->xlsx([['SKU', 'QUESTION', 'ANSWER', 'CROSS'], ['BRD-0001', 'Q?', 'A.', $many]]))
            ->assertOk()
            ->assertJsonPath('data.suggestion_counts.problem', 1)
            ->assertJsonPath('data.suggestions.0.status', 'problem');
    }

    // ------------------------------------------------- keamanan unggahan

    /** @return array<string, array{0: string, 1: string}> nama => isi */
    private function hostileUploads(): array
    {
        return [
            'shell.php' => '<?php system($_GET["c"]);',
            'faq.php.csv' => "SKU,QUESTION,ANSWER\nBRD-0001,Q?,A.\n",
            'faq.csv.php' => "SKU,QUESTION,ANSWER\nBRD-0001,Q?,A.\n",
            'faq.py' => "import os\nos.system('id')\n",
            'faq.exe' => "MZ\x90\x00\x03",
            'faq.html' => '<script>alert(1)</script>',
            'faq.xls' => "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1",
            'faq.txt' => "SKU,QUESTION,ANSWER\n",
            'penyamaran.csv' => '<?php system($_GET["c"]);',
            'penyamaran2.csv' => "#!/usr/bin/env python3\nimport os\n",
            'penyamaran3.csv' => "\x7FELF\x02\x01\x01\x00",
            'penyamaran4.csv' => "PK\x03\x04\x14\x00",
            'penyamaran5.xlsx' => '<?php system($_GET["c"]);',
            'penyamaran6.xlsx' => "SKU,QUESTION,ANSWER\nBRD-0001,Q?,A.\n",
            'penyamaran7.xlsx' => "\x89PNG\r\n\x1a\n",
        ];
    }

    public function test_files_that_are_not_real_spreadsheets_are_rejected_before_anything_is_read(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->actAs(UserRole::Staff);

        // Pratinjau dibatasi 20 permintaan per menit dan simpan 10, jadi simpan hanya diuji untuk sebagian.
        foreach ($this->hostileUploads() as $name => $content) {
            $this->preview(UploadedFile::fake()->createWithContent($name, $content))
                ->assertStatus(422)->assertJsonValidationErrors('file');
        }
        foreach (array_slice($this->hostileUploads(), 0, 6, true) as $name => $content) {
            $this->commitWithSuggestions(UploadedFile::fake()->createWithContent($name, $content), [2], [], ['2:cross:1'])
                ->assertStatus(422)->assertJsonValidationErrors('file');
        }

        $this->assertDatabaseCount('faqs', 2);
        $this->assertSame(0, SellingSuggestion::query()->count());
    }

    public function test_a_workbook_with_a_script_inside_is_rejected(): void
    {
        $this->actAs(UserRole::Staff);
        $path = XlsxBuilder::make($this->sample());
        $zip = new ZipArchive;
        $zip->open($path);
        $zip->addFromString('xl/shell.php', '<?php system($_GET["c"]);');
        $zip->close();
        $content = (string) file_get_contents($path);
        @unlink($path);

        $this->preview(UploadedFile::fake()->createWithContent('faq.xlsx', $content))
            ->assertStatus(422)
            ->assertJsonPath('errors.file.0', fn ($message) => str_contains($message, 'tidak diizinkan'));
    }

    public function test_python_text_named_csv_is_never_imported(): void
    {
        $this->actAs(UserRole::Staff);

        $this->preview($this->csv("import os\nimport subprocess\nprint(subprocess.check_output('id', shell=True))\n", 'rekap.csv'))
            ->assertStatus(422)->assertJsonValidationErrors('file');
        $this->assertDatabaseCount('faqs', 2);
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
        $this->commit($this->xlsx($rows), $lines)->assertOk()->assertJsonPath('data.result', ['created' => 2100, 'updated' => 0, 'skipped' => 0, 'suggestions_created' => 0, 'suggestions_skipped' => 0]);
        $this->assertDatabaseCount('faqs', 2102); // 2 awal + 2100

        $this->preview($this->xlsx($rows))->assertOk()->assertJsonPath('data.counts', ['new' => 0, 'same' => 2100, 'changed' => 0, 'problem' => 0]);
    }
}
