<?php

namespace App\Http\Requests\Attendance;

use App\Application\Services\Attendance\AttendanceBranchScopeResolver;
use App\Domain\Attendance\Printing\Models\AttendancePrinter;
use App\Domain\Company\Models\Company;
use App\Domain\Attendance\Printing\Services\PrinterDriverRegistry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateAttendancePrinterRequest extends FormRequest
{
    public function authorize(): bool
    {
        $printer = $this->printerInScope();

        return $printer !== null && ($this->user()?->can('update', $printer) ?? false);
    }

    public function rules(): array
    {
        $company = $this->route('company');
        $printerId = (int) $this->route('printer');
        $drivers = app(PrinterDriverRegistry::class)->names();

        return [
            'name' => ['sometimes', 'string', 'max:255'],
            'code' => ['sometimes', 'string', 'max:50', Rule::unique('attendance_printers', 'code')->where('company_id', $company->id)->ignore($printerId)],
            'driver' => ['sometimes', 'string', Rule::in($drivers)],
            'connection' => ['sometimes', 'array'],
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
            $printer = $this->printerInScope();
            if ($printer === null) {
                abort(404);
            }

            $driver = $this->input('driver', $printer->driver);
            $connection = $this->input('connection', $printer->connection);
            $registry = app(PrinterDriverRegistry::class);

            if (! $this->has('driver') && ! $this->has('connection')) {
                return;
            }

            if (! is_string($driver) || ! $registry->has($driver) || ! is_array($connection)) {
                return;
            }

            foreach ($registry->for($driver)->validateConnection($connection) as $error) {
                $validator->errors()->add('connection', $error);
            }
        }];
    }

    private function printerInScope(): ?AttendancePrinter
    {
        $user = $this->user();
        $company = $this->route('company');
        if ($user === null || ! $company instanceof Company) {
            return null;
        }

        $scope = app(AttendanceBranchScopeResolver::class)
            ->resolve($user, (int) $company->id, ['attendance.printers.manage']);
        if ($scope === null) {
            return null;
        }

        $query = $scope->applyTo(AttendancePrinter::query());
        if (! $scope->isCompanyWide()) {
            $query->where(function (Builder $query) use ($scope): void {
                $query->whereNull('device_id')
                    ->orWhereHas('device', fn (Builder $deviceQuery) => $scope->applyTo(
                        $deviceQuery->withTrashed(),
                        'attendance_devices.branch_id',
                        'attendance_devices.company_id',
                    ));
            });
        }

        return $query->whereKey((int) $this->route('printer'))->first();
    }
}
