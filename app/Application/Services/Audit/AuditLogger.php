<?php

namespace App\Application\Services\Audit;

use App\Domain\Audit\Models\AuditLog;
use Illuminate\Support\Facades\Auth;

/**
 * Single entry point for writing the audit trail. Callers pass only identifiers and
 * non-sensitive values (permission keys, role ids) — never secrets or personal/financial data.
 */
final class AuditLogger
{
    public function record(
        string $operation,
        string $entityType,
        ?int $entityId,
        ?int $companyId = null,
        ?array $old = null,
        ?array $new = null,
    ): AuditLog {
        return AuditLog::query()->create([
            'company_id' => $companyId,
            'actor_user_id' => Auth::id(),
            'operation' => $operation,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'old_values' => $old,
            'new_values' => $new,
        ]);
    }
}
