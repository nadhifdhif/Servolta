<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Http\Requests\ImportSelectionRequest;
use App\Http\Requests\ImportSkuRequest;
use App\Http\Resources\ImportBatchResource;
use App\Http\Resources\ImportRowResource;
use App\Models\ImportBatch;
use App\Services\SkuImportService;
use App\Support\ImportStateException;
use App\Support\SpreadsheetException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * Impor SKU dari Excel/CSV. Izin (write_products) dicek middleware di rute; di sini hanya dipastikan
 * bahwa impor itu milik peminta (Admin boleh melihat semua).
 */
class ImportController extends Controller
{
    public function __construct(private readonly SkuImportService $service) {}

    /** Unggah + analisis. Belum mengubah produk apa pun. */
    public function storeSku(ImportSkuRequest $request): JsonResponse
    {
        $file = $request->file('file');

        try {
            $batch = $this->service->analyze($file->getRealPath(), $file->getClientOriginalName(), $request->user());
        } catch (SpreadsheetException $e) {
            throw ValidationException::withMessages(['file' => [$e->getMessage()]]);
        }

        return (new ImportBatchResource($batch))->response()->setStatusCode(201);
    }

    public function show(Request $request, ImportBatch $import): ImportBatchResource
    {
        $this->own($request, $import);

        return new ImportBatchResource($import);
    }

    public function rows(Request $request, ImportBatch $import): AnonymousResourceCollection
    {
        $this->own($request, $import);

        $filters = $request->validate([
            'status' => ['nullable', 'in:new,same,changed,problem'],
            'warning' => ['nullable', 'boolean'],
            'q' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:200'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $query = $import->rows()->orderBy('line');

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if ($request->boolean('warning')) {
            $query->whereNotNull('warning');
        }
        if (isset($filters['q']) && trim($filters['q']) !== '') {
            // Karakter escape "!" (bukan backslash, yang bisa disalahbaca parser PDO di beberapa versi PHP).
            $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower(trim($filters['q']))).'%';
            $query->where(fn ($where) => $where
                ->whereRaw("LOWER(sku) LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$like]));
        }

        return ImportRowResource::collection($query->paginate((int) ($filters['per_page'] ?? 50)));
    }

    public function selection(ImportSelectionRequest $request, ImportBatch $import): ImportBatchResource
    {
        $this->own($request, $import);

        $this->guard(fn () => $this->service->select(
            $import,
            $request->boolean('selected'),
            $request->filled('ids') ? array_map('intval', (array) $request->input('ids')) : null,
            $request->input('status'),
        ));

        return new ImportBatchResource($import);
    }

    public function commit(Request $request, ImportBatch $import): ImportBatchResource
    {
        $this->own($request, $import);

        $committed = $this->guard(fn () => $this->service->commit($import));

        return new ImportBatchResource($committed);
    }

    public function destroy(Request $request, ImportBatch $import): Response
    {
        $this->own($request, $import);

        $this->guard(fn () => $this->service->discard($import));

        return response()->noContent();
    }

    private function own(Request $request, ImportBatch $batch): void
    {
        $user = $request->user();

        abort_unless(
            $batch->user_id === $user->id || $user->role === UserRole::Admin,
            403,
            'Impor ini milik pengguna lain.',
        );
    }

    private function guard(callable $action): mixed
    {
        try {
            return $action();
        } catch (ImportStateException $e) {
            abort($e->status, $e->getMessage());
        }
    }
}
