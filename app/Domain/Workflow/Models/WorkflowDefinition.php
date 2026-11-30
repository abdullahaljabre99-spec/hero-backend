<?php

namespace App\Domain\Workflow\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use Database\Factories\WorkflowDefinitionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WorkflowDefinition extends Model
{
    use BelongsToCompany, HasFactory;

    protected $fillable = [
        'company_id',
        'operation_type',
        'name',
        'version',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
        ];
    }

    protected static function newFactory()
    {
        return WorkflowDefinitionFactory::new();
    }

    public function conditionSets(): HasMany
    {
        return $this->hasMany(WorkflowConditionSet::class);
    }
}
