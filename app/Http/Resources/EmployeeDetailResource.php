<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;

class EmployeeDetailResource extends EmployeeResource
{
    public function toArray(Request $request): array
    {
        return array_merge(parent::toArray($request), [
            'identity_number' => $this->identity_number,
            'father_name' => $this->father_name,
            'mother_name' => $this->mother_name,
            'phone_number' => $this->phone_number,
        ]);
    }
}
