<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Order Management counts its tabs on every page. The ended stages (delivered, returned, cancelled) count only the
 * day's orders, by their last change: with this index those are found without reading every old order (owner 2026-12-22).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->index(['status_id', 'updated_at']));
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropIndex(['status_id', 'updated_at']));
    }
};
