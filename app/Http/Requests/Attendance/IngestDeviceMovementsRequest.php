<?php

namespace App\Http\Requests\Attendance;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Authentication happened in AuthenticateAttendanceDevice. Unknown keys (templates, images,
 * vendor blobs) are not validated, not stored and not echoed: the action keeps a field whitelist.
 */
class IngestDeviceMovementsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->attributes->get('attendance_device') !== null;
    }

    public function rules(): array
    {
        return [
            'movements' => ['required', 'array', 'min:1', 'max:'.(int) config('attendance_printing.ingest.max_batch', 200)],
            'movements.*.employee_number' => ['required', 'string', 'max:64'],
            'movements.*.occurred_at' => ['required', 'date'],
            'movements.*.movement_type' => ['sometimes', 'nullable', 'in:in,out'],
            'movements.*.external_event_id' => ['sometimes', 'nullable', 'string', 'max:255'],
            'movements.*.verification_method' => ['sometimes', 'nullable', 'in:fingerprint,face_id,face,rfid_card,card,pin'],
        ];
    }
}
