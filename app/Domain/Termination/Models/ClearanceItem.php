<?php

namespace App\Domain\Termination\Models;

use App\Domain\Termination\Concerns\ScopedToCompany;
use App\Domain\Termination\Enums\ClearanceItemStatus;
use Illuminate\Database\Eloquent\Model;

class ClearanceItem extends Model
{
    use ScopedToCompany;

    protected $fillable = [
        'company_id', 'termination_case_id', 'clearance_item_definition_id', 'name', 'category', 'is_required',
        'required_document_type_id', 'responsible_user_id', 'status', 'notes', 'resolved_on', 'resolved_by_user_id',
        'resolved_at', 'deduction_amount', 'deduction_currency', 'supporting_document_id', 'supporting_reference',
    ];

    protected function casts(): array
    {
        return [
            'status' => ClearanceItemStatus::class,
            'is_required' => 'boolean',
            'resolved_on' => 'date',
            'resolved_at' => 'datetime',
            'deduction_amount' => 'decimal:2',
        ];
    }
}
