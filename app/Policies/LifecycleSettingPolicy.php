<?php

namespace App\Policies;

class LifecycleSettingPolicy extends LifecyclePolicy
{
    protected function prefix(): string
    {
        return 'lifecycle_settings';
    }
}
