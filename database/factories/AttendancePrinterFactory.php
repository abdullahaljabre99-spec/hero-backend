<?php

namespace Database\Factories;

use App\Domain\Attendance\Printing\Models\AttendancePrinter;
use App\Domain\Company\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AttendancePrinter>
 */
class AttendancePrinterFactory extends Factory
{
    protected $model = AttendancePrinter::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'name' => 'Printer '.$this->faker->unique()->numberBetween(1, 9999),
            'code' => 'PRN-'.$this->faker->unique()->numerify('####'),
            'driver' => 'raw_socket',
            'connection' => ['host' => '192.0.2.10', 'port' => 9100],
            'status' => 'active',
            'is_default' => false,
        ];
    }

    public function default(): static
    {
        return $this->state(['is_default' => true]);
    }
}
