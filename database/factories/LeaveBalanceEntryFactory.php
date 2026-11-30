<?php

namespace Database\Factories;

use App\Domain\Company\Models\Company;
use App\Domain\Leave\Enums\LeaveBalanceEntryType;
use App\Domain\Leave\Models\LeaveBalanceAccount;
use App\Domain\Leave\Models\LeaveBalanceEntry;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LeaveBalanceEntry>
 */
class LeaveBalanceEntryFactory extends Factory
{
    protected $model = LeaveBalanceEntry::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'leave_balance_account_id' => LeaveBalanceAccount::factory(),
            'entry_type' => LeaveBalanceEntryType::Entitlement,
            'amount_days' => 21,
            'source_type' => null,
            'source_id' => null,
            'reason' => 'Annual entitlement grant',
            'actor_user_id' => null,
            'created_at' => now(),
        ];
    }
}
