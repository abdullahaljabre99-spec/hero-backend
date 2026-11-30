<?php

namespace App\Http\Requests\Attendance;

use App\Domain\Attendance\Models\AttendanceDevice;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreAttendanceDeviceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', AttendanceDevice::class) ?? false;
    }

    public function rules(): array
    {
        $company = $this->route('company');

        return [
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:50', Rule::unique('attendance_devices', 'code')->where('company_id', $company->id)],
            'branch_id' => ['sometimes', 'nullable', 'integer', Rule::exists('branches', 'id')->where('company_id', $company->id)],
            'location' => ['sometimes', 'nullable', 'string', 'max:255'],
            'device_type' => ['sometimes', 'nullable', 'string', 'max:100'],
            'verification_method' => ['sometimes', 'nullable', 'string', 'max:100'],
            'status' => ['sometimes', 'string', Rule::in(['active', 'inactive', 'stopped', 'needs_review'])],
            'notes' => ['sometimes', 'nullable', 'string'],
            'integration_config' => ['sometimes', 'nullable', 'array'],
            'integration_config.connector' => ['sometimes', 'required', Rule::in(['manual', 'zkteco_binary'])],
            'integration_config.host' => ['sometimes', 'required_if:integration_config.connector,zkteco_binary', 'string', 'max:253'],
            'integration_config.port' => ['sometimes', 'integer', 'between:1,65535'],
            'integration_config.timezone' => ['sometimes', 'required_if:integration_config.connector,zkteco_binary', 'timezone'],
            'integration_config.password_ref' => ['sometimes', 'nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9_.-]+$/'],
            'integration_config.initial_lookback_days' => ['sometimes', 'integer', 'between:1,365'],
        ];
    }
}
