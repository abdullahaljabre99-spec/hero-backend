<?php

namespace Database\Factories;

use App\Domain\Attendance\Models\AttendanceException;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AttendanceException>
 */
class AttendanceExceptionFactory extends Factory
{
    protected $model = AttendanceException::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'employee_id' => null,
            'date' => now()->toDateString(),
            'exception_type' => AttendanceException::TYPE_MISSING_OUT,
            'status' => AttendanceException::STATUS_OPEN,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (AttendanceException $exception): void {
            if ($exception->employee_id === null) {
                $exception->employee_id = Employee::factory()
                    ->create([
                        'company_id' => $exception->company_id,
                    ])
                    ->id;
            }
        });
    }
}
