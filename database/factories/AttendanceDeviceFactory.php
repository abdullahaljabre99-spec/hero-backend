<?php

namespace Database\Factories;

use App\Domain\Attendance\Models\AttendanceDevice;
use App\Domain\Company\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AttendanceDevice>
 */
class AttendanceDeviceFactory extends Factory
{
    protected $model = AttendanceDevice::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'name' => 'Device '.$this->faker->unique()->numberBetween(1, 9999),
            'code' => 'DEV-'.$this->faker->unique()->numerify('####'),
            'device_type' => 'fingerprint',
            'verification_method' => 'fingerprint',
            'status' => 'active',
            'added_at' => now(),
        ];
    }
}
