<?php

namespace App\Domain\Performance\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** Append-only timeline (spec Articles 10 and 87). */
class PerformanceEvaluationEvent extends Model
{
    use BelongsToCompany;

    public $timestamps = false;

    protected $fillable = ['company_id', 'evaluation_id', 'from_status', 'to_status', 'actor_user_id', 'notes', 'created_at'];

    protected $casts = ['created_at' => 'datetime'];
}
