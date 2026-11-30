<?php

namespace App\Http\Requests\Attendance;

use App\Domain\Attendance\Printing\Models\AttendancePrinter;
use App\Domain\Attendance\Printing\Services\PrinterDriverRegistry;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/** Authorization is done by the controller through AttendancePrinterPolicy. */
class StoreAttendancePrinterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', [AttendancePrinter::class, $this->route('company')]) ?? false;
    }

    public function rules(): array
    {
        $company = $this->route('company');
        $drivers = app(PrinterDriverRegistry::class)->names();

        return [
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:50', Rule::unique('attendance_printers', 'code')->where('company_id', $company->id)],
            'driver' => ['required', 'string', Rule::in($drivers)],
            'connection' => ['required', 'array'],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])],
            'is_default' => ['sometimes', 'boolean'],
            'branch_id' => ['sometimes', 'nullable', 'integer', Rule::exists('branches', 'id')->where('company_id', $company->id)],
            'device_id' => ['sometimes', 'nullable', 'integer', Rule::exists('attendance_devices', 'id')->where('company_id', $company->id)],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            $driver = $this->input('driver');
            $registry = app(PrinterDriverRegistry::class);

            if (! is_string($driver) || ! $registry->has($driver) || ! is_array($this->input('connection'))) {
                return;
            }

            foreach ($registry->for($driver)->validateConnection($this->input('connection')) as $error) {
                $validator->errors()->add('connection', $error);
            }
        }];
    }
}
