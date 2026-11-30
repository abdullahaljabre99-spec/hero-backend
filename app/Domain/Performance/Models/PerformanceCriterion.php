<?php

namespace App\Domain\Performance\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class PerformanceCriterion extends Model
{
    use BelongsToCompany;

    protected $table = 'performance_criteria';

    protected $fillable = ['company_id', 'template_id', 'name', 'description', 'weight', 'evaluation_method', 'sort_order'];

    protected $casts = ['weight' => 'decimal:4'];
}
