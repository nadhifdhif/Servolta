<?php

namespace App\Http\Controllers;

use App\Http\Requests\FaqImportCommitRequest;
use App\Http\Requests\FaqImportRequest;
use App\Services\FaqImportService;
use App\Support\ImportStateException;
use App\Support\SpreadsheetException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

/**
 * Impor FAQ dari Excel/CSV tanpa penyimpanan di server (lihat FaqImportService). Izin: write_faq (rute).
 */
class FaqImportController extends Controller
{
    public function __construct(private readonly FaqImportService $service) {}

    /** Membaca dan menganalisis berkas. Tidak menulis apa pun. */
    public function preview(FaqImportRequest $request): JsonResponse
    {
        $file = $request->file('file');

        try {
            $data = $this->service->preview($file->getRealPath(), $file->getClientOriginalName());
        } catch (SpreadsheetException $e) {
            throw ValidationException::withMessages(['file' => [$e->getMessage()]]);
        }

        return response()->json(['data' => $data]);
    }

    /** Menulis baris terpilih dari berkas yang sama (dianalisis ulang terhadap database saat ini). */
    public function commit(FaqImportCommitRequest $request): JsonResponse
    {
        $file = $request->file('file');
        $suggestions = (array) $request->input('suggestions', []);

        // Saran upselling/cross selling punya izin sendiri (write_selling), terpisah dari FAQ.
        if ($suggestions !== [] && ! ($request->user()?->role?->canWriteSelling() ?? false)) {
            abort(403, 'Role Anda tidak boleh mengubah upselling dan cross selling.');
        }

        try {
            $result = $this->service->commit(
                $file->getRealPath(),
                $file->getClientOriginalName(),
                (array) $request->input('new', []),
                (array) $request->input('changed', []),
                $suggestions,
            );
        } catch (SpreadsheetException $e) {
            throw ValidationException::withMessages(['file' => [$e->getMessage()]]);
        } catch (ImportStateException $e) {
            abort($e->status, $e->getMessage());
        }

        return response()->json(['data' => ['result' => $result]]);
    }
}
