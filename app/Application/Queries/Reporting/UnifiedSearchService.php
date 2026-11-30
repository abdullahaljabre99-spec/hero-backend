<?php

namespace App\Application\Queries\Reporting;

use App\Application\DTOs\Reporting\EmployeeScope;
use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Identity\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Unified search (docs/MODULES.md §34). Searches only entities that exist in
 * the schema; `vacancy` has no table in HERO yet and is reported as
 * unsupported rather than faked. Every employee-linked entity is restricted to
 * the caller's `search.use` data scope; entities carrying sensitive domains
 * additionally require that domain's existing view permission.
 *
 * Entity -> source (an assumption where the docs name only the entity):
 *   employee         employees by first/last name
 *   employee_number  employees by employee_number prefix
 *   request          HR service_requests (service name / requester)
 *   leave            leave_requests (leave type / requester)
 *   loan             financial_requests, i.e. the advances/loans module
 *   contract         contracts (contract type / employee)
 *   document         employee_documents (number / type / employee)
 *   job              job_titles (title / code)
 */
class UnifiedSearchService
{
    public const ENTITIES = ['employee', 'employee_number', 'request', 'leave', 'loan', 'contract', 'document', 'job', 'vacancy'];

    private const EXTRA_PERMISSION = [
        'request' => 'hr_services.requests.view',
        'loan' => 'financial_requests.view',
        'contract' => 'contracts.view',
        'document' => 'employee_documents.view',
    ];

    public function __construct(private readonly ReportAccess $access) {}

    /**
     * @param  list<string>  $entities
     * @return array{results: array<string, list<array<string, mixed>>>, skipped: list<array{entity: string, reason: string}>}
     */
    public function search(User $user, int $companyId, string $term, array $entities, int $limit): array
    {
        $like = '%'.self::escape($term).'%';
        $prefix = self::escape($term).'%';
        $scope = $this->access->scopeFor($user, $companyId, 'search.use');
        $results = [];
        $skipped = [];

        foreach ($entities as $entity) {
            if ($entity === 'vacancy') {
                $skipped[] = ['entity' => 'vacancy', 'reason' => 'unsupported'];

                continue;
            }
            $needs = self::EXTRA_PERMISSION[$entity] ?? null;
            $entityScope = $scope;
            if ($needs !== null) {
                $permissions = ['search.use', $needs];
                if (! $this->access->hasScopes($user, $companyId, $permissions)) {
                    $skipped[] = ['entity' => $entity, 'reason' => 'permission'];

                    continue;
                }

                $entityScope = $this->access->scopeForPermissions($user, $companyId, $permissions);
            }
            $results[$entity] = $this->{'search'.str_replace('_', '', ucwords($entity, '_'))}($companyId, $like, $prefix, $entityScope, $limit);
        }

        return ['results' => $results, 'skipped' => $skipped];
    }

    private function employees(int $companyId, EmployeeScope $scope): Builder
    {
        return $scope->constrain(DB::table('employees as e')->where('e.company_id', $companyId), 'e.');
    }

    private function searchEmployee(int $companyId, string $like, string $prefix, EmployeeScope $scope, int $limit): array
    {
        return $this->employees($companyId, $scope)
            ->where(fn ($w) => $this->anyLike($w, ['e.first_name', 'e.last_name'], $like))
            ->orderBy('e.id')->limit($limit)
            ->get(['e.id', 'e.employee_number', 'e.first_name', 'e.last_name', 'e.status'])
            ->map(fn ($r) => ['id' => (int) $r->id, 'employee_number' => $r->employee_number, 'name' => trim($r->first_name.' '.$r->last_name), 'status' => $r->status])
            ->all();
    }

    private function searchEmployeeNumber(int $companyId, string $like, string $prefix, EmployeeScope $scope, int $limit): array
    {
        return $this->employees($companyId, $scope)
            ->whereRaw("e.employee_number like ? escape '!'", [$prefix])
            ->orderBy('e.id')->limit($limit)
            ->get(['e.id', 'e.employee_number', 'e.first_name', 'e.last_name', 'e.status'])
            ->map(fn ($r) => ['id' => (int) $r->id, 'employee_number' => $r->employee_number, 'name' => trim($r->first_name.' '.$r->last_name), 'status' => $r->status])
            ->all();
    }

    private function searchJob(int $companyId, string $like, string $prefix, EmployeeScope $scope, int $limit): array
    {
        return DB::table('job_titles')->where('company_id', $companyId)
            ->whereExists(function (Builder $employees) use ($companyId, $scope): void {
                $employees->selectRaw('1')
                    ->from('employees as e')
                    ->where('e.company_id', $companyId)
                    ->whereColumn('e.job_id', 'job_titles.id');
                $scope->constrain($employees, 'e.');
            })
            ->where(fn ($w) => $this->anyLike($w, ['title', 'code'], $like))
            ->orderBy('id')->limit($limit)->get(['id', 'title', 'code'])
            ->map(fn ($r) => ['id' => (int) $r->id, 'title' => $r->title, 'code' => $r->code])->all();
    }

    private function searchLeave(int $companyId, string $like, string $prefix, EmployeeScope $scope, int $limit): array
    {
        $q = $this->employees($companyId, $scope)
            ->join('leave_requests as l', fn ($j) => $j->on('l.employee_id', '=', 'e.id')->where('l.company_id', '=', $companyId))
            ->join('leave_types as t', fn ($j) => $j->on('t.id', '=', 'l.leave_type_id')->where('t.company_id', '=', $companyId));
        $q->where(fn ($w) => $this->anyLike($w, ['e.first_name', 'e.last_name', 'e.employee_number', 't.name'], $like));

        return $q->orderBy('l.id')->limit($limit)
            ->get(['l.id', 'e.id as employee_id', 'e.employee_number', 't.name as leave_type', 'l.start_date', 'l.end_date', 'l.status'])
            ->map(fn ($r) => (array) $r)->all();
    }

    private function searchLoan(int $companyId, string $like, string $prefix, EmployeeScope $scope, int $limit): array
    {
        $q = $this->employees($companyId, $scope)
            ->join('financial_requests as f', fn ($j) => $j->on('f.employee_id', '=', 'e.id')->where('f.company_id', '=', $companyId))
            ->join('financial_request_types as t', fn ($j) => $j->on('t.id', '=', 'f.financial_request_type_id')->where('t.company_id', '=', $companyId));
        $q->where(fn ($w) => $this->anyLike($w, ['e.first_name', 'e.last_name', 'e.employee_number', 't.name', 't.code'], $like));

        return $q->orderBy('f.id')->limit($limit)
            ->get(['f.id', 'e.id as employee_id', 'e.employee_number', 't.name as type', 'f.amount', 'f.currency', 'f.status'])
            ->map(fn ($r) => (array) $r)->all();
    }

    private function searchRequest(int $companyId, string $like, string $prefix, EmployeeScope $scope, int $limit): array
    {
        $q = $this->employees($companyId, $scope)
            ->join('service_requests as s', fn ($j) => $j->on('s.employee_id', '=', 'e.id')->where('s.company_id', '=', $companyId));
        $q->where(fn ($w) => $this->anyLike($w, ['e.first_name', 'e.last_name', 'e.employee_number', 's.service_name'], $like));

        return $q->orderBy('s.id')->limit($limit)
            ->get(['s.id', 'e.id as employee_id', 'e.employee_number', 's.service_name', 's.status'])
            ->map(fn ($r) => (array) $r)->all();
    }

    private function searchContract(int $companyId, string $like, string $prefix, EmployeeScope $scope, int $limit): array
    {
        $q = $this->employees($companyId, $scope)
            ->join('contracts as c', fn ($j) => $j->on('c.employee_id', '=', 'e.id')->where('c.company_id', '=', $companyId));
        $q->where(fn ($w) => $this->anyLike($w, ['e.first_name', 'e.last_name', 'e.employee_number', 'c.contract_type'], $like));

        return $q->orderBy('c.id')->limit($limit)
            ->get(['c.id', 'e.id as employee_id', 'e.employee_number', 'c.contract_type', 'c.start_date', 'c.end_date', 'c.status'])
            ->map(fn ($r) => (array) $r)->all();
    }

    private function searchDocument(int $companyId, string $like, string $prefix, EmployeeScope $scope, int $limit): array
    {
        $q = $this->employees($companyId, $scope)
            ->join('employee_documents as d', fn ($j) => $j->on('d.employee_id', '=', 'e.id')->where('d.company_id', '=', $companyId))
            ->join('document_types as t', fn ($j) => $j->on('t.id', '=', 'd.document_type_id')->where('t.company_id', '=', $companyId));
        $q->where(fn ($w) => $this->anyLike($w, ['e.first_name', 'e.last_name', 'e.employee_number', 'd.number', 't.name', 't.code'], $like));

        return $q->orderBy('d.id')->limit($limit)
            ->get(['d.id', 'e.id as employee_id', 'e.employee_number', 't.name as document_type', 'd.number', 'd.expiry_date', 'd.status'])
            ->map(fn ($r) => (array) $r)->all();
    }

    /** Escape LIKE wildcards with `!` (declared via ESCAPE; portable across SQLite/MySQL). */
    private static function escape(string $term): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term);
    }

    /**
     * @param  list<string>  $columns
     */
    private function anyLike(Builder $w, array $columns, string $like): void
    {
        foreach ($columns as $column) {
            $w->orWhereRaw($column." like ? escape '!'", [$like]);
        }
    }
}
