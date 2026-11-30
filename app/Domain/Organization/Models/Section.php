<?php

namespace App\Domain\Organization\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use Database\Factories\SectionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Section extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<SectionFactory> */
    use HasFactory;

    protected static function newFactory()
    {
        return SectionFactory::new();
    }

    protected $fillable = [
        'company_id',
        'department_id',
        'name',
        'code',
        'status',
    ];

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function units(): HasMany
    {
        return $this->hasMany(Unit::class);
    }
}
