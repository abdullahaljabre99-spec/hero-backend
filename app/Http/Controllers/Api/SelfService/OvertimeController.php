<?php

namespace App\Http\Controllers\Api\SelfService;

use App\Application\Queries\SelfService\OwnRecordQuery;
use App\Domain\Overtime\Models\OvertimeAssignment;
use App\Domain\Overtime\Models\OvertimeResult;
use App\Http\Controllers\Api\SelfService\Concerns\ResolvesSelfService;
use App\Http\Controllers\Controller;
use App\Http\Resources\OvertimeAssignmentResource;
use App\Http\Resources\OvertimeResultResource;
use Illuminate\Http\JsonResponse;

/**
 * Read-only: overtime is assigned by a manager and approved by HR (docs/CLAUDE.md
 * §20); an employee neither creates nor decides payable overtime.
 */
class OvertimeController extends Controller
{
    use ResolvesSelfService;

    public function assignments(OwnRecordQuery $own): JsonResponse
    {
        $rows = $own->for(OvertimeAssignment::class, $this->ctx())->with('result')->orderByDesc('date')->paginate($this->perPage());

        return OvertimeAssignmentResource::collection($rows)->response();
    }

    public function results(OwnRecordQuery $own): JsonResponse
    {
        $rows = $own->for(OvertimeResult::class, $this->ctx())->orderByDesc('date')->paginate($this->perPage());

        return OvertimeResultResource::collection($rows)->response();
    }
}
