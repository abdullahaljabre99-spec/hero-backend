<?php

namespace App\Policies;

class ContractPolicy extends LifecyclePolicy
{
    protected function prefix(): string
    {
        return 'contracts';
    }
}
