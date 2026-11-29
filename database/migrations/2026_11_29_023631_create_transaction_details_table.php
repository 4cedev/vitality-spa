<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('transaction_details', function (Blueprint $table) {
            $table->id();
            $table->foreignId('service_transaction_id')->constrained('service_transactions')->cascadeOnDelete();
            $table->foreignId('service_id')->constrained('services')->restrictOnDelete();
            $table->foreignId('assigned_employee_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->unsignedSmallInteger('duration')->nullable();
            $table->decimal('service_price', 10, 2)->unsigned();
            $table->decimal('discount_amount', 10, 2)->unsigned()->default(0);
            $table->decimal('net_amount', 10, 2)->unsigned()->default(0);
            $table->decimal('commission', 10, 2)->unsigned()->default(0);
            $table->string('service_status', 20)->default('pending')->index();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('ended_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('transaction_details');
    }
};
