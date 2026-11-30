<?php

namespace App\Application\Actions\Performance;

use App\Domain\Performance\Exceptions\PerformanceException;
use App\Domain\Performance\Models\PerformanceTemplate;
use Illuminate\Support\Facades\DB;

/**
 * Creates or updates a company evaluation template with its criteria (spec Article 59: name,
 * description, weight, evaluation method). The meaning of weights is not defined by the
 * specification, so no normalisation or sum rule is enforced.
 */
class SavePerformanceTemplateAction
{
    /**
     * @param  array{name: string, description?: ?string, self_assessment_enabled?: bool, is_active?: bool, criteria?: array<int, array<string, mixed>>}  $data
     *
     * @throws PerformanceException
     */
    public function execute(int $companyId, array $data, ?PerformanceTemplate $template = null): PerformanceTemplate
    {
        return DB::transaction(function () use ($companyId, $data, $template) {
            if ($template !== null) {
                $template = PerformanceTemplate::forCompany($companyId)->lockForUpdate()->findOrFail($template->id);
            }

            $criteria = $data['criteria'] ?? null;

            if ($template === null && ($criteria === null || $criteria === [])) {
                throw PerformanceException::templateHasNoCriteria();
            }

            if ($template !== null && $criteria !== null && $template->evaluations()->exists()) {
                throw PerformanceException::templateInUse();
            }

            if ($criteria !== null && $criteria === []) {
                throw PerformanceException::templateHasNoCriteria();
            }

            $attributes = array_intersect_key($data, array_flip(['name', 'description', 'self_assessment_enabled', 'is_active']));

            if ($template === null) {
                $template = PerformanceTemplate::create($attributes + ['company_id' => $companyId]);
            } else {
                $template->fill($attributes)->save();
            }

            if ($criteria !== null) {
                $template->criteria()->delete();
                foreach (array_values($criteria) as $index => $criterion) {
                    $template->criteria()->create([
                        'company_id' => $companyId,
                        'name' => $criterion['name'],
                        'description' => $criterion['description'] ?? null,
                        'weight' => $criterion['weight'],
                        'evaluation_method' => $criterion['evaluation_method'],
                        'sort_order' => $index,
                    ]);
                }
            }

            return $template->load('criteria');
        });
    }
}
