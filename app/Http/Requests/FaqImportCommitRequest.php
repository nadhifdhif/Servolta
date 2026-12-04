<?php

namespace App\Http\Requests;

/**
 * Simpan impor FAQ: berkas yang sama + nomor baris yang dipilih. Yang disimpan hanya baris yang, setelah
 * analisis ulang di server, masih berstatus sama dengan yang dilihat pengguna.
 */
class FaqImportCommitRequest extends ImportSkuRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $max = (int) config('servolta.import_max_rows', 5000);

        return parent::rules() + [
            'new' => ['nullable', 'array', 'max:'.$max],
            'new.*' => ['integer', 'min:1', 'distinct'],
            'changed' => ['nullable', 'array', 'max:'.$max],
            'changed.*' => ['integer', 'min:1', 'distinct'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return parent::messages() + [
            'new.array' => 'Daftar baris baru tidak valid.',
            'new.max' => 'Terlalu banyak baris dipilih.',
            'new.*.integer' => 'Nomor baris harus berupa angka.',
            'changed.array' => 'Daftar baris berubah tidak valid.',
            'changed.max' => 'Terlalu banyak baris dipilih.',
            'changed.*.integer' => 'Nomor baris harus berupa angka.',
        ];
    }
}
