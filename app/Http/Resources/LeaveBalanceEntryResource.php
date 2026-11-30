<?php

namespace App\Http\Resources;

use App\Domain\Leave\Enums\LeaveBalanceEntryType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LeaveBalanceEntryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'leave_balance_account_id' => $this->leave_balance_account_id,
            'entry_type' => $this->entry_type instanceof LeaveBalanceEntryType
                ? $this->entry_type->value
                : $this->entry_type,
            'amount_days' => (float) $this->amount_days,
            'source_type' => $this->source_type,
            'source_id' => $this->source_id,
            'reason' => $this->reason,
            'actor_user_id' => $this->actor_user_id,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
