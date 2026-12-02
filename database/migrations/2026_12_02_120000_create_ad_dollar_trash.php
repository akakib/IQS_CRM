<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A deleted dollar purchase or vendor payment is kept here whole (owner 2026-12-02), out of every sum, until the
// owner deletes it for good or it is put back. The live tables hold only what counts, so no total can pick up a deleted row.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ad_dollar_trash', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 10);                 // lot | payment
            $table->unsignedBigInteger('original_id');
            $table->foreignId('vendor_id')->constrained('ad_vendors')->cascadeOnDelete();
            $table->json('data');                       // the row as it was
            $table->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('deleted_at');
            $table->index(['kind', 'original_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_dollar_trash');
    }
};
