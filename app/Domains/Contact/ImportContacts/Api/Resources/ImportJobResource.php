<?php

namespace App\Domains\Contact\ImportContacts\Api\Resources;

use App\Models\ImportJob;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ImportJob
 */
class ImportJobResource extends JsonResource
{
    /**
     * @return array<string,mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'filename' => $this->filename,
            'total_rows' => $this->total_rows,
            'processed_rows' => $this->processed_rows,
            'failed_rows' => $this->failed_rows,
            'status' => $this->status,
            'progress_pct' => $this->progressPct(),
            'errors' => $this->errors ?? [],
            'started_at' => optional($this->started_at)->toIso8601ZuluString(),
            'completed_at' => optional($this->completed_at)->toIso8601ZuluString(),
            'estimated_remaining_sec' => $this->estimatedRemainingSeconds(),
            'created_at' => optional($this->created_at)->toIso8601ZuluString(),
        ];
    }
}
