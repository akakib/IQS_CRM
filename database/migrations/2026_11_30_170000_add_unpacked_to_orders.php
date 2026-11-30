<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** When a box was opened and its items put back (Undo pack), and by whom: the Undo pack history. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('unpacked_at')->nullable()->index();
            $table->foreignId('unpacked_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('unpacked_by');
            $table->dropColumn('unpacked_at');
        });
    }
};
