<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ImportSelectionRequest extends FormRequest
{
    // Izin (write_products) dicek oleh middleware EnsurePermission di rute.
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Pilih/lepas baris tertentu (`ids`) atau seluruh baris satu status (`status`).
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'selected' => ['required', 'boolean'],
            'ids' => ['required_without:status', 'nullable', 'array', 'min:1', 'max:1000'],
            'ids.*' => ['integer', 'distinct'],
            'status' => ['required_without:ids', 'nullable', 'in:new,changed,all'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'selected.required' => 'Tentukan baris dipilih atau tidak.',
            'ids.required_without' => 'Sebutkan baris yang dipilih.',
            'ids.max' => 'Maksimal 1.000 baris sekali pilih; gunakan pilihan per status.',
            'status.in' => 'Status pilihan tidak valid.',
        ];
    }
}
