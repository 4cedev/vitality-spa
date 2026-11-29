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
        Schema::create('service_transactions', function (Blueprint $table) {
            $table->id();
            $table->string('transaction_id', 20)->unique();
            $table->dateTime('transacted_at')->index();
            $table->string('transaction_type', 20);
            $table->dateTime('scheduled_at')->nullable();
            $table->string('primary_customer_name', 150)->index();
            $table->unsignedSmallInteger('number_of_customers')->default(1);
            $table->string('service_location', 20);
            $table->decimal('total_amount', 10, 2)->unsigned()->default(0);
            $table->decimal('discount_amount', 10, 2)->unsigned()->default(0);
            $table->decimal('net_amount', 10, 2)->unsigned()->default(0);
            $table->string('payment_status', 20)->default('unpaid')->index();
            $table->dateTime('paid_at')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('service_transactions');
    }
};
