<?php

use App\Domain\Overtime\Enums\OvertimeAssignmentStatus;
use App\Domain\Overtime\Enums\OvertimeResultStatus;
use App\Domain\Overtime\Models\OvertimeRule;

test('OvertimeRule rounds nearest/up/down at the configured increment', function () {
    $nearest = new OvertimeRule(['rounding_method' => 'nearest', 'rounding_increment_minutes' => 15]);
    $up = new OvertimeRule(['rounding_method' => 'up', 'rounding_increment_minutes' => 15]);
    $down = new OvertimeRule(['rounding_method' => 'down', 'rounding_increment_minutes' => 15]);

    expect($nearest->round(92))->toBe(90);
    expect($nearest->round(98))->toBe(105);
    expect($up->round(91))->toBe(105);
    expect($down->round(104))->toBe(90);
});

test('OvertimeRule falls back to an increment of 1 when misconfigured as 0', function () {
    $rule = new OvertimeRule(['rounding_method' => 'nearest', 'rounding_increment_minutes' => 0]);

    expect($rule->round(37))->toBe(37);
});

test('OvertimeAssignmentStatus only allows the documented transitions', function () {
    expect(OvertimeAssignmentStatus::Draft->canTransitionTo(OvertimeAssignmentStatus::PendingHr))->toBeTrue();
    expect(OvertimeAssignmentStatus::PendingHr->canTransitionTo(OvertimeAssignmentStatus::Approved))->toBeTrue();
    expect(OvertimeAssignmentStatus::PendingHr->canTransitionTo(OvertimeAssignmentStatus::Returned))->toBeTrue();
    expect(OvertimeAssignmentStatus::Returned->canTransitionTo(OvertimeAssignmentStatus::PendingHr))->toBeTrue();

    expect(OvertimeAssignmentStatus::Approved->canTransitionTo(OvertimeAssignmentStatus::PendingHr))->toBeFalse();
    expect(OvertimeAssignmentStatus::Rejected->canTransitionTo(OvertimeAssignmentStatus::Approved))->toBeFalse();
    expect(OvertimeAssignmentStatus::Cancelled->isTerminal())->toBeTrue();
    expect(OvertimeAssignmentStatus::Rejected->isTerminal())->toBeTrue();
    expect(OvertimeAssignmentStatus::Draft->isTerminal())->toBeFalse();
});

test('OvertimeResultStatus only reaches approved_for_payroll from pending_hours_approval, never further', function () {
    expect(OvertimeResultStatus::PendingHoursApproval->canTransitionTo(OvertimeResultStatus::ApprovedForPayroll))->toBeTrue();
    expect(OvertimeResultStatus::PendingHoursApproval->canTransitionTo(OvertimeResultStatus::Rejected))->toBeTrue();
    expect(OvertimeResultStatus::InsufficientEvidence->canTransitionTo(OvertimeResultStatus::PendingHoursApproval))->toBeTrue();
    expect(OvertimeResultStatus::PendingCalculation->canTransitionTo(OvertimeResultStatus::InsufficientEvidence))->toBeTrue();

    // Phase 8 boundary: approved_for_payroll and rejected are terminal in
    // this phase — "paid"/"closed" do not exist as reachable states here.
    expect(OvertimeResultStatus::ApprovedForPayroll->isTerminal())->toBeTrue();
    expect(OvertimeResultStatus::ApprovedForPayroll->allowedNextStates())->toBe([]);
    expect(OvertimeResultStatus::Rejected->allowedNextStates())->toBe([]);
});
