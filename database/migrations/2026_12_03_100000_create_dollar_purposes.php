<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What bought dollars are for (owner 2026-12-03): a type ("Ad account", "Subscription", "Domain", ...) and a name under
 * it. An "Ad account" purpose is one row of ad_accounts, so the dollars loaded into an account meet that account's own
 * spend. Every other type is spent the day it is bought and never pays for ads.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dollar_purposes', function (Blueprint $table) {
            $table->id();
            $table->string('type', 40);
            $table->string('name', 120);
            $table->foreignId('ad_account_id')->nullable()->constrained('ad_accounts')->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['type', 'name']);
        });

        Schema::table('usd_lots', function (Blueprint $table) {
            $table->foreignId('purpose_id')->nullable()->after('vendor_id')->constrained('dollar_purposes');
        });

        $now = now();
        // The accounts and purposes the owner named. An ad account already on the list (same name) is reused, not doubled.
        foreach ([['meta', 'IQS AK'], ['meta', 'IQS 2'], ['meta', 'IQS 3'], ['meta', 'IQS 4'], ['meta', 'IQS 5'], ['google', 'IQS Google']] as [$platform, $name]) {
            if (! DB::table('ad_accounts')->where('name', $name)->exists()) {
                DB::table('ad_accounts')->insert(['platform' => $platform, 'name' => $name, 'timezone' => 'Asia/Dhaka', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
        foreach (DB::table('ad_accounts')->orderBy('id')->get() as $a) {
            DB::table('dollar_purposes')->insert(['type' => 'Ad account', 'name' => $a->name, 'ad_account_id' => $a->id, 'is_active' => $a->is_active, 'created_at' => $now, 'updated_at' => $now]);
        }
        foreach ([['Subscription', 'Meta subscription'], ['Subscription', 'TikTok subscription'], ['Subscription', 'LinkedIn subscription'], ['Domain', 'Domain registration'], ['Payment', 'Other payment']] as [$type, $name]) {
            DB::table('dollar_purposes')->insert(['type' => $type, 'name' => $name, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        Schema::table('usd_lots', function (Blueprint $table) {
            $table->dropConstrainedForeignId('purpose_id');
        });
        Schema::dropIfExists('dollar_purposes');
    }
};
