<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The customer cancelled after the parcel went to the courier (owner 2026-12-07): it cannot be cancelled here any more,
 * so someone asks for it back. The ask (who, when, why) and the manager telling Steadfast (who, when) are kept on the
 * order; Steadfast's own "cancelled" then brings it home through To Receive as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('return_asked_at')->nullable();
            $table->foreignId('return_asked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('return_ask_reason', 300)->nullable();
            $table->timestamp('courier_told_at')->nullable();
            $table->foreignId('courier_told_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('return_asked_by');
            $table->dropConstrainedForeignId('courier_told_by');
            $table->dropColumn(['return_asked_at', 'return_ask_reason', 'courier_told_at']);
        });
    }
};
