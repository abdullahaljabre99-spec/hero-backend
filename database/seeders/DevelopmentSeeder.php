<?php

namespace Database\Seeders;

use App\Domain\Identity\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Local/testing fixtures only. Run explicitly: `php artisan db:seed --class=DevelopmentSeeder`.
 * Refuses to run in production, and never uses a fixed password: a random one is generated and
 * printed once to the console.
 */
class DevelopmentSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('DevelopmentSeeder must never run in production.');
        }

        $this->call(DatabaseSeeder::class);

        $password = Str::password(20);

        User::query()->firstOrCreate(
            ['email' => 'dev@example.test'],
            ['name' => 'Development User', 'password' => Hash::make($password), 'email_verified_at' => now()],
        )->wasRecentlyCreated && $this->command?->warn("Development user dev@example.test created with password: {$password} (shown once)");
    }
}
