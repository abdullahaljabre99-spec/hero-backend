<?php

namespace App\Policies;

use App\Domain\Identity\Models\User;
use App\Domain\Performance\Models\PerformanceEvaluation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class PerformanceTemplatePolicy extends LifecyclePolicy
{
    protected function prefix(): string
    {
        return 'performance';
    }

    public function view(User $user, Model $record): bool
    {
        if ($this->allows($user, $record->company_id, 'view') || $this->allows($user, $record->company_id, 'manage')) {
            return true;
        }

        foreach (PerformanceEvaluation::forCompany((int) $record->company_id)->where('template_id', $record->id)->get() as $evaluation) {
            if (Gate::forUser($user)->check('view', $evaluation)) {
                return true;
            }
        }

        return false;
    }

    public function update(User $user, Model $record): bool
    {
        return $this->allows($user, $record->company_id, 'manage');
    }
}
