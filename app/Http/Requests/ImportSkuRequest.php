<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

class ImportSkuRequest extends FormRequest
{
    // Izin (write_products) dicek oleh middleware EnsurePermission di rute.
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Jenis berkas dinilai dari ekstensi lalu dari isinya (SpreadsheetReader): tebakan MIME untuk .xlsx
     * sering salah (dianggap .zip), jadi aturan `mimes` sengaja tidak dipakai.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'file' => [
                'bail', 'required', 'file', 'max:'.$this->maxKb(),
                function (string $attribute, mixed $value, \Closure $fail) {
                    $extension = $value instanceof UploadedFile ? strtolower($value->getClientOriginalExtension()) : '';
                    if (! in_array($extension, ['xlsx', 'csv'], true)) {
                        $fail('Format berkas harus .xlsx atau .csv.');
                    }
                },
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'file.required' => 'Pilih berkas .xlsx atau .csv terlebih dahulu.',
            'file.file' => 'Unggahan tidak valid.',
            'file.uploaded' => 'Berkas gagal diunggah. Kemungkinan melebihi batas ukuran server.',
            'file.max' => 'Ukuran berkas maksimal '.round($this->maxKb() / 1024, 1).' MB.',
        ];
    }

    private function maxKb(): int
    {
        return (int) config('servolta.import_max_kb', 5120);
    }
}
