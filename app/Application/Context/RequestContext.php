<?php

namespace App\Application\Context;

/**
 * Foundational, framework-agnostic representation of "who" a request is
 * being made on behalf of.
 *
 * This is intentionally minimal for Phase 1 (Foundation). It only knows
 * about the authenticated user id, because Company/Tenant (Phase 2) and
 * Identity/Roles/Data-Scope (Phase 3) do not exist yet.
 *
 * Later phases MUST extend this context (e.g. company id, employee id,
 * data-scope information) rather than resolving those concerns ad hoc in
 * controllers — see docs/ARCHITECTURE.md and docs/DECISIONS.md. Do not add
 * company/tenant fields here until the Company module (Phase 2) actually
 * exists; doing so now would invent schema/business concepts ahead of
 * their approved phase.
 */
final class RequestContext
{
    private function __construct(
        private readonly ?int $userId,
    ) {}

    public static function guest(): self
    {
        return new self(userId: null);
    }

    public static function forUser(int $userId): self
    {
        return new self(userId: $userId);
    }

    public function userId(): ?int
    {
        return $this->userId;
    }

    public function isAuthenticated(): bool
    {
        return $this->userId !== null;
    }
}
