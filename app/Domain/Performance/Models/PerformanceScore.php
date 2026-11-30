<?php

namespace App\Domain\Performance\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class PerformanceScore extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'evaluation_id', 'criterion_id', 'stage', 'score', 'comments', 'submitted_by_user_id'];

    protected $casts = ['score' => 'decimal:4'];
}
