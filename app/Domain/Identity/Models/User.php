<?php

namespace App\Domain\Identity\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Subscription\Models\Payment;
use App\Domain\Subscription\Models\SubscriptionEvent;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'email', 'password', 'phone', 'address', 'avatar_path', 'company_id', 'employee_id', 'status'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    public static function newFactory(): UserFactory
    {
        return UserFactory::new();
    }

    protected static function booted(): void
    {
        // F-07: disabling an account, or changing its password, revokes every personal access token
        // immediately. Only Sanctum tokens are touched; attendance devices use a separate mechanism.
        static::updated(function (User $user): void {
            $disabled = $user->wasChanged('status') && $user->status !== 'active';

            if ($disabled || $user->wasChanged('password')) {
                $user->tokens()->delete();
            }
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function invitations(): HasMany
    {
        return $this->hasMany(UserInvitation::class);
    }

    public function recordedPayments(): HasMany
    {
        return $this->hasMany(Payment::class, 'recorded_by');
    }

    public function subscriptionEvents(): HasMany
    {
        return $this->hasMany(SubscriptionEvent::class, 'actor_user_id');
    }

    /**
     * employee_id is intentionally a plain nullable column with no
     * relationship/FK yet — the `employees` table belongs to Phase 5
     * (Employee Core) and does not exist. See the migration that added
     * this column for the deferred-FK rationale.
     */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'user_roles')
            ->withPivot('company_id')
            ->withTimestamps();
    }

    /**
     * Central place for "does this user have role X" checks — every
     * policy/controller should call this rather than re-querying
     * user_roles directly, per docs/ARCHITECTURE.md's "avoid scattering
     * permission logic" principle.
     */
    public function hasRole(string $roleCode, ?int $companyId = null): bool
    {
        return $this->roles()
            ->where('code', $roleCode)
            ->where('roles.status', 'active')
            ->when($companyId !== null, fn ($q) => $q->where('user_roles.company_id', $companyId))
            ->exists();
    }

    /**
     * Central place for "does this user have permission X" checks,
     * resolved through their roles. companyId, when given, additionally
     * restricts to roles assigned within that company context.
     */
    public function hasPermission(string $permissionKey, ?int $companyId = null): bool
    {
        // Platform-wide permissions (`platform.*`) are only ever effective through a platform
        // role (roles.company_id NULL) assigned at platform level (user_roles.company_id NULL).
        // A company-scoped role carrying such a permission — however it got there — confers
        // nothing, so a company administrator can never reach the platform branch of the
        // Identity & Access rule (see EnforcesIdentityScope).
        $platformOnly = str_starts_with($permissionKey, 'platform.');

        return $this->roles()
            ->where('roles.status', 'active')
            ->when($platformOnly, fn ($q) => $q->whereNull('roles.company_id')->whereNull('user_roles.company_id'))
            ->when(! $platformOnly && $companyId !== null, fn ($q) => $q->where('user_roles.company_id', $companyId))
            ->whereHas('permissions', fn ($q) => $q
                ->where('key', $permissionKey)
                ->where('status', 'active'))
            ->exists();
    }
}
