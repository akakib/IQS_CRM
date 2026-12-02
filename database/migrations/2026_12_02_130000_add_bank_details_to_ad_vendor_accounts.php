<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A vendor's bank account also keeps its branch, routing number and SWIFT code (owner 2026-12-02).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ad_vendor_accounts', function (Blueprint $table) {
            $table->string('branch_name', 80)->nullable()->after('bank_name');
            $table->string('routing_no', 20)->nullable()->after('branch_name');
            $table->string('swift_code', 20)->nullable()->after('routing_no');
        });
    }

    public function down(): void
    {
        Schema::table('ad_vendor_accounts', function (Blueprint $table) {
            $table->dropColumn(['branch_name', 'routing_no', 'swift_code']);
        });
    }
};
