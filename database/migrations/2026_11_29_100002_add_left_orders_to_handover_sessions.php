<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The parcels that were ready but stayed when a handover was finished, kept as they were then (the Stays list). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('handover_sessions', function (Blueprint $table) {
            $table->json('left_order_ids')->nullable()->after('closed_by');
        });
    }

    public function down(): void
    {
        Schema::table('handover_sessions', function (Blueprint $table) {
            $table->dropColumn('left_order_ids');
        });
    }
};
