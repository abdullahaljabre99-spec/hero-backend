<?php

namespace App\Domain\Identity\Models;

use App\Domain\Company\Models\Company;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * company_id here is the tenant context of the assignment itself (null =
 * platform-level assignment). Composite foreign keys (declared in the
 * migration) tie this to both roles(id, company_id) and users(id,
 * company_id), guaranteeing a company-scoped role can only be assigned
 * within that same company to a user in that same company.
 */
class UserRole extends Model
{
    protected $fillable = [
        'user_id',
        'role_id',
        'company_id',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
