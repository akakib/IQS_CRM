<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who delivers can be changed after the order is booked (owner 2026-12-23): a courier parcel replaced by an own delivery
 * one still stands at the courier until someone deletes it there. shipments.delete_asked_at says so (cancelled_at is set
 * when "Deleted" is pressed).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->timestamp('delete_asked_at')->nullable()->after('cancelled_at');
        });
    }

    public function down(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->dropColumn('delete_asked_at');
        });
    }
};
