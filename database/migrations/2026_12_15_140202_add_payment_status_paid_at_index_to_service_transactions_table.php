<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_transactions', function (Blueprint $table) {
            $table->index(['payment_status', 'paid_at'], 'service_transactions_payment_status_paid_at_index');
        });
    }

    public function down(): void
    {
        Schema::table('service_transactions', function (Blueprint $table) {
            $table->dropIndex('service_transactions_payment_status_paid_at_index');
        });
    }
};
