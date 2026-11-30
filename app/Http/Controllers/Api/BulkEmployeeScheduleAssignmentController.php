<?php

namespace App\Http\Controllers\Api;

use App\Application\Actions\Shift\BulkAssignSchedulesAction;
use App\Domain\Company\Models\Company;
use App\Http\Controllers\Controller;
use App\Http\Requests\Shift\BulkAssignScheduleRequest;
use App\Http\Resources\EmployeeScheduleAssignmentResource;

class BulkEmployeeScheduleAssignmentController extends Controller
{
    public function store(
        BulkAssignScheduleRequest $request,
        Company $company,
        BulkAssignSchedulesAction $action,
    ) {
        $assignments = $action->execute($company, $request->validated());

        return EmployeeScheduleAssignmentResource::collection($assignments)
            ->response()
            ->setStatusCode(201);
    }
}
