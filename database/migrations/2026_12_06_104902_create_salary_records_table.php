<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('salary_records', function (Blueprint $table) {
            $table->id();
            $table->string('salary_id', 20)->unique();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->date('pay_period_start');
            $table->date('pay_period_end');
            $table->decimal('basic_salary', 10, 2)->unsigned();
            $table->decimal('total_commission', 10, 2)->unsigned()->default(0);
            $table->decimal('allowance', 10, 2)->unsigned()->default(0);
            $table->decimal('deductions', 10, 2)->unsigned()->default(0);
            $table->decimal('net_salary', 10, 2)->unsigned();
            $table->string('payment_status', 20)->default('unpaid');
            $table->date('payment_date')->nullable();
            $table->string('notes', 500)->nullable();
            $table->foreignId('prepared_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('paid_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->softDeletes();
            $table->foreignId('deleted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();

            // Finding an employee's periods (and checking for overlaps) and listing by period.
            $table->index(['employee_id', 'pay_period_start', 'pay_period_end'], 'salary_records_employee_period_index');
            $table->index('pay_period_end');
            $table->index('payment_status');
            $table->index('payment_date');
        });

        // Extra protection inside MySQL itself, in case anything bypasses the model.
        // Who paid is left to the model, to stay clear of a MySQL restriction on CHECK
        // constraints that use foreign-key columns.
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE salary_records ADD CONSTRAINT salary_records_period_order CHECK (pay_period_end >= pay_period_start)');
            DB::statement('ALTER TABLE salary_records ADD CONSTRAINT salary_records_net_matches CHECK (net_salary + deductions = basic_salary + total_commission + allowance)');
            DB::statement("ALTER TABLE salary_records ADD CONSTRAINT salary_records_payment_consistent CHECK ((payment_status = 'paid' AND payment_date IS NOT NULL) OR (payment_status = 'unpaid' AND payment_date IS NULL))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('salary_records');
    }
};