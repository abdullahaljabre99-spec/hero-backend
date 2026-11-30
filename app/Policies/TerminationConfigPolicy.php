<?php

namespace App\Policies;

/** Reasons, clearance item definitions, payable leave types, liability classification and settings. */
class TerminationConfigPolicy extends LifecyclePolicy
{
    protected function prefix(): string
    {
        return 'termination_settings';
    }
}
