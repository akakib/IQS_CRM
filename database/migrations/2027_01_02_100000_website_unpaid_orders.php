<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A website order the customer did not finish paying at the gateway (bKash, SSLCommerz) now comes in,
 * so someone can call. The time it came in unpaid stays on the order until the money or a real status arrives.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $t) {
            $t->timestamp('website_unpaid_at')->nullable()->after('external_total');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $t) {
            $t->dropColumn('website_unpaid_at');
        });
    }
};
