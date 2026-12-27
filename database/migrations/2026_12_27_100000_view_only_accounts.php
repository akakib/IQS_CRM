<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A view-only account (owner 2026-12-27): someone outside the team looks at the system as a manager would, and
 * nothing they press changes anything. Enforced on the server (TrackPresence), not by hiding buttons.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('view_only')->default(false)->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('view_only');
        });
    }
};
