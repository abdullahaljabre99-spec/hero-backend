<?php

use App\Domain\Workflow\Enums\WorkflowState;
use App\Domain\Workflow\Exceptions\InvalidWorkflowTransitionException;
use App\Domain\Workflow\WorkflowStateMachine;

test('valid transitions are allowed', function () {
    $machine = new WorkflowStateMachine;

    expect($machine->canTransition(WorkflowState::PendingApproval, WorkflowState::Approved))->toBeTrue();
    expect($machine->canTransition(WorkflowState::PendingApproval, WorkflowState::PendingApproval))->toBeTrue();
    expect($machine->canTransition(WorkflowState::Approved, WorkflowState::Executed))->toBeTrue();
    expect($machine->canTransition(WorkflowState::Executed, WorkflowState::Completed))->toBeTrue();
    expect($machine->canTransition(WorkflowState::Completed, WorkflowState::Closed))->toBeTrue();
});

test('invalid transitions are rejected', function () {
    $machine = new WorkflowStateMachine;

    expect($machine->canTransition(WorkflowState::Draft, WorkflowState::Approved))->toBeFalse();
    expect($machine->canTransition(WorkflowState::Rejected, WorkflowState::Approved))->toBeFalse();
    expect($machine->canTransition(WorkflowState::Closed, WorkflowState::Draft))->toBeFalse();
});

test('terminal states have no outgoing transitions', function () {
    $machine = new WorkflowStateMachine;

    foreach ([WorkflowState::Rejected, WorkflowState::Cancelled, WorkflowState::Closed] as $terminal) {
        foreach (WorkflowState::cases() as $target) {
            expect($machine->canTransition($terminal, $target))->toBeFalse();
        }
    }
});

test('assertCanTransition throws on an invalid transition', function () {
    $machine = new WorkflowStateMachine;

    expect(fn () => $machine->assertCanTransition(WorkflowState::Closed, WorkflowState::Draft))
        ->toThrow(InvalidWorkflowTransitionException::class);
});
