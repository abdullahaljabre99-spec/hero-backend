<?php

namespace App\Domain\Organization\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use Database\Factories\JobFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Represents a job/title in the organization hierarchy
 * (Company -> Branch -> Department -> Section -> Unit -> Job -> Employee).
 *
 * Physical table is `job_titles`, NOT `jobs` — Laravel's own queue system
 * already owns a table literally named `jobs`
 * (see database/migrations/0001_01_01_000002_create_jobs_table.php).
 * This is a technical naming decision only; the business/domain concept
 * ("Job" per docs/DATABASE.md §4) is unchanged.
 */
class Job extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<JobFactory> */
    use HasFactory;

    protected static function newFactory()
    {
        return JobFactory::new();
    }

    protected $table = 'job_titles';

    protected $fillable = [
        'company_id',
        'unit_id',
        'title',
        'code',
        'level',
        'status',
    ];

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }
}
