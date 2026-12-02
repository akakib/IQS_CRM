<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A dollar vendor's own accounts (owner 2026-12-02): several each, bKash / Nagad / Rocket / Upay (mobile) or a bank;
// a payment to the vendor says which of them it went to.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ad_vendor_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_id')->constrained('ad_vendors')->cascadeOnDelete();
            $table->string('kind', 20);                       // bkash, nagad, rocket, upay, bank, other
            $table->string('account_no', 40);
            $table->string('bank_name', 80)->nullable();      // a bank account: the bank (and branch)
            $table->string('holder_name', 120)->nullable();
            $table->boolean('is_active')->default(true);      // removed from the vendor: kept for old payments
            $table->timestamps();
            $table->index(['vendor_id', 'is_active']);
        });
        Schema::table('vendor_payments', function (Blueprint $table) {
            $table->foreignId('vendor_account_id')->nullable()->after('payment_method_id')->constrained('ad_vendor_accounts')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('vendor_payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('vendor_account_id');
        });
        Schema::dropIfExists('ad_vendor_accounts');
    }
};
