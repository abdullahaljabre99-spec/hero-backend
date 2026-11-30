<?php

namespace App\Policies;

use App\Policies\Concerns\AuthorizesOrganizationStructure;

class BranchPolicy
{
    use AuthorizesOrganizationStructure;
}
