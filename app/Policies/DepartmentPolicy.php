<?php

namespace App\Policies;

use App\Policies\Concerns\AuthorizesOrganizationStructure;

class DepartmentPolicy
{
    use AuthorizesOrganizationStructure;
}
