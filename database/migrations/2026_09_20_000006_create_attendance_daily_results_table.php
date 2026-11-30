<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * docs/DATABASE.md §17. Represents the CALCULATED daily result, not
     * the immutable raw movements. Recalculation overwrites this row
     * (bumping calculation_version) rather than raw movements ever being
     * touched — the raw/calculated separation is the whole point of this
     * table existing apart from attendance_raw_movements.
     */
    public function up(): void
    {
        Schema::create('attendance_daily_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();

            $table->unsignedBigInteger('employee_id');
            $table->date('date');
            $table->unsignedBigInteger('shift_id')->nullable();

            $table->timestamp('first_in')->nullable();
            $table->timestamp('first_out')->nullable();
            $table->timestamp('second_in')->nullable();
            $table->timestamp('second_out')->nullable();

            $table->unsignedInteger('work_minutes')->default(0);
            $table->unsignedInteger('late_minutes')->default(0);
            $table->unsignedInteger('early_exit_minutes')->default(0);

            // Overtime CANDIDATE minutes only — docs/CLAUDE.md §13/§20
            // are explicit that "overtime must NOT simply mean
            // punch_time > shift_end" and requires an approved
            // assignment (Phase 8, not built). This column records the
            // raw excess-time signal the calculation engine observed;
            // it is never treated as approved/payable overtime by
            // anything in this phase.
            $table->unsignedInteger('overtime_candidate_minutes')->default(0);

            // present|absent|potential_absence|leave|holiday|weekly_holiday
            // "leave" is recorded only if a later phase populates it;
            // Phase 6 itself has no leave data source (Leave is Phase 7)
            // so this value defaults to the other statuses only.
            $table->string('day_status');

            $table->text('notes')->nullable();
            $table->unsignedInteger('calculation_version')->default(1);

            // clean|conflict — see AttendanceException for the detail
            // record; this is a fast filterable summary flag.
            $table->string('conflict_status')->default('clean');

            $table->timestamp('calculated_at')->nullable();

            $table->timestamps();

            // Attendance table — never soft-deleted (ADR-6).

            $table->foreign(['employee_id', 'company_id'])
                ->references(['id', 'company_id'])->on('employees')
                ->cascadeOnDelete();

            $table->foreign(['shift_id', 'company_id'])
                ->references(['id', 'company_id'])->on('shifts')
                ->restrictOnDelete();

            $table->unique(['company_id', 'employee_id', 'date']);
            $table->unique(['id', 'company_id']);
            $table->index(['company_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_daily_results');
    }
};
