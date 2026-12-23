<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Own delivery (owner 2026-12-23): an order our own rider takes, not Steadfast. Chosen on the order (delivery_by);
 * its parcel is a shipment with courier "own" (nothing is booked anywhere), so labels, packaging, returns and the
 * money all read it like any other parcel. own_rider_* says who took it; own_done_by who said how it ended.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('delivery_by', 10)->default('courier')->after('zone_id');
        });
        Schema::table('shipments', function (Blueprint $table) {
            $table->string('own_rider_name', 100)->nullable()->after('courier_status');
            $table->string('own_rider_phone', 20)->nullable()->after('own_rider_name');
            $table->timestamp('own_given_at')->nullable()->after('own_rider_phone');
            $table->unsignedBigInteger('own_done_by')->nullable()->after('own_given_at');
        });
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('delivery_by'));
        Schema::table('shipments', fn (Blueprint $table) => $table->dropColumn(['own_rider_name', 'own_rider_phone', 'own_given_at', 'own_done_by']));
    }
};
