<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\ImportBatch */
class ImportBatchResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $summary = $this->summary();

        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'filename' => $this->filename,
            'status' => $this->status,
            'expired' => $this->isExpired(),
            'total_rows' => $this->total_rows,
            'counts' => $summary['counts'],
            'selected' => $summary['selected'],
            'warnings' => $summary['warnings'],
            'result' => $this->result,
            'expires_at' => $this->expiresAt()->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'committed_at' => $this->committed_at?->toIso8601String(),
        ];
    }
}
