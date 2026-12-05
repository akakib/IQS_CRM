<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An exchange order is confirmed by itself once approved (owner 2026-12-06): the customer already asked for it, so no
 * verification and no call. Only when the customer wants a different item or size does it wait for the moderator to
 * change it first; that choice is kept here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('after_sales', function (Blueprint $table) {
            $table->boolean('change_items')->default(false)->after('we_pay_delivery');
        });
    }

    public function down(): void
    {
        Schema::table('after_sales', fn (Blueprint $table) => $table->dropColumn('change_items'));
    }
};
