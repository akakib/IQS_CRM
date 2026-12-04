<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Report as fake (owner 2026-12-04): a moderator reports an order as fake from the Cancel popup, the order waits on
 * Hold ("Reported as fake"), and a manager or owner decides. Approved: cancelled as a fake order with no point cut.
 * Not fake: the order goes back to where it was.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fake_order_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('reported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('note', 500)->nullable();
            $table->unsignedBigInteger('from_status_id')->nullable();
            $table->unsignedBigInteger('from_hold_reason_id')->nullable();
            $table->enum('status', ['pending', 'approved', 'rejected'])->default('pending');
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'order_id']);
        });

        if (! DB::table('status_reasons')->where('reason_type', 'hold')->where('system_key', 'fake_check')->exists()) {
            DB::table('status_reasons')->insert([
                'reason_type' => 'hold', 'label_en' => 'Reported as fake', 'blame_stage' => 'none', 'system_key' => 'fake_check',
                'release_mode' => 'manual', 'counts_as_break' => true, 'is_active' => true, 'sort_order' => 99, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('fake_order_reports');
        DB::table('status_reasons')->where('reason_type', 'hold')->where('system_key', 'fake_check')->delete();
    }
};
