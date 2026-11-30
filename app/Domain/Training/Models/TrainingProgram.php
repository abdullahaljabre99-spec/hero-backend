<?php

namespace App\Domain\Training\Models;

use Illuminate\Database\Eloquent\Model;

class TrainingProgram extends Model
{
    protected $fillable = [
        'company_id', 'title', 'provider', 'category', 'start_date', 'end_date',
        'hours', 'cost', 'status', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
            'hours' => 'decimal:2',
            'cost' => 'decimal:2',
        ];
    }
}
