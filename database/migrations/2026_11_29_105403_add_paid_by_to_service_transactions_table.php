<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_transactions', function (Blueprint $table) {
            $table->foreignId('paid_by')->nullable()->after('paid_at')
                ->constrained('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('service_transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('paid_by');
        });
    }
};
