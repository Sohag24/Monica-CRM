<?php

namespace App\Domains\Contact\ImportContacts\Api\Resources;

use App\Models\ImportJobError;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ImportJobError
 */
class ImportJobErrorResource extends JsonResource
{
    /**
     * @return array<string,mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'row' => $this->row_number,
            'message' => $this->error_message,
        ];
    }
}
