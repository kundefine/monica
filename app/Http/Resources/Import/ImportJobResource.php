<?php

namespace App\Http\Resources\Import;

use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Models\Import\BackgroundImportJob
 */
class ImportJobResource extends JsonResource
{
    private bool $withErrors = false;

    public function withErrors(): static
    {
        $this->withErrors = true;
        return $this;
    }

    public function toArray($request): array
    {
        $data = [
            'id'            => $this->id,
            'filename'      => $this->filename,
            'total_rows'    => $this->total_rows,
            'processed_rows'=> $this->processed_rows,
            'failed_rows'   => $this->failed_rows,
            'status'        => $this->status,
            'progress_pct'  => $this->progressPct(),
            'created_at'    => $this->created_at?->toIso8601String(),
            'started_at'    => $this->started_at?->toIso8601String(),
            'completed_at'  => $this->completed_at?->toIso8601String(),
        ];

        if ($this->withErrors) {
            // FIX: Legacy factories store JSON as a raw string (no auto-cast).
            // Always decode to ensure we return an array, not a JSON string.
            $errors = $this->errors;
            if (is_string($errors)) {
                $errors = json_decode($errors, true) ?? [];
            }

            $data['errors']                 = $errors ?? [];
            $data['estimated_remaining_sec']= $this->estimatedRemainingSeconds();
        }

        return $data;
    }
}
