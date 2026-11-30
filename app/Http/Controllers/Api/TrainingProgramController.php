<?php

namespace App\Http\Controllers\Api;

use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\User;
use App\Domain\Training\Models\TrainingProgram;
use App\Http\Controllers\Controller;
use App\Http\Resources\TrainingProgramResource;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TrainingProgramController extends Controller
{
    public function index(Request $request, Company $company, ReportAccess $access)
    {
        $this->authorizeCompanyPermission($request->user(), $company, $access, ['training.view', 'training.manage']);
        $filters = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'status' => ['sometimes', 'nullable', Rule::in(['planned', 'in_progress', 'completed', 'cancelled'])],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $records = TrainingProgram::query()->where('company_id', $company->id)
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['search'] ?? null, function ($query, $search): void {
                $query->where(fn ($q) => $q->where('title', 'like', "%{$search}%")
                    ->orWhere('provider', 'like', "%{$search}%")
                    ->orWhere('category', 'like', "%{$search}%"));
            })
            ->orderByDesc('start_date')->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 25));

        return TrainingProgramResource::collection($records);
    }

    public function store(Request $request, Company $company, ReportAccess $access)
    {
        $this->authorizeCompanyPermission($request->user(), $company, $access, ['training.manage']);
        $record = TrainingProgram::query()->create([
            ...$this->validated($request),
            'company_id' => $company->id,
        ]);

        return (new TrainingProgramResource($record))->response()->setStatusCode(201);
    }

    public function update(Request $request, Company $company, TrainingProgram $trainingProgram, ReportAccess $access)
    {
        abort_unless((int) $trainingProgram->company_id === (int) $company->id, 404);
        $this->authorizeCompanyPermission($request->user(), $company, $access, ['training.manage']);
        $trainingProgram->update($this->validated($request, partial: true));

        return new TrainingProgramResource($trainingProgram->fresh());
    }

    public function destroy(Request $request, Company $company, TrainingProgram $trainingProgram, ReportAccess $access)
    {
        abort_unless((int) $trainingProgram->company_id === (int) $company->id, 404);
        $this->authorizeCompanyPermission($request->user(), $company, $access, ['training.manage']);
        $trainingProgram->delete();

        return response()->noContent();
    }

    private function validated(Request $request, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'title' => [$required, 'string', 'max:180'],
            'provider' => ['sometimes', 'nullable', 'string', 'max:180'],
            'category' => ['sometimes', 'nullable', 'string', 'max:100'],
            'start_date' => [$required, 'date'],
            'end_date' => ['sometimes', 'nullable', 'date', 'after_or_equal:start_date'],
            'hours' => [$required, 'numeric', 'min:0', 'max:10000'],
            'cost' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'status' => ['sometimes', Rule::in(['planned', 'in_progress', 'completed', 'cancelled'])],
            'notes' => ['sometimes', 'nullable', 'string', 'max:4000'],
        ]);
    }

    /** @param list<string> $permissions */
    private function authorizeCompanyPermission(User $user, Company $company, ReportAccess $access, array $permissions): void
    {
        foreach ($permissions as $permission) {
            if ($access->hasScope($user, $company->id, $permission)
                && $access->scopeFor($user, $company->id, $permission)->companyWide) {
                return;
            }
        }

        abort(403, 'A company-wide training permission is required.');
    }
}
