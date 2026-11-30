<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * F-07 — a token issued while the account was active must stop working the moment the account is
 * disabled. The login endpoint checks `users.status` only at issue time; this middleware checks it on
 * EVERY authenticated API request (the user row is already loaded by the Sanctum guard, so this adds
 * no query). It also drops the stale token so it cannot be replayed.
 *
 * Scope: Sanctum-authenticated users, including personal access tokens and configured session
 * guards. Attendance devices authenticate through their own mechanism and never resolve a
 * Sanctum user, so they are untouched.
 */
class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('sanctum');

        if ($user !== null && ($user->status ?? 'active') !== 'active') {
            $token = $user->currentAccessToken();
            if ($token instanceof PersonalAccessToken) {
                $token->delete();
            }

            throw new AuthenticationException('This account is inactive.');
        }

        return $next($request);
    }
}
