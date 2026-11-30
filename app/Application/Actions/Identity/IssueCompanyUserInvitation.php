<?php

namespace App\Application\Actions\Identity;

use App\Domain\Identity\Models\User;
use App\Domain\Identity\Models\UserInvitation;
use App\Notifications\CompanyUserInvitationNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class IssueCompanyUserInvitation
{
    /**
     * @return array{invitation: UserInvitation, delivery_status: 'logged'|'sent'|'discarded'}
     */
    public function execute(User $user, ?int $invitedByUserId): array
    {
        $this->assertDeliveryConfigured();
        $token = Str::random(64);
        $expiresAt = now()->addHours(72);

        $invitation = DB::transaction(function () use ($user, $invitedByUserId, $token, $expiresAt): UserInvitation {
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->id);

            UserInvitation::query()
                ->where('user_id', $lockedUser->id)
                ->whereNull('accepted_at')
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now(), 'updated_at' => now()]);

            return UserInvitation::query()->create([
                'user_id' => $lockedUser->id,
                'invited_by_user_id' => $invitedByUserId,
                'token_hash' => hash('sha256', $token),
                'expires_at' => $expiresAt,
            ]);
        });

        $user->loadMissing('company');
        $user->notify(new CompanyUserInvitationNotification(
            $token,
            $user->company?->name ?? 'الشركة',
            $expiresAt,
        ));

        return [
            'invitation' => $invitation,
            'delivery_status' => match (config('mail.default')) {
                'log' => 'logged',
                'array' => 'discarded',
                default => 'sent',
            },
        ];
    }

    public function assertDeliveryConfigured(): void
    {
        if (app()->isProduction() && in_array(config('mail.default'), ['log', 'array'], true)) {
            throw ValidationException::withMessages([
                'mail' => ['يجب إعداد مزود بريد فعلي قبل إرسال دعوات حسابات الشركة في بيئة الإنتاج.'],
            ]);
        }
    }
}
