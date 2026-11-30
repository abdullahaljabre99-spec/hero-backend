<?php

namespace App\Application\Actions\Identity;

use App\Application\Services\Audit\AuditLogger;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Models\UserInvitation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AcceptCompanyUserInvitationAction
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function execute(string $token, string $password): void
    {
        DB::transaction(function () use ($token, $password): void {
            $invitation = UserInvitation::query()
                ->where('token_hash', hash('sha256', $token))
                ->lockForUpdate()
                ->first();

            if ($invitation === null
                || $invitation->accepted_at !== null
                || $invitation->revoked_at !== null
                || $invitation->expires_at->isPast()) {
                throw ValidationException::withMessages([
                    'token' => ['رابط الدعوة غير صالح أو منتهي الصلاحية.'],
                ]);
            }

            $user = User::query()->lockForUpdate()->find($invitation->user_id);
            if ($user === null || $user->status !== 'inactive') {
                throw ValidationException::withMessages([
                    'token' => ['رابط الدعوة غير صالح أو منتهي الصلاحية.'],
                ]);
            }

            $user->forceFill([
                'password' => $password,
                'status' => 'active',
                'email_verified_at' => now(),
            ])->save();
            $invitation->update(['accepted_at' => now()]);

            $this->audit->record(
                'identity.company_user.invitation_accepted',
                'user',
                (int) $user->id,
                (int) $user->company_id,
                ['status' => 'inactive'],
                ['status' => 'active', 'email_verified' => true],
            );
        });
    }
}
