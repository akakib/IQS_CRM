<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Asked three times before the admins are told (owner 2026-12-01): how many checks in a row Steadfast answered
 * "unknown" (it has no such parcel), and how many in a row it did not answer at all. Both go back to 0 on another answer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipments', function (Blueprint $t) {
            $t->unsignedTinyInteger('unknown_checks')->default(0);
            $t->unsignedTinyInteger('failed_checks')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('shipments', fn (Blueprint $t) => $t->dropColumn(['unknown_checks', 'failed_checks']));
    }
};
