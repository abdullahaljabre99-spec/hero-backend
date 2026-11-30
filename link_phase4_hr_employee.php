<?php
require __DIR__.'/vendor/autoload.php';
$app = require_once __DIR__.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;

$user = User::where('email', 'hr.specialist@alaa.com')->firstOrFail();
$employee = Employee::withoutGlobalScopes()
    ->where('company_id', 5)
    ->where('employee_number', 'EMP-HR-001')
    ->firstOrFail();

$user->employee_id = $employee->id;
$user->save();

echo json_encode([
    'user_id' => $user->id,
    'employee_id' => $employee->id,
    'employee_number' => $employee->employee_number,
], JSON_UNESCAPED_SLASHES);
