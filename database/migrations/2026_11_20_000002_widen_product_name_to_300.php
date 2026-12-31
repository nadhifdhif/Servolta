<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Nama produk dari data master bisa melebihi 150 karakter: batasnya dinaikkan menjadi 300.
 * `import_rows.existing_name` (salinan nama yang tersimpan, untuk pratinjau "nama lama") ikut dilebarkan
 * agar nama 300 karakter tidak terpotong.
 *
 * Melebarkan kolom varchar tidak mengubah atau menghilangkan data. SQLite tidak menegakkan panjang varchar,
 * jadi tidak ada yang perlu diubah di sana (tes memakai SQLite).
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->resize('products', 'name', 300);
        $this->resize('import_rows', 'existing_name', 500, nullable: true);
    }

    public function down(): void
    {
        // Gagal (dan tidak mengubah apa pun) bila sudah ada nilai yang lebih panjang daripada batas lama.
        $this->resize('products', 'name', 150);
        $this->resize('import_rows', 'existing_name', 255, nullable: true);
    }

    private function resize(string $table, string $column, int $length, bool $nullable = false): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'sqlite') {
            return;
        }

        if ($driver === 'pgsql') {
            DB::statement(sprintf('ALTER TABLE %s ALTER COLUMN %s TYPE VARCHAR(%d)', $table, $column, $length));

            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($column, $length, $nullable) {
            $definition = $blueprint->string($column, $length);
            if ($nullable) {
                $definition->nullable();
            }
            $definition->change();
        });
    }
};
