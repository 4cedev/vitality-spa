<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEX = 'transaction_details_service_status_ended_at_index';

    public function up(): void
    {
        if (Schema::hasIndex('transaction_details', self::INDEX)) {
            return;
        }

        Schema::table('transaction_details', function (Blueprint $table) {
            $table->index(['service_status', 'ended_at'], self::INDEX);
        });
    }

    public function down(): void
    {
        if (! Schema::hasIndex('transaction_details', self::INDEX)) {
            return;
        }

        Schema::table('transaction_details', function (Blueprint $table) {
            $table->dropIndex(self::INDEX);
        });
    }
};