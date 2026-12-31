<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ImportBatch;
use App\Models\ImportRow;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\XlsxBuilder;
use Tests\TestCase;

/** Membutuhkan ekstensi zip PHP (pembaca .xlsx). */
class SkuImportTest extends TestCase
{
    use RefreshDatabase;

    private function actAs(UserRole $role): User
    {
        $user = User::factory()->create(['role' => $role]);
        $this->actingAs($user, 'sanctum');

        return $user;
    }

    /** @param array<int, array<int|string, string|int|float|null>> $rows */
    private function xlsx(array $rows, string $name = 'master.xlsx', array $options = []): UploadedFile
    {
        $path = XlsxBuilder::make($rows, $options);
        $file = UploadedFile::fake()->createWithContent($name, (string) file_get_contents($path));
        @unlink($path);

        return $file;
    }

    private function csv(string $content, string $name = 'master.csv'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $content);
    }

    private function upload(UploadedFile $file)
    {
        return $this->post('/api/imports/sku', ['file' => $file], ['Accept' => 'application/json']);
    }

    /** Contoh dengan satu baris untuk tiap status (lihat test_counts_and_default_selection). */
    private function sampleRows(): array
    {
        return [
            ['SKU', 'Nama Produk'],
            ['BRD-0001', 'Arduino Mega'],        // baris 2: sama
            ['BRD-0002', 'Arduino UNO R3'],      // baris 3: berubah (di database: Arduino Uno)
            ['BRD-0003', 'Arduino Nano'],        // baris 4: baru
            ['BRD-0004', 'ESP32 DevKit'],        // baris 5: baru
            ['BAD SKU', 'SKU ada spasi'],        // baris 6: bermasalah
            ['BRD-0005', ''],                    // baris 7: bermasalah (nama kosong)
            ['brd-0003', 'Arduino Nano'],        // baris 8: duplikat persis -> sama
        ];
    }

    private function seedProducts(): void
    {
        Product::query()->create(['sku' => 'BRD-0001', 'name' => 'Arduino Mega']);
        Product::query()->create(['sku' => 'BRD-0002', 'name' => 'Arduino Uno']);
    }

    private function preview(?array $rows = null): int
    {
        return (int) $this->upload($this->xlsx($rows ?? $this->sampleRows()))->assertCreated()->json('data.id');
    }

    private function rowsOf(int $batch, string $query = ''): array
    {
        return $this->getJson("/api/imports/{$batch}/rows".($query !== '' ? '?'.$query : ''))->assertOk()->json('data');
    }

    private function idByLine(int $batch, int $line): int
    {
        foreach ($this->rowsOf($batch, 'per_page=100') as $row) {
            if ($row['line'] === $line) {
                return $row['id'];
            }
        }
        $this->fail("baris {$line} tidak ada");
    }

    // ------------------------------------------------------------- akses

    public function test_guest_is_rejected_everywhere(): void
    {
        $this->post('/api/imports/sku', [], ['Accept' => 'application/json'])->assertUnauthorized();
        $this->getJson('/api/imports/1')->assertUnauthorized();
        $this->getJson('/api/imports/1/rows')->assertUnauthorized();
        $this->putJson('/api/imports/1/selection', [])->assertUnauthorized();
        $this->postJson('/api/imports/1/commit')->assertUnauthorized();
        $this->deleteJson('/api/imports/1')->assertUnauthorized();
    }

    public function test_intern_cannot_use_any_import_endpoint(): void
    {
        $owner = $this->actAs(UserRole::Staff);
        $batch = $this->preview();

        $this->actAs(UserRole::Intern);
        $this->upload($this->xlsx($this->sampleRows()))->assertForbidden()
            ->assertJsonPath('message', 'Role Anda tidak boleh mengelola produk dan dokumen.');
        $this->getJson("/api/imports/{$batch}")->assertForbidden();
        $this->getJson("/api/imports/{$batch}/rows")->assertForbidden();
        $this->putJson("/api/imports/{$batch}/selection", ['selected' => true, 'status' => 'all'])->assertForbidden();
        $this->postJson("/api/imports/{$batch}/commit")->assertForbidden();
        $this->deleteJson("/api/imports/{$batch}")->assertForbidden();

        $this->assertDatabaseCount('import_batches', 1);
        $this->assertSame($owner->id, ImportBatch::query()->firstOrFail()->user_id);
    }

    public function test_staff_spv_and_admin_can_upload(): void
    {
        foreach ([UserRole::Staff, UserRole::Spv, UserRole::Admin] as $role) {
            $this->actAs($role);
            $this->upload($this->xlsx($this->sampleRows()))->assertCreated();
        }
        $this->assertDatabaseCount('import_batches', 3);
    }

    public function test_only_the_owner_and_admin_can_see_a_batch(): void
    {
        $this->actAs(UserRole::Staff);
        $batch = $this->preview();

        $this->actAs(UserRole::Staff);
        $this->getJson("/api/imports/{$batch}")->assertForbidden()->assertJsonPath('message', 'Impor ini milik pengguna lain.');
        $this->getJson("/api/imports/{$batch}/rows")->assertForbidden();
        $this->putJson("/api/imports/{$batch}/selection", ['selected' => false, 'status' => 'all'])->assertForbidden();
        $this->postJson("/api/imports/{$batch}/commit")->assertForbidden();
        $this->deleteJson("/api/imports/{$batch}")->assertForbidden();

        $this->actAs(UserRole::Spv);
        $this->getJson("/api/imports/{$batch}")->assertForbidden();

        $this->actAs(UserRole::Admin);
        $this->getJson("/api/imports/{$batch}")->assertOk();
        $this->getJson("/api/imports/{$batch}/rows")->assertOk();

        $this->getJson('/api/imports/999999')->assertNotFound();
    }

    // ---------------------------------------------------- unggah + pratinjau

    public function test_upload_analyses_the_file_without_touching_products(): void
    {
        $this->seedProducts();
        $this->actAs(UserRole::Staff);

        $this->upload($this->xlsx($this->sampleRows(), 'SKU master 2026.xlsx'))
            ->assertCreated()
            ->assertJsonStructure(['data' => [
                'id', 'kind', 'filename', 'status', 'expired', 'total_rows', 'counts' => ['new', 'same', 'changed', 'problem'],
                'selected' => ['new', 'changed'], 'warnings', 'result', 'expires_at', 'created_at', 'committed_at',
            ]])
            ->assertJsonPath('data.kind', 'sku')
            ->assertJsonPath('data.filename', 'SKU master 2026.xlsx')
            ->assertJsonPath('data.status', 'preview')
            ->assertJsonPath('data.expired', false)
            ->assertJsonPath('data.total_rows', 7)
            ->assertJsonPath('data.result', null);

        $this->assertDatabaseCount('products', 2);
        $this->assertSame('Arduino Uno', Product::query()->where('sku', 'BRD-0002')->value('name'));
        $this->assertDatabaseCount('import_rows', 7);
    }

    public function test_counts_and_default_selection(): void
    {
        $this->seedProducts();
        $this->actAs(UserRole::Staff);

        $batch = $this->preview();

        $this->getJson("/api/imports/{$batch}")
            ->assertOk()
            ->assertJsonPath('data.counts', ['new' => 2, 'same' => 2, 'changed' => 1, 'problem' => 2])
            ->assertJsonPath('data.selected', ['new' => 2, 'changed' => 0])
            ->assertJsonPath('data.warnings', 0);

        $byLine = collect($this->rowsOf($batch, 'per_page=100'))->keyBy('line');
        $this->assertSame(['same', 'changed', 'new', 'new', 'problem', 'problem', 'same'], $byLine->pluck('status')->values()->all());
        $this->assertSame([2, 3, 4, 5, 6, 7, 8], $byLine->keys()->all());
        $this->assertFalse($byLine[2]['selected']);
        $this->assertFalse($byLine[3]['selected'], 'perubahan nama tidak dipilih otomatis');
        $this->assertSame('Arduino Uno', $byLine[3]['existing_name']);
        $this->assertSame('Arduino UNO R3', $byLine[3]['name']);
        $this->assertTrue($byLine[4]['selected']);
        $this->assertSame('SKU hanya boleh huruf, angka, titik, garis bawah, strip, dan garis miring.', $byLine[6]['message']);
        $this->assertSame('Nama produk kosong.', $byLine[7]['message']);
        $this->assertStringContainsString('baris 4', $byLine[8]['message']);
        $this->assertFalse($byLine[6]['selected']);
    }

    public function test_the_file_may_be_csv_with_semicolons_and_extra_columns(): void
    {
        $this->actAs(UserRole::Staff);

        $csv = "Harga;Nama Produk;SKU\n1000;Kabel, USB, 1 m;kbl-001\n2000;Adaptor 12V;ADP-12V\n";
        $this->upload($this->csv($csv))
            ->assertCreated()
            ->assertJsonPath('data.counts.new', 2);

        $rows = $this->rowsOf(ImportBatch::query()->firstOrFail()->id);
        $this->assertSame('KBL-001', $rows[0]['sku']);
        $this->assertSame('Kabel, USB, 1 m', $rows[0]['name']);
    }

    public function test_header_may_sit_below_title_rows_and_values_are_cleaned(): void
    {
        $this->actAs(UserRole::Staff);

        $batch = $this->preview([
            ['Daftar master barang 2026'],
            [],
            ['Kode Barang', 'Nama Barang'],
            ["  brd-0100\u{00A0}", "  Kabel   USB\n1 meter  "],
        ]);

        $row = $this->rowsOf($batch)[0];
        $this->assertSame(4, $row['line']);
        $this->assertSame('BRD-0100', $row['sku']);
        $this->assertSame('Kabel USB 1 meter', $row['name']);
    }

    public function test_warnings_for_similar_sku_and_same_name(): void
    {
        $this->seedProducts();
        $this->actAs(UserRole::Staff);

        $batch = $this->preview([
            ['SKU', 'Nama Produk'],
            ['BRD-001', 'Papan lain'],        // mirip BRD-0001
            ['XYZ-9', 'arduino   mega'],      // nama sama dengan BRD-0001
            ['LONE-1', 'Tidak mirip apa pun'],
        ]);

        $this->getJson("/api/imports/{$batch}")->assertJsonPath('data.warnings', 2)->assertJsonPath('data.counts.new', 3);
        $warned = $this->rowsOf($batch, 'warning=1');
        $this->assertCount(2, $warned);
        $this->assertSame('Mirip dengan SKU BRD-0001', $warned[0]['warning']);
        $this->assertSame('Nama sama dengan SKU BRD-0001', $warned[1]['warning']);
    }

    public function test_sku_matching_ignores_case_of_legacy_lowercase_rows(): void
    {
        DB::table('products')->insert(['sku' => 'brd-0009', 'name' => 'Nama lama', 'created_at' => now(), 'updated_at' => now()]);
        $this->actAs(UserRole::Staff);

        $batch = $this->preview([['SKU', 'Nama Produk'], ['BRD-0009', 'Nama baru']]);
        $this->getJson("/api/imports/{$batch}")->assertJsonPath('data.counts.changed', 1)->assertJsonPath('data.counts.new', 0);

        $this->putJson("/api/imports/{$batch}/selection", ['selected' => true, 'status' => 'changed'])->assertOk();
        $this->postJson("/api/imports/{$batch}/commit")->assertOk()->assertJsonPath('data.result.updated', 1);

        $this->assertDatabaseCount('products', 1);
        $this->assertSame('Nama baru', Product::query()->firstOrFail()->name);
    }

    // ----------------------------------------------------- daftar baris

    public function test_rows_are_paginated_filtered_and_searchable(): void
    {
        $this->actAs(UserRole::Staff);
        $rows = [['SKU', 'Nama Produk']];
        for ($i = 1; $i <= 25; $i++) {
            $rows[] = [sprintf('P-%03d', $i), $i === 7 ? 'Diskon 100% asli_ori' : "Produk {$i}"];
        }
        $batch = $this->preview($rows);

        $page1 = $this->getJson("/api/imports/{$batch}/rows?per_page=10")->assertOk()
            ->assertJsonPath('meta.total', 25)->assertJsonPath('meta.per_page', 10)->assertJsonPath('meta.last_page', 3)
            ->assertJsonCount(10, 'data')->json('data');
        $this->assertSame([2, 3, 4, 5, 6, 7, 8, 9, 10, 11], array_column($page1, 'line'));
        $this->getJson("/api/imports/{$batch}/rows?per_page=10&page=3")->assertJsonCount(5, 'data');
        $this->getJson("/api/imports/{$batch}/rows")->assertJsonPath('meta.per_page', 50)->assertJsonCount(25, 'data');

        $this->assertCount(25, $this->rowsOf($batch, 'status=new&per_page=100'));
        $this->assertCount(0, $this->rowsOf($batch, 'status=problem'));

        // Pencarian: SKU atau nama, tanpa peduli huruf besar-kecil.
        $this->assertSame(['P-013'], array_column($this->rowsOf($batch, 'q=p-013'), 'sku'));
        $this->assertCount(25, $this->rowsOf($batch, 'q=p-&per_page=100'));
        $this->assertCount(24, $this->rowsOf($batch, 'q=PRODUK&per_page=100'));
        $this->assertCount(0, $this->rowsOf($batch, 'q=tidak+ada+yang+begini'));

        // % dan _ (juga ! sebagai karakter escape) adalah huruf biasa, bukan karakter pengganti.
        $this->assertCount(1, $this->rowsOf($batch, 'q='.urlencode('100%')));
        $this->assertCount(1, $this->rowsOf($batch, 'q='.urlencode('asli_ori')));
        $this->assertCount(0, $this->rowsOf($batch, 'q='.urlencode('asli%ori')));
        $this->assertCount(0, $this->rowsOf($batch, 'q='.urlencode('a_li')));
        $this->assertCount(1, $this->rowsOf($batch, 'q='.urlencode('%')), 'hanya baris yang memuat "%" sungguhan, bukan semua baris');
        $this->assertCount(1, $this->rowsOf($batch, 'q='.urlencode('_')));
        $this->assertCount(0, $this->rowsOf($batch, 'q='.urlencode('!')));
    }

    public function test_rows_query_validation(): void
    {
        $this->actAs(UserRole::Staff);
        $batch = $this->preview();

        $this->getJson("/api/imports/{$batch}/rows?status=aneh")->assertStatus(422)->assertJsonValidationErrors('status');
        $this->getJson("/api/imports/{$batch}/rows?per_page=5")->assertStatus(422)->assertJsonValidationErrors('per_page');
        $this->getJson("/api/imports/{$batch}/rows?per_page=201")->assertStatus(422)->assertJsonValidationErrors('per_page');
        $this->getJson("/api/imports/{$batch}/rows?per_page=1000")->assertStatus(422)->assertJsonValidationErrors('per_page');
        // Pilihan di halaman: 10, 25, 50, 100, dan 200 baris per halaman.
        foreach ([10, 25, 50, 100, 200] as $size) {
            $this->getJson("/api/imports/{$batch}/rows?per_page={$size}")->assertOk()->assertJsonPath('meta.per_page', $size);
        }
        $this->getJson("/api/imports/{$batch}/rows?page=0")->assertStatus(422)->assertJsonValidationErrors('page');
    }

    // ----------------------------------------------------------- pilihan

    public function test_selection_by_status_and_by_ids(): void
    {
        $this->seedProducts();
        $this->actAs(UserRole::Staff);
        $batch = $this->preview();

        $this->putJson("/api/imports/{$batch}/selection", ['selected' => false, 'status' => 'new'])
            ->assertOk()->assertJsonPath('data.selected', ['new' => 0, 'changed' => 0]);
        $this->putJson("/api/imports/{$batch}/selection", ['selected' => true, 'status' => 'changed'])
            ->assertOk()->assertJsonPath('data.selected', ['new' => 0, 'changed' => 1]);
        $this->putJson("/api/imports/{$batch}/selection", ['selected' => true, 'status' => 'all'])
            ->assertOk()->assertJsonPath('data.selected', ['new' => 2, 'changed' => 1]);

        $newRow = $this->idByLine($batch, 4);
        $this->putJson("/api/imports/{$batch}/selection", ['selected' => false, 'ids' => [$newRow]])
            ->assertOk()->assertJsonPath('data.selected', ['new' => 1, 'changed' => 1]);
        $this->assertFalse(collect($this->rowsOf($batch))->firstWhere('line', 4)['selected']);
    }

    public function test_same_and_problem_rows_can_never_be_selected(): void
    {
        $this->seedProducts();
        $this->actAs(UserRole::Staff);
        $batch = $this->preview();

        $ids = array_map(fn ($line) => $this->idByLine($batch, $line), [2, 6, 7, 8]); // sama, bermasalah, bermasalah, sama
        $this->putJson("/api/imports/{$batch}/selection", ['selected' => true, 'ids' => $ids])
            ->assertOk()->assertJsonPath('data.selected', ['new' => 2, 'changed' => 0]);
        $this->assertSame(0, ImportRow::query()->whereIn('id', $ids)->where('selected', true)->count());

        // Id dari impor lain tidak berpengaruh.
        $other = $this->preview();
        $foreign = $this->idByLine($other, 4);
        $this->putJson("/api/imports/{$batch}/selection", ['selected' => false, 'ids' => [$foreign]])->assertOk();
        $this->assertTrue(ImportRow::query()->findOrFail($foreign)->selected);
    }

    public function test_selection_validation(): void
    {
        $this->actAs(UserRole::Staff);
        $batch = $this->preview();

        $this->putJson("/api/imports/{$batch}/selection", [])->assertStatus(422)->assertJsonValidationErrors(['selected', 'ids']);
        $this->putJson("/api/imports/{$batch}/selection", ['selected' => true])->assertStatus(422)->assertJsonValidationErrors('ids');
        $this->putJson("/api/imports/{$batch}/selection", ['selected' => true, 'status' => 'same'])->assertStatus(422)->assertJsonValidationErrors('status');
        $this->putJson("/api/imports/{$batch}/selection", ['selected' => true, 'ids' => []])->assertStatus(422);
        $this->putJson("/api/imports/{$batch}/selection", ['selected' => true, 'ids' => ['a']])->assertStatus(422);
        $this->putJson("/api/imports/{$batch}/selection", ['selected' => true, 'ids' => range(1, 1001)])->assertStatus(422);
        // ids kosong (null) bersama status dianggap tidak ada: status yang dipakai.
        $this->putJson("/api/imports/{$batch}/selection", ['selected' => false, 'ids' => null, 'status' => 'new'])
            ->assertOk()->assertJsonPath('data.selected.new', 0);
    }

    // ------------------------------------------------------------ simpan

    public function test_commit_creates_new_products_and_updates_only_selected_changes(): void
    {
        $this->seedProducts();
        $this->actAs(UserRole::Staff);
        $batch = $this->preview();

        $this->postJson("/api/imports/{$batch}/commit")
            ->assertOk()
            ->assertJsonPath('data.status', 'committed')
            ->assertJsonPath('data.result', ['created' => 2, 'updated' => 0, 'skipped' => 0])
            ->assertJsonPath('data.expired', false);

        $this->assertDatabaseCount('products', 4);
        $this->assertSame('Arduino Nano', Product::query()->where('sku', 'BRD-0003')->value('name'));
        $this->assertSame('ESP32 DevKit', Product::query()->where('sku', 'BRD-0004')->value('name'));
        $this->assertNull(Product::query()->where('sku', 'BRD-0003')->firstOrFail()->specs);
        $this->assertSame('Arduino Uno', Product::query()->where('sku', 'BRD-0002')->value('name'), 'perubahan yang tidak dipilih tidak diterapkan');
        $this->assertDatabaseMissing('products', ['sku' => 'BAD SKU']);
        $this->assertDatabaseMissing('products', ['sku' => 'BRD-0005']);

        $batchRow = ImportBatch::query()->findOrFail($batch);
        $this->assertSame('committed', $batchRow->status);
        $this->assertNotNull($batchRow->committed_at);
        $this->assertDatabaseCount('import_rows', 7); // riwayat baris tetap ada

        $this->getJson('/api/products')->assertOk()->assertJsonCount(4, 'data');
    }

    public function test_commit_applies_selected_name_changes(): void
    {
        $this->seedProducts();
        $this->actAs(UserRole::Spv);
        $batch = $this->preview();

        $this->putJson("/api/imports/{$batch}/selection", ['selected' => true, 'status' => 'changed'])->assertOk();
        $this->postJson("/api/imports/{$batch}/commit")
            ->assertOk()
            ->assertJsonPath('data.result', ['created' => 2, 'updated' => 1, 'skipped' => 0]);

        $this->assertSame('Arduino UNO R3', Product::query()->where('sku', 'BRD-0002')->value('name'));
        $this->assertDatabaseCount('products', 4);
    }

    public function test_commit_with_a_partial_selection(): void
    {
        $this->actAs(UserRole::Staff);
        $batch = $this->preview();
        $this->putJson("/api/imports/{$batch}/selection", ['selected' => false, 'status' => 'new'])->assertOk();
        $this->putJson("/api/imports/{$batch}/selection", ['selected' => true, 'ids' => [$this->idByLine($batch, 5)]])->assertOk();

        $this->postJson("/api/imports/{$batch}/commit")->assertOk()->assertJsonPath('data.result.created', 1);

        $this->assertSame(['BRD-0004'], Product::query()->pluck('sku')->all());
    }

    public function test_commit_requires_a_selection(): void
    {
        $this->actAs(UserRole::Staff);
        $batch = $this->preview();
        $this->putJson("/api/imports/{$batch}/selection", ['selected' => false, 'status' => 'all'])->assertOk();

        $this->postJson("/api/imports/{$batch}/commit")
            ->assertStatus(422)
            ->assertJsonPath('message', 'Belum ada baris yang dipilih.');

        $this->assertDatabaseCount('products', 0);
        $this->assertSame('preview', ImportBatch::query()->findOrFail($batch)->status);
    }

    public function test_a_batch_cannot_be_committed_twice(): void
    {
        $this->actAs(UserRole::Staff);
        $batch = $this->preview();

        $this->postJson("/api/imports/{$batch}/commit")->assertOk();
        $this->postJson("/api/imports/{$batch}/commit")->assertStatus(409)->assertJsonPath('message', 'Impor ini sudah disimpan.');
        $this->putJson("/api/imports/{$batch}/selection", ['selected' => true, 'status' => 'all'])->assertStatus(409);
        $this->deleteJson("/api/imports/{$batch}")->assertStatus(409)
            ->assertJsonPath('message', 'Impor yang sudah disimpan tidak bisa dibatalkan.');

        $this->assertDatabaseCount('products', 4); // BRD-0001..0004, ditulis sekali saja
    }

    public function test_commit_rechecks_the_database_and_skips_rows_that_went_stale(): void
    {
        $this->seedProducts();
        $this->actAs(UserRole::Staff);
        $batch = $this->preview();
        $this->putJson("/api/imports/{$batch}/selection", ['selected' => true, 'status' => 'changed'])->assertOk();

        // Sejak pratinjau: BRD-0003 dibuat orang lain, BRD-0002 sudah dihapus.
        Product::query()->create(['sku' => 'BRD-0003', 'name' => 'Dibuat orang lain']);
        Product::query()->where('sku', 'BRD-0002')->delete();

        $this->postJson("/api/imports/{$batch}/commit")
            ->assertOk()
            ->assertJsonPath('data.result', ['created' => 1, 'updated' => 0, 'skipped' => 2]);

        $this->assertSame('Dibuat orang lain', Product::query()->where('sku', 'BRD-0003')->value('name'), 'data orang lain tidak ditimpa');
        $this->assertDatabaseMissing('products', ['sku' => 'BRD-0002']);
        $this->assertDatabaseHas('products', ['sku' => 'BRD-0004']);
        $this->assertSame(1, Product::query()->where('sku', 'BRD-0003')->count());
    }

    public function test_a_name_change_already_applied_meanwhile_is_skipped(): void
    {
        $this->seedProducts();
        $this->actAs(UserRole::Staff);
        $batch = $this->preview();
        $this->putJson("/api/imports/{$batch}/selection", ['selected' => false, 'status' => 'new'])->assertOk();
        $this->putJson("/api/imports/{$batch}/selection", ['selected' => true, 'status' => 'changed'])->assertOk();

        Product::query()->where('sku', 'BRD-0002')->update(['name' => 'Arduino UNO R3']);

        $this->postJson("/api/imports/{$batch}/commit")->assertOk()->assertJsonPath('data.result', ['created' => 0, 'updated' => 0, 'skipped' => 1]);
    }

    public function test_importing_the_same_file_twice_finds_nothing_new_the_second_time(): void
    {
        $this->actAs(UserRole::Staff);
        $rows = [['SKU', 'Nama Produk'], ['A-1', 'Satu'], ['A-2', 'Dua'], ['A-3', 'Tiga']];

        $first = $this->preview($rows);
        $this->postJson("/api/imports/{$first}/commit")->assertOk()->assertJsonPath('data.result.created', 3);

        $second = $this->preview($rows);
        $this->getJson("/api/imports/{$second}")->assertJsonPath('data.counts', ['new' => 0, 'same' => 3, 'changed' => 0, 'problem' => 0]);
        $this->postJson("/api/imports/{$second}/commit")->assertStatus(422);
        $this->assertDatabaseCount('products', 3);
    }

    public function test_an_expired_preview_cannot_be_changed_or_saved(): void
    {
        $this->actAs(UserRole::Staff);
        $batch = $this->preview();

        $this->travel(25)->hours();

        $this->getJson("/api/imports/{$batch}")->assertOk()->assertJsonPath('data.expired', true);
        $this->postJson("/api/imports/{$batch}/commit")->assertStatus(409)
            ->assertJsonPath('message', 'Pratinjau sudah kedaluwarsa (lebih dari 24 jam). Unggah ulang berkasnya.');
        $this->putJson("/api/imports/{$batch}/selection", ['selected' => true, 'status' => 'all'])->assertStatus(409);
        $this->assertDatabaseCount('products', 0);

        $this->deleteJson("/api/imports/{$batch}")->assertNoContent(); // membatalkan tetap boleh
    }

    // ---------------------------------------------------------- batalkan

    public function test_discard_removes_the_staging_rows_and_leaves_products_alone(): void
    {
        $this->seedProducts();
        $this->actAs(UserRole::Staff);
        $batch = $this->preview();

        $this->deleteJson("/api/imports/{$batch}")->assertNoContent();

        $this->assertSame('discarded', ImportBatch::query()->findOrFail($batch)->status);
        $this->assertDatabaseCount('import_rows', 0);
        $this->assertDatabaseCount('products', 2);
        $this->postJson("/api/imports/{$batch}/commit")->assertStatus(409)->assertJsonPath('message', 'Impor ini sudah dibatalkan.');
        $this->deleteJson("/api/imports/{$batch}")->assertStatus(409)->assertJsonPath('message', 'Impor ini sudah dibatalkan.');
        $this->getJson("/api/imports/{$batch}")->assertOk()->assertJsonPath('data.status', 'discarded');
    }

    // ------------------------------------------------------ berkas ditolak

    public function test_upload_validation_errors_are_reported_on_the_file_field(): void
    {
        $this->actAs(UserRole::Staff);

        $this->post('/api/imports/sku', [], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('errors.file.0', 'Pilih berkas .xlsx atau .csv terlebih dahulu.');

        $this->upload(UploadedFile::fake()->createWithContent('daftar.pdf', '%PDF-1.4'))
            ->assertStatus(422)->assertJsonPath('errors.file.0', 'Format berkas harus .xlsx atau .csv.');
        $this->upload(UploadedFile::fake()->createWithContent('daftar.xls', 'x'))->assertStatus(422);

        config(['servolta.import_max_kb' => 1]);
        $this->upload($this->csv("SKU,Nama Produk\n".str_repeat("A-1,Satu\n", 400)))
            ->assertStatus(422)->assertJsonValidationErrors('file');

        $this->assertDatabaseCount('import_batches', 0);
    }

    public function test_unreadable_or_unsuitable_files_are_rejected_with_a_clear_message(): void
    {
        $this->actAs(UserRole::Staff);

        $this->upload(UploadedFile::fake()->createWithContent('rusak.xlsx', 'ini bukan zip'))
            ->assertStatus(422)->assertJsonPath('errors.file.0', 'Berkas bukan .xlsx yang valid atau rusak.');

        $this->upload($this->xlsx([['a']], 'makro.xlsx', ['macro' => true]))
            ->assertStatus(422)->assertJsonPath('errors.file.0', 'Berkas berisi makro dan tidak diterima. Simpan sebagai .xlsx biasa.');

        $this->upload($this->xlsx([['Barang', 'Harga'], ['A', '1']]))
            ->assertStatus(422)
            ->assertJsonPath('errors.file.0', fn ($message) => str_contains($message, 'Kolom SKU dan Nama Produk tidak ditemukan') && str_contains($message, '"Barang"'));

        $this->upload($this->xlsx([['SKU', 'Nama Produk']]))
            ->assertStatus(422)->assertJsonPath('errors.file.0', 'Tidak ada baris data di bawah judul kolom.');

        $this->upload($this->csv(''))->assertStatus(422);

        $this->assertDatabaseCount('import_batches', 0);
        $this->assertDatabaseCount('import_rows', 0);
    }

    public function test_the_row_limit_is_enforced(): void
    {
        $this->actAs(UserRole::Staff);
        config(['servolta.import_max_rows' => 3]);

        $rows = [['SKU', 'Nama Produk'], ['A-1', 'Satu'], ['A-2', 'Dua'], ['A-3', 'Tiga']];
        $this->upload($this->xlsx($rows))->assertCreated();

        $rows[] = ['A-4', 'Empat'];
        $this->upload($this->xlsx($rows))
            ->assertStatus(422)
            ->assertJsonPath('errors.file.0', 'Berkas berisi 4 baris data; batas per impor 3 baris. Bagi menjadi beberapa berkas.');

        $this->assertDatabaseCount('import_batches', 1);
    }

    public function test_the_filename_is_stored_safely(): void
    {
        $this->actAs(UserRole::Staff);

        $this->upload($this->xlsx($this->sampleRows(), "../../etc/passwd <b>.xlsx"))->assertCreated();

        $name = ImportBatch::query()->firstOrFail()->filename;
        $this->assertStringNotContainsString('/', $name);
        $this->assertStringNotContainsString("\n", $name);
    }

    // ------------------------------------------------------- skala nyata

    public function test_a_full_size_master_file_imports_in_one_go(): void
    {
        $this->actAs(UserRole::Staff);
        // 150 produk sudah ada (setengahnya dengan nama sama), sisanya baru: mirip impor pertama dari data master.
        for ($i = 1; $i <= 150; $i++) {
            Product::query()->create(['sku' => sprintf('SKU-%05d', $i), 'name' => $i % 2 ? "Produk nomor {$i}" : 'Nama lama']);
        }
        $rows = [['SKU', 'Nama Produk']];
        for ($i = 1; $i <= 2569; $i++) {
            $rows[] = [sprintf('SKU-%05d', $i), "Produk nomor {$i}"];
        }

        $batch = $this->preview($rows);
        $this->getJson("/api/imports/{$batch}")
            ->assertJsonPath('data.total_rows', 2569)
            ->assertJsonPath('data.counts', ['new' => 2419, 'same' => 75, 'changed' => 75, 'problem' => 0])
            ->assertJsonPath('data.selected', ['new' => 2419, 'changed' => 0]);
        $this->assertDatabaseCount('import_rows', 2569);

        $this->getJson("/api/imports/{$batch}/rows?status=new&per_page=100&page=25")->assertJsonCount(19, 'data');

        $this->postJson("/api/imports/{$batch}/commit")
            ->assertOk()
            ->assertJsonPath('data.result', ['created' => 2419, 'updated' => 0, 'skipped' => 0]);
        $this->assertDatabaseCount('products', 2569);
    }

    public function test_names_up_to_300_characters_import_and_the_old_name_is_kept_in_full(): void
    {
        $this->actAs(UserRole::Staff);
        $old = str_repeat('a', 300);
        $new = str_repeat('b', 300);
        // Di PostgreSQL ini memastikan kolom products.name dan import_rows.existing_name cukup lebar.
        Product::query()->create(['sku' => 'LONG-OLD', 'name' => $old]);

        $batch = $this->preview([
            ['SKU', 'Nama Produk'],
            ['LONG-OLD', $new],
            ['LONG-NEW', $old],
            ['LONG-TOO', $old.'x'],
        ]);

        $this->getJson("/api/imports/{$batch}")->assertJsonPath('data.counts', ['new' => 1, 'same' => 0, 'changed' => 1, 'problem' => 1]);
        $rows = collect($this->rowsOf($batch))->keyBy('sku');
        $this->assertSame($old, $rows['LONG-OLD']['existing_name']);
        $this->assertSame($new, $rows['LONG-OLD']['name']);
        $this->assertSame('Nama produk lebih dari 300 karakter.', $rows['LONG-TOO']['message']);

        $this->putJson("/api/imports/{$batch}/selection", ['selected' => true, 'status' => 'all'])->assertOk();
        $this->postJson("/api/imports/{$batch}/commit")->assertOk()->assertJsonPath('data.result', ['created' => 1, 'updated' => 1, 'skipped' => 0]);

        $this->assertSame($new, Product::query()->where('sku', 'LONG-OLD')->value('name'));
        $this->assertSame($old, Product::query()->where('sku', 'LONG-NEW')->value('name'));
        $this->assertDatabaseMissing('products', ['sku' => 'LONG-TOO']);
    }

    // -------------------------------------------------- struktur database

    public function test_staging_tables_exist_and_are_cleaned_with_their_batch(): void
    {
        $this->assertTrue(Schema::hasTable('import_batches'));
        $this->assertTrue(Schema::hasTable('import_rows'));

        $this->actAs(UserRole::Staff);
        $batch = $this->preview();
        $this->assertDatabaseCount('import_rows', 7);

        ImportBatch::query()->findOrFail($batch)->delete();

        $this->assertDatabaseCount('import_rows', 0); // foreign key cascade
    }

    public function test_old_batches_are_prunable(): void
    {
        $user = $this->actAs(UserRole::Staff);
        $old = ImportBatch::query()->create(['user_id' => $user->id, 'filename' => 'a.xlsx', 'status' => 'committed', 'created_at' => now()->subDays(31), 'updated_at' => now()->subDays(31)]);
        $recent = ImportBatch::query()->create(['user_id' => $user->id, 'filename' => 'b.xlsx', 'status' => 'preview']);

        $ids = (new ImportBatch)->prunable()->pluck('id')->all();

        $this->assertSame([$old->id], $ids);
        $this->assertNotContains($recent->id, $ids);
    }

    public function test_postgres_rejects_an_invalid_status(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Batasan status di database hanya ada di PostgreSQL.');
        }

        $user = $this->actAs(UserRole::Staff);
        $batch = ImportBatch::query()->create(['user_id' => $user->id, 'filename' => 'a.xlsx']);

        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('import_rows')->insert(['import_batch_id' => $batch->id, 'line' => 1, 'sku' => 'A', 'name' => 'A', 'status' => 'aneh']);
    }

    public function test_the_sku_import_rejects_scripts_and_disguised_files_by_content_not_just_name(): void
    {
        $this->actAs(UserRole::Staff);

        $hostile = [
            'shell.php' => '<?php system($_GET["c"]);',
            'sku.php.csv' => "SKU,Nama Produk\nA-1,Produk\n",
            'sku.py' => "import os\n",
            'sku.exe' => "MZ\x90\x00",
            'palsu.csv' => '<?php system($_GET["c"]);',
            'palsu2.csv' => "#!/bin/sh\nrm -rf /\n",
            'palsu3.csv' => "\x7FELF\x02\x01\x01\x00",
            'palsu4.csv' => "PK\x03\x04\x14\x00",
            'palsu5.xlsx' => '<?php system($_GET["c"]);',
            'palsu6.xlsx' => "SKU,Nama Produk\nA-1,Produk\n",
        ];
        foreach ($hostile as $name => $content) {
            $this->upload(UploadedFile::fake()->createWithContent($name, $content))
                ->assertStatus(422)->assertJsonValidationErrors('file');
        }

        $this->assertDatabaseCount('import_batches', 0);
        $this->assertDatabaseCount('products', 0);
    }
}
