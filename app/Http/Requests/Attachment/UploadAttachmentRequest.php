<?php

namespace App\Http\Requests\Attachment;

use Illuminate\Foundation\Http\FormRequest;

class UploadAttachmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // enforced by RequestAttachmentPolicy / the self-service permission middleware
    }

    public function rules(): array
    {
        return [
            // `mimetypes` checks the content-sniffed type, not the client's extension; the service
            // re-checks it against the allow-list with finfo before anything is written.
            'file' => [
                'required', 'file', 'max:'.(int) config('attachments.max_kb'),
                'mimetypes:'.implode(',', array_keys((array) config('attachments.allowed_mimes'))),
            ],
            'employee_id' => ['sometimes', 'nullable', 'integer'],
        ];
    }
}
