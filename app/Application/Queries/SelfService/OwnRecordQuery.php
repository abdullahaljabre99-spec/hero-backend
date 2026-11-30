<?php

namespace App\Application\Queries\SelfService;

use App\Application\Context\SelfServiceContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Every self-service read starts here: rows are filtered by the company AND
 * employee of the authenticated user, never by identifiers from the request.
 * A record belonging to anyone else is therefore indistinguishable from a
 * missing one (404), so ids cannot be probed (IDOR).
 *
 * @template TModel of Model
 */
class OwnRecordQuery
{
    /**
     * @param  class-string<TModel>  $modelClass
     * @return Builder<TModel>
     */
    public function for(string $modelClass, SelfServiceContext $ctx, string $employeeColumn = 'employee_id'): Builder
    {
        /** @var Model $model */
        $model = new $modelClass;

        return $modelClass::withoutGlobalScopes()
            ->where($model->getTable().'.company_id', $ctx->companyId)
            ->where($model->getTable().'.'.$employeeColumn, $ctx->employeeId());
    }
}
