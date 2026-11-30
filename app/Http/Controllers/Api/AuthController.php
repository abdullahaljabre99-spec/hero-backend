<?php

namespace App\Http\Controllers\Api;

use App\Domain\Identity\Models\User;
use App\Http\Controllers\Controller;
use App\Http\Requests\Identity\LoginRequest;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * Uses the existing Sanctum personal-access-token mechanism (installed in
 * Phase 1) — this is not a second authentication system, just the
 * endpoints to actually issue/revoke a token, which Phase 1 deliberately
 * left out (foundation only).
 */
class AuthController extends Controller
{
    public function login(LoginRequest $request)
    {
        $data = $request->validated();

        $user = User::query()->where('email', $data['email'])->first();

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            throw new AuthenticationException('These credentials do not match our records.');
        }

        if ($user->status !== 'active') {
            throw new AuthenticationException('This account is inactive.');
        }

        $minutes = config('sanctum.expiration');
        $token = $user->createToken(
            $data['device_name'] ?? 'api',
            ['*'],
            $minutes ? now()->addMinutes((int) $minutes) : null,
        )->plainTextToken;

        return response()->json([
            'token' => $token,
            'expires_in_minutes' => $minutes ? (int) $minutes : null,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'company_id' => $user->company_id,
            ],
        ], 200);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()?->delete();

        auth()->guard('sanctum')->forgetUser();

        return response()->noContent();
    }
}
