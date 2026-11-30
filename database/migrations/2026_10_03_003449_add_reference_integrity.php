<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->foreign(
                ['terminated_by_case_id', 'company_id'],
                'contracts_terminated_by_case_fk'
            )
                ->references(['id', 'company_id'])
                ->on('termination_cases')
                ->restrictOnDelete();
        });

        Schema::table('termination_payroll_impacts', function (Blueprint $table) {
            $table->foreign(
                ['payroll_employee_record_id', 'company_id'],
                'tpi_payroll_employee_record_fk'
            )
                ->references(['id', 'company_id'])
                ->on('payroll_employee_records')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('termination_payroll_impacts', function (Blueprint $table) {
            $table->dropForeign('tpi_payroll_employee_record_fk');
            $table->foreign(
                ['employee_id', 'company_id'],
                'tpi_employee_fk')
                ->references(['id', 'company_id'])
                ->on('employees')
                ->restrictOnDelete();
        });

        Schema::table('contracts', function (Blueprint $table) {
            $table->dropForeign('contracts_terminated_by_case_fk');
        });
    }
};
