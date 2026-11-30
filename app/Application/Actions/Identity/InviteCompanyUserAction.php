<?php

namespace App\Application\Actions\Identity;

use App\Application\Services\Audit\AuditLogger;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Models\Role;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class InviteCompanyUserAction
{
    public function __construct(
        private readonly IssueCompanyUserInvitation $issueInvitation,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array{user: User, delivery_status: 'logged'|'sent'|'discarded'}
     */
    public function execute(Company $company, array $data, User $actor): array
    {
        $user = DB::transaction(function () use ($company, $data): User {
            $employee = Employee::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->whereKey($data['employee_id'])
                ->lockForUpdate()
                ->first();

            if ($employee === null || $employee->status !== 'active' || $employee->termination_date !== null) {
                throw ValidationException::withMessages([
                    'employee_id' => ['اختر موظفاً نشطاً من الشركة نفسها.'],
                ]);
            }

            if (User::query()->where('employee_id', $employee->id)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages([
                    'employee_id' => ['هذا الموظف مرتبط مسبقاً بحساب مستخدم.'],
                ]);
            }

            $name = trim($employee->first_name.' '.$employee->last_name);
            if ($name === '') {
                throw ValidationException::withMessages([
                    'employee_id' => ['لا يمكن إنشاء حساب لموظف بلا اسم.'],
                ]);
            }

            $user = User::query()->create([
                'name' => $name,
                'email' => mb_strtolower(trim($data['email'])),
                'password' => Hash::make($data['password']),
                'company_id' => $company->id,
                'employee_id' => $employee->id,
                'status' => 'active',
                'email_verified_at' => now(),
            ]);

            $role = Role::query()
                ->where('company_id', $company->id)
                ->where('status', 'active')
                ->find($data['role_id']);

            if ($role === null) {
                throw ValidationException::withMessages([
                    'role_id' => ['اختر دوراً نشطاً تابعاً لهذه الشركة.'],
                ]);
            }

            $user->roles()->syncWithoutDetaching([
                $role->id => ['company_id' => $company->id],
            ]);

            $this->audit->record(
                'identity.company_user.created',
                'user',
                (int) $user->id,
                (int) $company->id,
                null,
                ['name' => $user->name, 'email' => $user->email, 'employee_id' => $employee->id, 'role_id' => $role->id],
            );

            return $user;
        });

        return [
            'user' => $user->load(['employee.department', 'roles', 'invitations']),
            'delivery_status' => 'discarded',
        ];
    }
}
