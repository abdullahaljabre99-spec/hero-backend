<?php

namespace App\Console\Commands;

use App\Application\Services\Audit\AuditLogger;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

/**
 * F-12 — creates the FIRST platform administrator. Safeguards:
 *  - refuses to run when any user already holds the platform-admin role (no re-initialization, no
 *    silent second admin through this path; further platform admins are assigned through the API by an
 *    existing one);
 *  - refuses when the reference data (permissions + platform-admin role) has not been seeded;
 *  - the password is read interactively without echo (or from the HERO_BOOTSTRAP_PASSWORD environment
 *    variable for automation), never from a command-line argument, never printed, never logged;
 *  - everything happens in one transaction and is audited.
 */
class BootstrapPlatformAdmin extends Command
{
    protected $signature = 'hero:bootstrap-platform-admin {--name= : Display name} {--email= : Login e-mail}';

    protected $description = 'Create the first platform administrator (refuses if one already exists)';

    public function handle(AuditLogger $audit): int
    {
        $role = Role::query()->where('code', 'platform-admin')->whereNull('company_id')->first();
        if ($role === null) {
            $this->error('Reference data is missing. Run: php artisan db:seed --force   (production-safe; creates no users)');

            return self::FAILURE;
        }

        if ($role->status !== 'active') {
            $this->error('The platform-admin role is inactive; bootstrap cannot continue.');

            return self::FAILURE;
        }

        if (DB::table('user_roles')->where('role_id', $role->id)->exists()) {
            $this->error('A platform administrator already exists; bootstrap is disabled. Assign further platform admins through the API.');

            return self::FAILURE;
        }

        $name = $this->option('name') ?: $this->ask('Name');
        $email = $this->option('email') ?: $this->ask('E-mail');
        $password = (string) (getenv('HERO_BOOTSTRAP_PASSWORD') ?: $this->secret('Password (min 12 characters, hidden)'));

        if (! getenv('HERO_BOOTSTRAP_PASSWORD') && $password !== (string) $this->secret('Repeat password')) {
            $this->error('Passwords do not match.');

            return self::FAILURE;
        }

        $validator = Validator::make(
            ['name' => $name, 'email' => $email, 'password' => $password],
            ['name' => ['required', 'string', 'max:255'], 'email' => ['required', 'email', 'unique:users,email'], 'password' => ['required', Password::min(12)->letters()->numbers()]],
        );
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        $bootstrapped = DB::transaction(function () use ($name, $email, $password, $role, $audit): bool {
            $lockedRole = Role::query()->whereKey($role->id)->lockForUpdate()->firstOrFail();
            if ($lockedRole->status !== 'active') {
                return false;
            }

            // Re-check inside the transaction so two simultaneous runs cannot both succeed.
            if (DB::table('user_roles')->where('role_id', $lockedRole->id)->lockForUpdate()->exists()) {
                throw new \RuntimeException('A platform administrator already exists.');
            }

            $user = User::query()->create([
                'name' => $name, 'email' => $email, 'password' => Hash::make($password), 'company_id' => null, 'status' => 'active',
            ]);
            $user->roles()->attach($lockedRole->id, ['company_id' => null]);

            $audit->record('platform.admin.bootstrapped', 'user', $user->id, null, null, ['email' => $email]);

            return true;
        });

        if (! $bootstrapped) {
            $this->error('The platform-admin role is inactive; bootstrap cannot continue.');

            return self::FAILURE;
        }

        $this->info("Platform administrator {$email} created.");

        return self::SUCCESS;
    }
}
