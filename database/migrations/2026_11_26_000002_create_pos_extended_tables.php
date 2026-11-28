<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('purchase_orders')) {
            Schema::create('purchase_orders', function (Blueprint $table) {
                $table->id();
                $table->string('po_number', 64)->unique();
                $table->unsignedBigInteger('outlet_id')->default(1);
                $table->unsignedBigInteger('supplier_id')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->string('status', 32)->default('draft'); // draft, ordered, partially_received, received, cancelled
                $table->decimal('total_amount', 12, 2)->default(0);
                $table->date('expected_date')->nullable();
                $table->text('notes')->nullable();
                $table->timestamp('ordered_at')->nullable();
                $table->timestamp('received_at')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('purchase_order_items')) {
            Schema::create('purchase_order_items', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('purchase_order_id');
                $table->unsignedBigInteger('product_id');
                $table->integer('quantity_ordered');
                $table->integer('quantity_received')->default(0);
                $table->decimal('unit_cost', 12, 2)->default(0);
                $table->decimal('subtotal', 12, 2)->default(0);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('promotions')) {
            Schema::create('promotions', function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->string('code', 64)->unique();
                $table->string('type', 20)->default('percentage'); // percentage, fixed
                $table->decimal('value', 10, 2);
                $table->decimal('min_spend', 10, 2)->default(0);
                $table->boolean('is_active')->default(true);
                $table->date('starts_at')->nullable();
                $table->date('ends_at')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('settings')) {
            Schema::create('settings', function (Blueprint $table) {
                $table->id();
                $table->string('key', 100)->unique();
                $table->text('value')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_order_items');
        Schema::dropIfExists('purchase_orders');
        Schema::dropIfExists('promotions');
        Schema::dropIfExists('settings');
    }
};
