<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Money a customer pays on the website through SSLCommerz gets its own payment method, so it is counted apart from
 * bKash, bank and card (owner 2026-12-29). Only the website import uses it: it is not offered in the pickers staff use.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! DB::table('payment_methods')->where('system_key', 'sslcommerz')->exists()) {
            DB::table('payment_methods')->insert(['system_key' => 'sslcommerz', 'name' => 'SSLCommerz', 'requires_trx_id' => true, 'is_active' => false, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        $id = DB::table('payment_methods')->where('system_key', 'sslcommerz')->value('id');
        if ($id && ! DB::table('order_payments')->where('method_id', $id)->exists()) {
            DB::table('payment_methods')->where('id', $id)->delete();
        }
    }
};
