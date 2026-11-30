<?php

namespace Database\Seeders;

use App\Application\Actions\Company\EnsureHrManagerRole;
use App\Domain\Company\Models\Company;
use Illuminate\Database\Seeder;

class HrManagerRoleSeeder extends Seeder
{
    public function run(): void
    {
        Company::query()->orderBy('id')->each(
            fn (Company $company) => app(EnsureHrManagerRole::class)->execute($company)
        );
    }
}
