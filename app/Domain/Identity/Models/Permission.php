<?php

namespace App\Domain\Identity\Models;

use Database\Factories\PermissionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Permission extends Model
{
    public const DIRECT_REPORTS_SCOPE = 'employees.scope.direct_reports';

    /** @use HasFactory<PermissionFactory> */
    use HasFactory;

    protected $fillable = [
        'key',
        'label',
        'status',
    ];

    public static function newFactory(): PermissionFactory
    {
        return PermissionFactory::new();
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'role_permissions')
            ->withTimestamps();
    }
}
