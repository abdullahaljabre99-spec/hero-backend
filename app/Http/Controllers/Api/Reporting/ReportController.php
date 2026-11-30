<?php

namespace App\Http\Controllers\Api\Reporting;

use App\Application\Queries\Reporting\ReportRunner;
use App\Application\Services\Reporting\CsvExporter;
use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Company\Models\Company;
use App\Domain\Reporting\Reporting;
use App\Domain\Reporting\Services\ReportRegistry;
use App\Http\Controllers\Controller;
use App\Http\Requests\Reporting\ReportFilterRequest;
use App\Http\Resources\ReportCatalogueResource;
use App\Http\Resources\ReportResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Phase 15 reports (docs/MODULES.md §32). Read-only. Company comes from the
 * route and must be the caller's own company (ReportAccess); the caller's data
 * and report-specific permission scopes restrict the employees visible in
 * both the JSON report and CSV export.
 */
class ReportController extends Controller
{
    public function __construct(
        private readonly ReportRegistry $registry,
        private readonly ReportRunner $runner,
        private readonly ReportAccess $access,
    ) {}

    public function index(Request $request, Company $company): AnonymousResourceCollection
    {
        $this->authorize('viewAnyReport', [Reporting::class, $company]);

        $can = fn (string $p) => $this->access->hasScope($request->user(), $company->id, $p);
        $data = [];

        foreach ($this->registry->all() as $report) {
            if (array_filter($report->extraPermissions(), fn ($p) => ! $can($p)) !== []) {
                continue;
            }
            $data[] = [
                'key' => $report->key(),
                'requires_period' => $report->usesPeriod(),
                'group_columns' => $report->groupColumns(),
                'metrics' => $report->metrics(),
                'can_export' => $can('reports.view') && $can('reports.export'),
            ];
        }

        return ReportCatalogueResource::collection($data);
    }

    public function show(ReportFilterRequest $request, Company $company, string $report): ReportResource
    {
        $definition = $this->registry->find($report);
        abort_if($definition === null, 404);
        $filters = $request->filters();
        $scope = $this->access->requireScopeForPermissions(
            $request->user(),
            $company->id,
            array_merge(['reports.view'], $definition->extraPermissions()),
        );

        $result = $this->runner->run($definition, $company->id, $filters, $scope);

        $perPage = (int) ($request->validated()['per_page'] ?? 50);
        $page = (int) ($request->validated()['page'] ?? 1);
        $total = count($result->rows);

        return new ReportResource([
            'rows' => array_slice($result->rows, ($page - 1) * $perPage, $perPage),
            'totals' => $result->totals,
            'meta' => [
                'report' => $result->report,
                'columns' => $result->columns,
                'filters' => $filters->toArray(),
                'page' => $page,
                'per_page' => $perPage,
                'total_rows' => $total,
                'last_page' => max(1, (int) ceil($total / $perPage)),
            ],
        ]);
    }

    public function export(ReportFilterRequest $request, Company $company, string $report): StreamedResponse
    {
        $definition = $this->registry->find($report);
        abort_if($definition === null, 404);
        $scope = $this->access->requireScopeForPermissions(
            $request->user(),
            $company->id,
            array_merge(['reports.view', 'reports.export'], $definition->extraPermissions()),
        );

        $result = $this->runner->run($definition, $company->id, $request->filters(), $scope);

        return (new CsvExporter)->download($result, 'report-'.$definition->key().'-'.now()->format('Ymd-His').'.csv');
    }
}
