<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\ImportRow */
class ImportRowResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'line' => $this->line,
            'sku' => $this->sku,
            'name' => $this->name,
            'status' => $this->status,
            'selected' => $this->selected,
            'existing_name' => $this->existing_name,
            'message' => $this->message,
            'warning' => $this->warning,
        ];
    }
}
