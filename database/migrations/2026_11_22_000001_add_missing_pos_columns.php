<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (!Schema::hasColumn('products', 'barcode')) {
                $table->string('barcode')->nullable()->after('sku');
            }
            if (!Schema::hasColumn('products', 'min_reorder_point')) {
                $table->integer('min_reorder_point')->default(10)->after('is_active');
            }
        });

        Schema::table('inventory_movements', function (Blueprint $table) {
            if (!Schema::hasColumn('inventory_movements', 'unit_cost')) {
                $table->decimal('unit_cost', 12, 4)->nullable()->after('quantity_change');
            }
            if (!Schema::hasColumn('inventory_movements', 'notes')) {
                $table->text('notes')->nullable()->after('reference_id');
            }
        });

        Schema::table('outlets', function (Blueprint $table) {
            if (!Schema::hasColumn('outlets', 'receipt_header')) {
                $table->string('receipt_header')->nullable()->after('phone');
            }
            if (!Schema::hasColumn('outlets', 'receipt_footer')) {
                $table->string('receipt_footer')->nullable()->after('receipt_header');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('outlets', function (Blueprint $table) {
            $table->dropColumn(['receipt_header', 'receipt_footer']);
        });

        Schema::table('inventory_movements', function (Blueprint $table) {
            $table->dropColumn(['unit_cost', 'notes']);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['barcode', 'min_reorder_point']);
        });
    }
};
