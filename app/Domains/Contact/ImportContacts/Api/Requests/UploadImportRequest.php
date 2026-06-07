<?php

namespace App\Domains\Contact\ImportContacts\Api\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UploadImportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string,mixed>
     */
    public function rules(): array
    {
        return [
            'file' => [
                'required',
                'file',
                'max:'.(int) config('import.max_upload_kb', 20480), // 20 MB default
                // Accept CSV and vCard uploads.
                'mimetypes:text/plain,text/csv,application/csv,text/vcard,text/x-vcard,application/octet-stream',
            ],
            // Optional explicit vault target; falls back to user's first editable
            // vault when omitted.
            'vault_id' => ['nullable', 'uuid'],
        ];
    }
}
