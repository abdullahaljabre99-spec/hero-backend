<?php

use App\Application\Actions\Company\EnsureHrManagerRole;
use App\Domain\Company\Models\Company;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('phone', 30)->nullable();
            $table->string('address', 1000)->nullable();
        });

        app(PermissionSeeder::class)->run();
        Company::query()->orderBy('id')->each(
            fn (Company $company) => app(EnsureHrManagerRole::class)->execute($company)
        );
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['phone', 'address']);
        });
    }
};
