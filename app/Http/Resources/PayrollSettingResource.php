<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PayrollSettingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'company_id' => $this->company_id,
            'standard_month_days' => (int) $this->standard_month_days,
            'standard_hours_per_day' => $this->standard_hours_per_day,
            'overtime_rate_multiplier' => $this->overtime_rate_multiplier,
            'late_deduction_method' => $this->late_deduction_method,
            'late_deduction_rate_multiplier' => $this->late_deduction_rate_multiplier,
            'absence_deduction_method' => $this->absence_deduction_method,
            'absence_deduction_rate_multiplier' => $this->absence_deduction_rate_multiplier,
            'abnormal_salary_variance_percent' => (int) $this->abnormal_salary_variance_percent,
            'block_on_missing_salary' => (bool) $this->block_on_missing_salary,
            'block_on_missing_attendance' => (bool) $this->block_on_missing_attendance,
            'block_on_abnormal_salary' => (bool) $this->block_on_abnormal_salary,
            'block_on_unapproved_overtime' => (bool) $this->block_on_unapproved_overtime,
            'block_on_loan_without_repayment_plan' => (bool) $this->block_on_loan_without_repayment_plan,
            'calculation_profiles' => $this->calculation_profiles ?? [
                [
                    'id' => 'default',
                    'name' => 'الطريقة الافتراضية',
                    'absence_deduction_rate' => (float) $this->absence_deduction_rate_multiplier,
                    'late_deduction_rate' => (float) $this->late_deduction_rate_multiplier,
                    'early_exit_deduction_rate' => 1,
                    'first_deduction_rate' => 1,
                    'second_deduction_rate' => 1,
                    'holiday_deduction_rate' => 1,
                    'standard_hours_per_day' => (float) $this->standard_hours_per_day,
                    'standard_month_days' => (int) $this->standard_month_days,
                    'absence_deduction_method' => $this->absence_deduction_method,
                    'late_deduction_method' => $this->late_deduction_method,
                    'early_exit_deduction_method' => 'none',
                ],
            ],
            'employee_profile_assignments' => $this->employee_profile_assignments ?? [],
        ];
    }
}
