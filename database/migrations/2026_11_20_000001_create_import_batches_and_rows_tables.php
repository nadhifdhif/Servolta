<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tempat penampungan impor SKU dari Excel/CSV: satu "batch" per berkas yang diunggah, dan satu
 * baris per baris data. Pratinjau dan pilihan pengguna disimpan di sini, jadi tahan dimuat ulang
 * dan server yang menentukan isi yang disimpan (bukan data kiriman browser).
 * Tabel products baru berubah ketika batch di-commit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20)->default('sku');
            $table->string('filename', 255);
            $table->string('status', 12)->default('preview'); // preview | committed | discarded
            $table->unsignedInteger('total_rows')->default(0);
            $table->json('result')->nullable(); // {created, updated, skipped} setelah commit
            $table->timestamp('committed_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index('created_at');
        });

        Schema::create('import_rows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_batch_id')->constrained('import_batches')->cascadeOnDelete();
            $table->unsignedInteger('line'); // nomor baris di spreadsheet (untuk pesan "baris 12")
            $table->string('sku', 255);
            $table->string('name', 500);
            $table->string('status', 10); // new | same | changed | problem
            $table->boolean('selected')->default(false);
            $table->unsignedBigInteger('existing_id')->nullable(); // produk yang sudah ada (sama/berubah)
            $table->string('existing_name', 255)->nullable();
            $table->string('message', 255)->nullable();
            $table->string('warning', 255)->nullable();

            $table->unique(['import_batch_id', 'line']);
            $table->index(['import_batch_id', 'status']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE import_batches ADD CONSTRAINT import_batches_status_check CHECK (status IN ('preview','committed','discarded'))");
            DB::statement("ALTER TABLE import_rows ADD CONSTRAINT import_rows_status_check CHECK (status IN ('new','same','changed','problem'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('import_rows');
        Schema::dropIfExists('import_batches');
    }
};
