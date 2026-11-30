<?php

namespace App\Application\Services;

use App\Events\EmployeeRequestStatusChanged;
use BackedEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Translates "status column changed" on an employee-owned request model into the
 * Phase 14 domain event. Only decision-like target statuses are notified; the
 * employee's own submission is not echoed back to them.
 */
class RequestStatusChangeDetector
{
    /**
     * @param  list<string>  $notifiableStatuses
     */
    public function handle(Model $model, string $requestType, array $notifiableStatuses): void
    {
        if (! $model->wasChanged('status')) {
            return;
        }

        $to = $this->value($model->getAttribute('status'));
        $from = $this->value($model->getOriginal('status'));

        if (! in_array($to, $notifiableStatuses, true)
            || $model->getAttribute('company_id') === null
            || $model->getAttribute('employee_id') === null) {
            return;
        }

        EmployeeRequestStatusChanged::dispatch(
            $requestType,
            (int) $model->getAttribute('company_id'),
            (int) $model->getKey(),
            (int) $model->getAttribute('employee_id'),
            $from,
            $to,
            (string) Str::uuid(),
        );
    }

    private function value(mixed $status): string
    {
        return $status instanceof BackedEnum ? (string) $status->value : (string) $status;
    }
}
