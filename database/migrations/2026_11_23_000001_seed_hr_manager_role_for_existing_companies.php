<?php

use App\Application\Actions\Company\EnsureHrManagerRole;
use App\Domain\Company\Models\Company;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        app(PermissionSeeder::class)->run();

        Company::query()->orderBy('id')->each(
            fn (Company $company) => app(EnsureHrManagerRole::class)->execute($company)
        );
    }

    public function down(): void
    {
        // Keep the roles and assignments: administrators may already have customized or used them.
    }
};
