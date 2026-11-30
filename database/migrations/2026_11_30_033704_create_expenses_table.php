<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->string('expense_id', 20)->unique();
            $table->date('expense_date')->index();
            $table->string('description', 255);
            $table->string('category', 50)->index();
            $table->decimal('amount', 10, 2)->unsigned();
            $table->string('payment_status', 20)->default('unpaid')->index();
            $table->date('payment_date')->nullable()->index();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->softDeletes();
            $table->foreignId('deleted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        // Extra protection inside MySQL itself, in case anything bypasses the model.
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE expenses ADD CONSTRAINT expenses_amount_positive CHECK (amount > 0)');
            DB::statement("ALTER TABLE expenses ADD CONSTRAINT expenses_payment_consistent CHECK ((payment_status = 'paid' AND payment_date IS NOT NULL) OR (payment_status = 'unpaid' AND payment_date IS NULL))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('expenses');
    }
};