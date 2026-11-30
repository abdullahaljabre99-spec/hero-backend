<?php

namespace App\Http\Controllers\Api;

use App\Application\Actions\Performance\SavePerformanceTemplateAction;
use App\Domain\Company\Models\Company;
use App\Domain\Performance\Exceptions\PerformanceException;
use App\Domain\Performance\Models\PerformanceTemplate;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PerformanceTemplateController extends Controller
{
    private const CRITERION_RULES = [
        'criteria' => ['array', 'min:1'],
        'criteria.*.name' => ['required', 'string', 'max:255'],
        'criteria.*.description' => ['nullable', 'string'],
        'criteria.*.weight' => ['required', 'numeric', 'min:0', 'max:9999.9999'],
        'criteria.*.evaluation_method' => ['required', 'string', 'max:255'],
    ];

    public function index(Request $request, Company $company): JsonResponse
    {
        $this->authorize('viewAny', [PerformanceTemplate::class, $company]);

        $templates = PerformanceTemplate::forCompany($company->id)->with('criteria')->orderBy('name')->get();

        return response()->json(['data' => $templates->map(fn ($t) => $this->present($t))->all()]);
    }

    public function show(Company $company, int $template): JsonResponse
    {
        $record = PerformanceTemplate::forCompany($company->id)->with('criteria')->findOrFail($template);
        $this->authorize('view', $record);

        return response()->json(['data' => $this->present($record)]);
    }

    public function store(Request $request, Company $company, SavePerformanceTemplateAction $action): JsonResponse
    {
        $this->authorize('create', [PerformanceTemplate::class, $company]);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'self_assessment_enabled' => ['boolean'],
            'is_active' => ['boolean'],
            ...self::CRITERION_RULES,
            'criteria' => ['required', 'array', 'min:1'],
        ]);

        try {
            $template = $action->execute($company->id, $data);
        } catch (PerformanceException $e) {
            return response()->json(['error' => $e->code, 'message' => $e->getMessage()], $e->status);
        }

        return response()->json(['data' => $this->present($template)], 201);
    }

    public function update(Request $request, Company $company, int $template, SavePerformanceTemplateAction $action): JsonResponse
    {
        $record = PerformanceTemplate::forCompany($company->id)->findOrFail($template);
        $this->authorize('update', $record);

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'self_assessment_enabled' => ['boolean'],
            'is_active' => ['boolean'],
            ...self::CRITERION_RULES,
        ]);

        try {
            $updated = $action->execute($company->id, $data, $record);
        } catch (PerformanceException $e) {
            return response()->json(['error' => $e->code, 'message' => $e->getMessage()], $e->status);
        }

        return response()->json(['data' => $this->present($updated)]);
    }

    /** @return array<string, mixed> */
    private function present(PerformanceTemplate $template): array
    {
        return [
            'id' => $template->id,
            'name' => $template->name,
            'description' => $template->description,
            'self_assessment_enabled' => $template->self_assessment_enabled,
            'is_active' => $template->is_active,
            'criteria' => $template->criteria->map(fn ($c) => [
                'id' => $c->id,
                'name' => $c->name,
                'description' => $c->description,
                'weight' => $c->weight,
                'evaluation_method' => $c->evaluation_method,
            ])->all(),
        ];
    }
}
