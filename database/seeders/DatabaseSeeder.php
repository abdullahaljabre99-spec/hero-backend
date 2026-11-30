<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Production-safe seeding (F-12): reference data ONLY — data-scope types, the permission catalogue and
 * the platform-admin role. This seeder never creates a user, so it can never create a known account
 * such as test@example.com or a user with a default password.
 *
 * Development / demo fixtures live in DevelopmentSeeder, which must be run explicitly and refuses to
 * run in production. The first platform administrator is created with
 * `php artisan hero:bootstrap-platform-admin` (see docs/DEPLOYMENT.md).
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(DataScopeTypeSeeder::class);
        $this->call(PermissionSeeder::class);
        $this->call(RoleSeeder::class);
        $this->call(HrManagerRoleSeeder::class);
    }
}
