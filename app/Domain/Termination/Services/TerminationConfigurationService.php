<?php

namespace App\Domain\Termination\Services;

use App\Domain\FinancialRequest\Models\FinancialRequestType;
use App\Domain\Identity\Models\User;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Lifecycle\Models\DocumentType;
use App\Domain\Termination\Exceptions\TerminationException;
use App\Domain\Termination\Models\ClearanceItemDefinition;
use App\Domain\Termination\Models\TerminationLeaveRule;
use App\Domain\Termination\Models\TerminationLiabilityCategory;
use App\Domain\Termination\Models\TerminationReason;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Company-scoped writes for the Termination configuration vocabulary. Every referenced id is verified to
 * belong to the same company, so a client-supplied id from another tenant is rejected, never linked.
 */
class TerminationConfigurationService
{
    /** @param array<string, mixed> $data */
    public function saveReason(int $companyId, array $data, ?TerminationReason $reason = null): TerminationReason
    {
        try {
            if ($reason === null) {
                return TerminationReason::withoutGlobalScopes()->create($data + ['company_id' => $companyId])->fresh();
            }
            $reason->update($data);

            return $reason->fresh();
        } catch (UniqueConstraintViolationException) {
            throw TerminationException::clearanceItemInvalid('A termination reason with this code already exists.');
        }
    }

    /** @param array<string, mixed> $data */
    public function saveDefinition(int $companyId, array $data, ?ClearanceItemDefinition $definition = null): ClearanceItemDefinition
    {
        if (($data['required_document_type_id'] ?? null) !== null
            && ! DocumentType::withoutGlobalScopes()->where('company_id', $companyId)->whereKey($data['required_document_type_id'])->exists()) {
            throw TerminationException::clearanceItemInvalid('The required document type does not belong to this company.');
        }

        if (($data['default_responsible_user_id'] ?? null) !== null
            && ! User::query()->where('company_id', $companyId)->whereKey($data['default_responsible_user_id'])->exists()) {
            throw TerminationException::clearanceItemInvalid('The default responsible user does not belong to this company.');
        }

        try {
            if ($definition === null) {
                return ClearanceItemDefinition::withoutGlobalScopes()->create($data + ['company_id' => $companyId])->fresh();
            }
            $definition->update($data);

            return $definition->fresh();
        } catch (UniqueConstraintViolationException) {
            throw TerminationException::clearanceItemInvalid('A clearance item with this code already exists.');
        }
    }

    /** @param array<int, int> $leaveTypeIds @return array<int, int> */
    public function syncLeaveTypes(int $companyId, array $leaveTypeIds): array
    {
        $valid = LeaveType::withoutGlobalScopes()->where('company_id', $companyId)->whereIn('id', $leaveTypeIds)->pluck('id')->all();
        if (count($valid) !== count($leaveTypeIds)) {
            throw TerminationException::clearanceItemInvalid('Every leave type must belong to this company.');
        }

        DB::transaction(function () use ($companyId, $leaveTypeIds) {
            TerminationLeaveRule::withoutGlobalScopes()->where('company_id', $companyId)->whereNotIn('leave_type_id', $leaveTypeIds)->delete();
            foreach ($leaveTypeIds as $id) {
                TerminationLeaveRule::withoutGlobalScopes()->firstOrCreate(['company_id' => $companyId, 'leave_type_id' => $id]);
            }
        });

        return TerminationLeaveRule::withoutGlobalScopes()->where('company_id', $companyId)->orderBy('leave_type_id')->pluck('leave_type_id')->all();
    }

    /** @param array<int, array{financial_request_type_id: int, category: string}> $rows */
    public function syncLiabilityCategories(int $companyId, array $rows): array
    {
        $ids = array_column($rows, 'financial_request_type_id');
        $valid = FinancialRequestType::withoutGlobalScopes()->where('company_id', $companyId)->whereIn('id', $ids)->pluck('id')->all();
        if (count($valid) !== count($ids)) {
            throw TerminationException::clearanceItemInvalid('Every financial request type must belong to this company.');
        }

        DB::transaction(function () use ($companyId, $rows, $ids) {
            TerminationLiabilityCategory::withoutGlobalScopes()->where('company_id', $companyId)->whereNotIn('financial_request_type_id', $ids)->delete();
            foreach ($rows as $row) {
                TerminationLiabilityCategory::withoutGlobalScopes()->updateOrCreate(
                    ['company_id' => $companyId, 'financial_request_type_id' => $row['financial_request_type_id']],
                    ['category' => $row['category']]
                );
            }
        });

        return TerminationLiabilityCategory::withoutGlobalScopes()->where('company_id', $companyId)->orderBy('financial_request_type_id')
            ->get(['financial_request_type_id', 'category'])->toArray();
    }
}
