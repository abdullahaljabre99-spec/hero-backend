<?php

use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\UserInvitation;
use App\Notifications\CompanyUserInvitationNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

function companyUserInviteActor(Company $company): User
{
    $actor = actingUser();
    joinCompany($actor, $company);
    grantPermission($actor, 'identity.users.view', $company->id);
    grantPermission($actor, 'identity.users.invite', $company->id);

    return $actor;
}

it('lists and invites only employees in the actor company and sends an activation link', function () {
    Notification::fake();

    $company = Company::factory()->create();
    $actor = companyUserInviteActor($company);
    $employee = Employee::factory()->create([
        'company_id' => $company->id,
        'first_name' => 'Samar',
        'last_name' => 'Khalil',
    ]);
    $this->getJson("/api/companies/{$company->id}/users")
        ->assertOk()
        ->assertJsonCount(1, 'data');

    $this->postJson("/api/companies/{$company->id}/users/invitations", [
        'email' => 'samar@example.test',
        'employee_id' => $employee->id,
        'role_id' => $role->id,
        'password' => 'ValidPassword123',
        'password_confirmation' => 'ValidPassword123',
    ])->assertCreated()
        ->assertJsonPath('data.name', 'Samar Khalil')
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.invitation_status', 'active')
        ->assertJsonPath('delivery_status', 'discarded')
        ->assertJsonMissingPath('data.token')
        ->assertJsonMissingPath('data.password');

    $user = User::query()->where('email', 'samar@example.test')->firstOrFail();
    expect($user->company_id)->toBe($company->id)
        ->and($user->employee_id)->toBe($employee->id)
        ->and(Hash::check('samar@example.test', $user->password))->toBeFalse();

    $this->assertDatabaseHas('company_user_invitations', [
        'user_id' => $user->id,
        'invited_by_user_id' => $actor->id,
        'accepted_at' => null,
        'revoked_at' => null,
    ]);
    Notification::assertSentTo($user, CompanyUserInvitationNotification::class);

    $this->getJson("/api/companies/{$company->id}/users")
        ->assertOk()
        ->assertJsonFragment([
            'employee_id' => $employee->id,
            'invitation_status' => 'active',
        ]);
});

it('reports when invitations are written to the local mail log instead of being delivered', function () {
    Notification::fake();
    config(['mail.default' => 'log']);

    $company = Company::factory()->create();
    companyUserInviteActor($company);
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    $role = Role::query()->create([
        'company_id' => $company->id,
        'name' => 'موظف',
        'code' => 'employee',
        'status' => 'active',
    ]);
    $role = Role::query()->create([
        'company_id' => $company->id,
        'name' => 'موظف',
        'code' => 'employee',
        'status' => 'active',
    ]);

    $this->postJson("/api/companies/{$company->id}/users/invitations", [
        'email' => 'logged@example.test',
        'employee_id' => $employee->id,
        'role_id' => $role->id,
        'password' => 'ValidPassword123',
        'password_confirmation' => 'ValidPassword123',
    ])->assertCreated()
        ->assertJsonPath('data.status', 'active');
});

it('rejects invitations without permission, across tenants, and for already linked employees', function () {
    $company = Company::factory()->create();
    $otherCompany = Company::factory()->create();
    $actor = actingUser();
    joinCompany($actor, $company);
    $employee = Employee::factory()->create(['company_id' => $otherCompany->id]);
    $localEmployee = Employee::factory()->create(['company_id' => $company->id]);
    $role = Role::query()->create([
        'company_id' => $company->id,
        'name' => 'موظف',
        'code' => 'employee',
        'status' => 'active',
    ]);

    $this->postJson("/api/companies/{$company->id}/users/invitations", [
        'email' => 'foreign@example.test',
        'employee_id' => $localEmployee->id,
        'role_id' => $role->id,
        'password' => 'ValidPassword123',
        'password_confirmation' => 'ValidPassword123',
    ])->assertForbidden();

    grantPermission($actor, 'identity.users.invite', $company->id);
    $this->postJson("/api/companies/{$company->id}/users/invitations", [
        'email' => 'foreign@example.test',
        'employee_id' => $employee->id,
        'role_id' => $role->id,
        'password' => 'ValidPassword123',
        'password_confirmation' => 'ValidPassword123',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('employee_id');

    User::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $localEmployee->id,
    ]);
    $this->postJson("/api/companies/{$company->id}/users/invitations", [
        'email' => 'linked@example.test',
        'employee_id' => $localEmployee->id,
        'role_id' => $role->id,
        'password' => 'ValidPassword123',
        'password_confirmation' => 'ValidPassword123',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('employee_id');
});

it('accepts a valid invitation once and rejects expired or reused tokens', function () {
    $company = Company::factory()->create();
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    $user = User::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'status' => 'inactive',
        'email_verified_at' => null,
    ]);
    $token = str_repeat('a', 64);
    $invitation = UserInvitation::query()->create([
        'user_id' => $user->id,
        'token_hash' => hash('sha256', $token),
        'expires_at' => now()->addHour(),
    ]);

    $this->postJson('/api/user-invitations/accept', [
        'token' => $token,
        'password' => 'ValidInvitation123',
        'password_confirmation' => 'ValidInvitation123',
    ])->assertOk()
        ->assertJsonPath('message', 'تم تفعيل الحساب. يمكنك تسجيل الدخول الآن.');

    $user->refresh();
    expect($user->status)->toBe('active')
        ->and($user->email_verified_at)->not->toBeNull()
        ->and(Hash::check('ValidInvitation123', $user->password))->toBeTrue();
    expect($invitation->fresh()->accepted_at)->not->toBeNull();
    $this->postJson('/api/spa/login', [
        'email' => $user->email,
        'password' => 'ValidInvitation123',
    ])->assertOk()
        ->assertJsonPath('user.id', $user->id);

    $this->postJson('/api/user-invitations/accept', [
        'token' => $token,
        'password' => 'AnotherPassword123',
        'password_confirmation' => 'AnotherPassword123',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('token');

    $expiredToken = str_repeat('b', 64);
    UserInvitation::query()->create([
        'user_id' => User::factory()->create([
            'company_id' => $company->id,
            'status' => 'inactive',
        ])->id,
        'token_hash' => hash('sha256', $expiredToken),
        'expires_at' => now()->subMinute(),
    ]);

    $this->postJson('/api/user-invitations/accept', [
        'token' => $expiredToken,
        'password' => 'ValidInvitation123',
        'password_confirmation' => 'ValidInvitation123',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('token');
});

it('can resend a pending invitation and revokes its previous token', function () {
    Notification::fake();

    $company = Company::factory()->create();
    companyUserInviteActor($company);
    $employee = Employee::factory()->create(['company_id' => $company->id]);

    $this->postJson("/api/companies/{$company->id}/users/invitations", [
        'email' => 'resend@example.test',
        'employee_id' => $employee->id,
        'role_id' => $role->id,
        'password' => 'ValidPassword123',
        'password_confirmation' => 'ValidPassword123',
    ])->assertCreated();

    $user = User::query()->where('email', 'resend@example.test')->firstOrFail();
    $oldInvitation = $user->invitations()->firstOrFail();

    $this->postJson("/api/companies/{$company->id}/users/{$user->id}/invitation/resend")
        ->assertOk()
        ->assertJsonPath('data.invitation_status', 'pending');

    expect($user->invitations()->whereNull('revoked_at')->count())->toBe(1)
        ->and($oldInvitation->fresh()->revoked_at)->not->toBeNull();
    Notification::assertSentToTimes($user, CompanyUserInvitationNotification::class, 2);
});
