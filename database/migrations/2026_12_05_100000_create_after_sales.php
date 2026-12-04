<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Exchange and refund after delivery (owner 2026-12-05). One case per request on a delivered order: which pieces,
 * why, who pays the delivery, whether the old pieces come back. A manager approves. Exchange: a new linked order
 * (orders.exchange_of_id) whose items are paid by an "Exchange" credit. Refund: the amount is owed on the order and
 * is paid out on Payments > Refunds (give back or keep as credit), the same as any refund.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('after_sales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->enum('kind', ['exchange', 'refund']);
            $table->enum('reason', ['problem', 'not_liked', 'other']);
            $table->enum('item_back', ['back', 'kept']);
            $table->boolean('we_pay_delivery')->default(false);   // exchange: the new parcel's delivery is free for the customer
            $table->boolean('refund_delivery')->default(false);   // refund: the delivery charge is given back too
            $table->decimal('amount', 12, 2)->default(0);         // refund: money owed back; exchange: credit on the new order
            $table->string('note', 500)->nullable();
            $table->enum('status', ['pending', 'approved', 'rejected'])->default('pending');
            $table->unsignedBigInteger('exchange_order_id')->nullable()->index();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('received_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'id']);
        });

        Schema::create('after_sale_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('after_sale_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_item_id')->constrained()->cascadeOnDelete();
            $table->decimal('qty', 12, 3);
            $table->decimal('good_qty', 12, 3)->nullable();     // came back and went on the shelf
            $table->decimal('damaged_qty', 12, 3)->nullable();  // came back unusable
            $table->index('order_item_id');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedBigInteger('exchange_of_id')->nullable()->index()->after('customer_note');
        });

        if (! DB::table('payment_methods')->where('system_key', 'exchange')->exists()) {
            DB::table('payment_methods')->insert(['system_key' => 'exchange', 'name' => 'Exchange', 'requires_trx_id' => false, 'is_active' => false, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('exchange_of_id'));
        Schema::dropIfExists('after_sale_items');
        Schema::dropIfExists('after_sales');
    }
};
