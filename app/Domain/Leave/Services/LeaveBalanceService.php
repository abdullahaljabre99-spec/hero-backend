<?php

namespace App\Domain\Leave\Services;

use App\Domain\Employee\Models\Employee;
use App\Domain\Leave\Enums\LeaveBalanceEntryType;
use App\Domain\Leave\Models\LeaveBalanceAccount;
use App\Domain\Leave\Models\LeaveBalanceEntry;
use App\Domain\Leave\Models\LeaveRequest;
use App\Domain\Leave\Models\LeaveType;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * docs/DATABASE.md §21: ledger-oriented balance structure — entries make
 * history auditable and avoid silently rewriting balances. This service is
 * the *only* place account running totals (leave_balance_accounts.*_days)
 * are written; every mutation goes through postEntry() so the ledger and the
 * cached totals can never drift apart.
 *
 * Formula (docs/MODULES.md §15, verbatim):
 *   available = entitlement + carried + adjustments - used - reserved
 *
 * Reconciliation note: DATABASE.md §21 also lists "opening" and "earned" as
 * distinct entry types, but the documented formula above has no separate
 * term for them. This service records them as their own entry_type for
 * ledger/audit granularity (full traceability per §21's stated goal) while
 * folding their amount into entitlement_days for the purposes of the
 * documented available-balance formula — reconciling the two sections of
 * DATABASE.md §20-21 without inventing a new, undocumented formula term.
 * See PHASE_7_IMPLEMENTATION_REPORT.md "Decisions".
 */
class LeaveBalanceService
{
    public function findOrCreateAccount(int $companyId, int $employeeId, int $leaveTypeId, int $periodYear): LeaveBalanceAccount
    {
        // Validate both tenant-owned parents before attempting to create the
        // account. This turns cross-company references into deterministic
        // application-level not-found errors instead of relying on a later
        // composite FK violation.
        Employee::query()->where('company_id', $companyId)->findOrFail($employeeId);
        LeaveType::forCompany($companyId)->findOrFail($leaveTypeId);

        $find = fn () => LeaveBalanceAccount::forCompany($companyId)
            ->where('employee_id', $employeeId)
            ->where('leave_type_id', $leaveTypeId)
            ->where('period_year', $periodYear)
            ->first();

        $existing = $find();
        if ($existing !== null) {
            return $this->grantInitialEntitlement($existing, $companyId, $employeeId, $leaveTypeId, $periodYear);
        }

        // Creation is safe under concurrency (F-04): the unique index
        // (company, employee, leave type, period year) is the arbiter. If a concurrent request
        // inserted the account between our read and our insert, the loser re-reads the winner's row
        // instead of failing. (On MySQL/InnoDB a duplicate-key error does not abort the enclosing
        // transaction, so the re-read is valid inside the caller's transaction.)
        try {
            return DB::transaction(function () use ($companyId, $employeeId, $leaveTypeId, $periodYear) {
                $account = LeaveBalanceAccount::create([
                    'company_id' => $companyId,
                    'employee_id' => $employeeId,
                    'leave_type_id' => $leaveTypeId,
                    'period_year' => $periodYear,
                ]);

                return $this->grantInitialEntitlement($account, $companyId, $employeeId, $leaveTypeId, $periodYear);
            });
        } catch (UniqueConstraintViolationException $e) {
            return $find() ?? throw $e;
        }
    }

    private function grantInitialEntitlement(
        LeaveBalanceAccount $account,
        int $companyId,
        int $employeeId,
        int $leaveTypeId,
        int $periodYear,
    ): LeaveBalanceAccount {
        return DB::transaction(function () use ($account, $companyId, $employeeId, $leaveTypeId, $periodYear) {
            $locked = $this->lockAccount($account->id);
            $hasEntitlement = LeaveBalanceEntry::query()
                ->where('leave_balance_account_id', $locked->id)
                ->where('entry_type', LeaveBalanceEntryType::Entitlement->value)
                ->exists();

            if ($periodYear >= (int) now()->year) {
                $employee = Employee::query()->where('company_id', $companyId)->findOrFail($employeeId);
                $leaveType = LeaveType::forCompany($companyId)->findOrFail($leaveTypeId);
                $entitlement = $leaveType->annualEntitlementFor($employee, $periodYear);

                if ($leaveType->carryover_rule !== 'none' && $periodYear > 1) {
                    $previousYear = $periodYear - 1;
                    $previousAccount = LeaveBalanceAccount::forCompany($companyId)
                        ->where('employee_id', $employeeId)
                        ->where('leave_type_id', $leaveTypeId)
                        ->where('period_year', $previousYear)
                        ->first();
                    if ($previousAccount !== null) {
                        $carryoverReason = "Carryover from {$previousYear}";
                        $alreadyCarried = LeaveBalanceEntry::query()
                            ->where('leave_balance_account_id', $locked->id)
                            ->where('entry_type', LeaveBalanceEntryType::Carried->value)
                            ->where('reason', $carryoverReason)
                            ->exists();
                        if (! $alreadyCarried) {
                            $remaining = $previousAccount->recomputeAvailable();
                            if ($remaining > 0) {
                                $days = $leaveType->carryover_rule === 'capped'
                                    ? min($remaining, (float) ($leaveType->carryover_max_days ?? 0))
                                    : $remaining;
                                if ($days > 0) {
                                    $this->carryForward($locked, $days, $carryoverReason);
                                }
                            }
                        }
                    }
                }

                if ($leaveType->accrual_method === 'annual_grant' && ! $hasEntitlement && $entitlement > 0) {
                    $this->grantEntitlement($locked, $entitlement, "Annual entitlement for {$periodYear}");
                } elseif ($leaveType->accrual_method === 'monthly_accrual' && $periodYear === (int) now()->year && $entitlement > 0) {
                    $monthlyAmount = round($entitlement / 12, 2);
                    $month = (int) now()->month;

                    for ($earnedMonth = 1; $earnedMonth <= $month; $earnedMonth++) {
                        $reason = sprintf('Monthly leave accrual %d-%02d', $periodYear, $earnedMonth);
                        $alreadyEarned = LeaveBalanceEntry::query()
                            ->where('leave_balance_account_id', $locked->id)
                            ->where('entry_type', LeaveBalanceEntryType::Earned->value)
                            ->where('reason', $reason)
                            ->exists();

                        if (! $alreadyEarned) {
                            $days = $earnedMonth === 12
                                ? round($entitlement - $monthlyAmount * 11, 2)
                                : $monthlyAmount;
                            $this->postAccrual($locked, $days, $reason);
                        }
                    }
                }
            }

            return $locked->fresh();
        });
    }

    /**
     * Re-reads the account row with a pessimistic write lock (SELECT ... FOR UPDATE on MySQL/InnoDB).
     * Must be called inside a transaction; the lock is held until that transaction ends. Every
     * availability decision and every ledger posting for an account is made on this locked copy,
     * never on a stale in-memory model.
     */
    public function lockAccount(int $accountId): LeaveBalanceAccount
    {
        return LeaveBalanceAccount::query()->whereKey($accountId)->lockForUpdate()->firstOrFail();
    }

    public function grantOpeningBalance(LeaveBalanceAccount $account, float $days, ?string $reason = null, ?int $actorUserId = null): void
    {
        $this->postEntry($account, LeaveBalanceEntryType::Opening, $days, null, $reason, $actorUserId);
    }

    public function grantEntitlement(LeaveBalanceAccount $account, float $days, ?string $reason = null, ?int $actorUserId = null): void
    {
        $this->postEntry($account, LeaveBalanceEntryType::Entitlement, $days, null, $reason, $actorUserId);
    }

    public function postAccrual(LeaveBalanceAccount $account, float $days, ?string $reason = null): void
    {
        $this->postEntry($account, LeaveBalanceEntryType::Earned, $days, null, $reason);
    }

    public function carryForward(LeaveBalanceAccount $account, float $days, ?string $reason = null): void
    {
        $this->postEntry($account, LeaveBalanceEntryType::Carried, $days, null, $reason);
    }

    public function manualAdjustment(LeaveBalanceAccount $account, float $signedDays, string $reason, int $actorUserId): void
    {
        $this->postEntry($account, LeaveBalanceEntryType::Adjustment, $signedDays, null, $reason, $actorUserId);
    }

    /**
     * Called on leave submission — reserves the requested days so they
     * cannot be double-booked by a concurrent request, without yet
     * consuming them (consumption happens on approval).
     */
    public function reserve(LeaveBalanceAccount $account, float $days, LeaveRequest $request): void
    {
        $this->postEntry($account, LeaveBalanceEntryType::Reserved, $days, $request);
    }

    /**
     * Called on approval — releases the reservation and posts the actual
     * consumption, in one transaction so the ledger never shows a state
     * where both are simultaneously outstanding.
     */
    public function consumeReservation(LeaveBalanceAccount $account, float $days, LeaveRequest $request): void
    {
        DB::transaction(function () use ($account, $days, $request) {
            $this->postEntry($account, LeaveBalanceEntryType::Released, $days, $request);
            $this->postEntry($account, LeaveBalanceEntryType::Used, $days, $request);
        });
    }

    /**
     * Called on rejection of a still-pending (reserved-only) request —
     * docs/WORKFLOWS.md §8: "balance is not consumed" on reject.
     */
    public function releaseReservation(LeaveBalanceAccount $account, float $days, LeaveRequest $request): void
    {
        $this->postEntry($account, LeaveBalanceEntryType::Released, $days, $request);
    }

    /**
     * Cancellation of an already-approved (consumed) leave — docs/WORKFLOWS.md
     * §8: "restore relevant balance" on cancellation. Restores by posting an
     * equal-and-opposite credit against the original debit, never by editing
     * the original `used` entry.
     */
    public function restoreConsumed(LeaveBalanceAccount $account, float $days, LeaveRequest $request): void
    {
        $this->postEntry($account, LeaveBalanceEntryType::Adjustment, $days, $request, 'Cancellation reversal of consumed leave');
    }

    public function availableBalance(LeaveBalanceAccount $account): float
    {
        return $account->recomputeAvailable();
    }

    /**
     * The ONLY writer of ledger entries and running totals (F-04):
     *  - runs in a transaction and re-loads the account row FOR UPDATE, so concurrent postings for
     *    the same account serialize and each one applies its delta to the up-to-date totals (a stale
     *    in-memory model can no longer overwrite another request's reservation);
     *  - entries that reference a source request are idempotent per (account, entry type, source): a
     *    repeated reserve/release/use/restore for the same request is a no-op, so a request can
     *    never be reserved or consumed twice (a unique index backs this up at the database level);
     *  - the caller's $account instance is refreshed from the locked row afterwards.
     */
    private function postEntry(
        LeaveBalanceAccount $account,
        LeaveBalanceEntryType $type,
        float $days,
        ?LeaveRequest $source = null,
        ?string $reason = null,
        ?int $actorUserId = null,
    ): void {
        DB::transaction(function () use ($account, $type, $days, $source, $reason, $actorUserId) {
            $locked = $this->lockAccount($account->id);

            if ($source !== null && LeaveBalanceEntry::query()
                ->where('leave_balance_account_id', $locked->id)
                ->where('entry_type', $type->value)
                ->where('source_type', LeaveRequest::class)
                ->where('source_id', $source->id)
                ->exists()) {
                $account->setRawAttributes($locked->getAttributes(), true);

                return; // already posted for this request: idempotent no-op
            }

            // Manual adjustments are explicitly signed business corrections:
            // positive adds balance, negative removes balance. Other entry
            // types use their fixed credit/debit semantics.
            $signed = $type === LeaveBalanceEntryType::Adjustment
                ? $days
                : ($type->isCredit() ? abs($days) : -abs($days));

            LeaveBalanceEntry::create([
                'company_id' => $locked->company_id,
                'leave_balance_account_id' => $locked->id,
                'entry_type' => $type,
                'amount_days' => $signed,
                'source_type' => $source ? LeaveRequest::class : null,
                'source_id' => $source?->id,
                'reason' => $reason,
                'actor_user_id' => $actorUserId,
                'created_at' => now(),
            ]);

            $this->applyToRunningTotals($locked, $type, $signed);
            $locked->available_days = $locked->recomputeAvailable();
            $locked->save();

            $account->setRawAttributes($locked->getAttributes(), true);
        });
    }

    private function applyToRunningTotals(LeaveBalanceAccount $account, LeaveBalanceEntryType $type, float $signed): void
    {
        match ($type) {
            LeaveBalanceEntryType::Opening => $account->opening_days += $signed,
            LeaveBalanceEntryType::Entitlement => $account->entitlement_days += $signed,
            LeaveBalanceEntryType::Earned => $account->earned_days += $signed,
            LeaveBalanceEntryType::Carried => $account->carried_days += $signed,
            LeaveBalanceEntryType::Used => $account->used_days += abs($signed),
            LeaveBalanceEntryType::Reserved => $account->reserved_days += abs($signed),
            LeaveBalanceEntryType::Released => $account->reserved_days = max(0, $account->reserved_days - abs($signed)),
            LeaveBalanceEntryType::Adjustment => $account->adjustment_days += $signed,
        };

        // Opening and earned fold into entitlement_days too — the documented
        // available-balance formula (MODULES.md §15) has no separate term
        // for them (see class docblock reconciliation note).
        if (in_array($type, [LeaveBalanceEntryType::Opening, LeaveBalanceEntryType::Earned], true)) {
            $account->entitlement_days += $signed;
        }
    }
}
