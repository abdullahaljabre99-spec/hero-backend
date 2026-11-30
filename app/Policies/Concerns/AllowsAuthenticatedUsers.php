<?php

namespace App\Policies\Concerns;

use App\Domain\Identity\Models\User;

/**
 * Phase 2 policies exist as a real extension point, not decoration: every
 * controller action already calls $this->authorize(...) against these
 * policies. Today they only assert "the request is authenticated" because
 * Roles/Permissions/Data-Scope (Phase 3 — Identity & Authorization) do not
 * exist yet, and inventing granular checks now would fake authorization
 * that isn't actually backed by anything (CLAUDE.md §56).
 *
 * When Phase 3 lands, these methods are where role/permission/data-scope
 * checks get added — the wiring (authorize() calls in controllers) does
 * not need to change, only the logic inside these methods.
 */
trait AllowsAuthenticatedUsers
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user): bool
    {
        return true;
    }

    public function delete(User $user): bool
    {
        return true;
    }
}
