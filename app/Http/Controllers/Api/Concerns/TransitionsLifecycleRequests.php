<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Application\Actions\Lifecycle\TransitionLifecycleRequestAction;
use App\Domain\Lifecycle\Enums\LifecycleRequestStatus;
use App\Domain\Lifecycle\Exceptions\LifecycleException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Authorization + state transition for submit / approve / reject / cancel,
 * shared by salary changes, promotions and transfers. Returns the updated
 * model, or the error response when the transition is not allowed.
 */
trait TransitionsLifecycleRequests
{
    use RendersLifecycleErrors;

    protected function transitionRequest(
        Request $request,
        Model $model,
        string $ability,
        LifecycleRequestStatus $target,
        ?string $reason = null,
    ): Model|JsonResponse {
        $this->authorize($ability, $model);

        try {
            return app(TransitionLifecycleRequestAction::class)->execute($model, $target, $request->user()->id, $reason);
        } catch (LifecycleException $e) {
            return $this->lifecycleError($e);
        }
    }
}
