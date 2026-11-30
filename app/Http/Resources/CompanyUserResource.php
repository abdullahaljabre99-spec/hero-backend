<?php

namespace App\Http\Resources;

use App\Domain\Identity\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin User */
class CompanyUserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $invitation = $this->invitations
            ->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->sortByDesc('id')
            ->first();

        $invitationStatus = $this->status === 'active'
            ? 'active'
            : ($invitation !== null && $invitation->expires_at->isFuture() ? 'pending' : 'expired');

        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'address' => $this->address,
            'employee_id' => $this->employee_id,
            'employee' => $this->whenLoaded('employee', fn () => $this->employee === null ? null : [
                'id' => $this->employee->id,
                'employee_number' => $this->employee->employee_number,
                'first_name' => $this->employee->first_name,
                'last_name' => $this->employee->last_name,
                'department_id' => $this->employee->department_id,
                'department' => $this->employee->department?->name,
            ]),
            'status' => $this->status,
            'invitation_status' => $invitationStatus,
            'invitation_expires_at' => $invitationStatus === 'pending' ? $invitation->expires_at : null,
            'roles' => $this->whenLoaded('roles', fn () => $this->roles
                ->where('status', 'active')
                ->map(fn ($role) => ['id' => $role->id, 'code' => $role->code, 'name' => $role->name])
                ->values()),
            'created_at' => $this->created_at,
        ];
    }
}
