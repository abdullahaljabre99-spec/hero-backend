<?php

namespace App\Http\Controllers\Api\Reporting;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Company\Models\Company;
use App\Domain\Reporting\Reporting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class AuditLogController
{
    public function index(Request $request, Company $company)
    {
        Gate::authorize('viewAuditLogs', [Reporting::class, $company]);

        $filters = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'operation' => ['sometimes', 'nullable', 'string', 'max:100'],
            'entity_type' => ['sometimes', 'nullable', 'string', 'max:100'],
            'from' => ['sometimes', 'nullable', 'date'],
            'to' => ['sometimes', 'nullable', 'date', 'after_or_equal:from'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AuditLog::query()
            ->with('actor:id,name')
            ->where('company_id', $company->id)
            ->when($filters['operation'] ?? null, fn ($q, $value) => $q->where('operation', $value))
            ->when($filters['entity_type'] ?? null, fn ($q, $value) => $q->where('entity_type', $value))
            ->when($filters['from'] ?? null, fn ($q, $value) => $q->whereDate('created_at', '>=', $value))
            ->when($filters['to'] ?? null, fn ($q, $value) => $q->whereDate('created_at', '<=', $value));

        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($q) use ($search) {
                $q->where('operation', 'like', "%{$search}%")
                    ->orWhere('entity_type', 'like', "%{$search}%")
                    ->orWhere('entity_id', 'like', "%{$search}%")
                    ->orWhereHas('actor', fn ($actor) => $actor->where('name', 'like', "%{$search}%"));
            });
        }

        $logs = $query->orderByDesc('created_at')->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 25));

        return response()->json([
            'data' => collect($logs->items())->map(fn (AuditLog $log) => [
                'id' => $log->id,
                'operation' => $log->operation,
                'entity_type' => $log->entity_type,
                'entity_id' => $log->entity_id,
                'actor' => $log->actor?->name,
                'result' => $log->result,
                'created_at' => $log->created_at?->toISOString(),
            ])->values(),
            'meta' => [
                'current_page' => $logs->currentPage(),
                'last_page' => $logs->lastPage(),
                'per_page' => $logs->perPage(),
                'total' => $logs->total(),
            ],
        ]);
    }
}
