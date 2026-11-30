<?php

namespace App\Http\Requests\Attendance;

use App\Http\Requests\Concerns\GuardsRouteRecordCompany;
use Illuminate\Foundation\Http\FormRequest;

class DecideAttendanceCorrectionRequest extends FormRequest
{
    use GuardsRouteRecordCompany;

    public function authorize(): bool
    {
        return $this->user()?->can('approve', $this->recordInRouteCompany($this->route('correctionRequest'))) ?? false;
    }

    public function rules(): array
    {
        return [
            // Required on reject, optional on approve — enforced in
            // withValidator() rather than a plain 'required_if' so the
            // message is unambiguous about which action needs it.
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            if ($this->route()->getActionMethod() === 'reject' && empty($this->input('reason'))) {
                $validator->errors()->add('reason', 'A reason is required to reject a correction request.');
            }
        });
    }
}
