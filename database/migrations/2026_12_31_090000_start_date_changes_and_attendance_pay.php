<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 *  start_date_changes       operations say a new recruit started on another day than HR has; HR confirms
 *                           (App\Support\Attendance\StartDates).
 *  attendance_pay_settings  how the start-date deduction and the weekly overtime are worked out (newest row).
 *  attendance_pay_changes   every time either was set on a salary (App\Support\Attendance\AttendancePay).
 *  salaries.overtime_weekly the part of salaries.overtime that is weekly overtime.
 *
 * Safe to re-run. Changes no salary.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('start_date_changes')) {
            Schema::create('start_date_changes', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('employee_id')->index();
                $table->unsignedBigInteger('client_id')->nullable();
                $table->unsignedBigInteger('movement_id')->nullable();   // the hire / re-instatement it corrects
                $table->date('old_date')->nullable();
                $table->date('new_date');
                $table->string('status', 10)->default('pending')->index();   // pending | approved | declined | cancelled
                $table->string('note')->nullable();
                $table->unsignedInteger('absences_cleared')->default(0);
                $table->unsignedBigInteger('requested_by')->nullable();
                $table->unsignedBigInteger('decided_by')->nullable();
                $table->timestamp('decided_at')->nullable();
                $table->string('decision_note')->nullable();
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('attendance_pay_settings')) {
            Schema::create('attendance_pay_settings', function (Blueprint $table) {
                $table->id();
                $table->string('start_basis', 20)->default('gross');      // gross (basic + allowances) | basic
                $table->string('start_divisor', 20)->default('30');       // 30 | month_days | 26
                $table->boolean('start_auto')->default(true);
                $table->decimal('weekly_rate', 15, 2)->default(30);
                $table->boolean('weekly_auto')->default(true);
                $table->string('recruit_rule', 10)->default('month');     // month | 30 | 60 | 90
                $table->unsignedBigInteger('user_id')->nullable();
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('attendance_pay_changes')) {
            Schema::create('attendance_pay_changes', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('salary_id')->index();
                $table->unsignedBigInteger('employee_id');
                $table->date('salary_month')->index();
                $table->string('kind', 10);                               // start | weekly
                $table->unsignedInteger('units');                         // days not worked | weeks
                $table->decimal('rate', 15, 2);
                $table->decimal('old_amount', 15, 2)->nullable();
                $table->decimal('new_amount', 15, 2);
                $table->string('detail')->nullable();
                $table->string('trigger', 20);                            // salaries_added | applied
                $table->unsignedBigInteger('user_id')->nullable();
                $table->timestamps();
            });
        }
        if (! Schema::hasColumn('salaries', 'overtime_weekly')) {
            Schema::table('salaries', fn (Blueprint $table) => $table->decimal('overtime_weekly', 15, 2)->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('salaries', 'overtime_weekly')) {
            Schema::table('salaries', fn (Blueprint $table) => $table->dropColumn('overtime_weekly'));
        }
        Schema::dropIfExists('attendance_pay_changes');
        Schema::dropIfExists('attendance_pay_settings');
        Schema::dropIfExists('start_date_changes');
    }
};
