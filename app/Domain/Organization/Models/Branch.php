<?php

namespace App\Domain\Organization\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use Database\Factories\BranchFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Branch extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<BranchFactory> */
    use HasFactory;

    protected static function newFactory()
    {
        return BranchFactory::new();
    }

    protected $fillable = [
        'company_id',
        'name',
        'code',
        'status',
        'address_line1',
        'address_line2',
        'city',
        'state',
        'country',
        'postal_code',
        'geofence_latitude',
        'geofence_longitude',
        'geofence_radius_meters',
    ];

    protected function casts(): array
    {
        return [
            'geofence_latitude' => 'float',
            'geofence_longitude' => 'float',
            'geofence_radius_meters' => 'integer',
        ];
    }

    public function departments(): HasMany
    {
        return $this->hasMany(Department::class);
    }
}
