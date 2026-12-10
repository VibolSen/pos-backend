<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('product_units')) {
            Schema::create('product_units', function (Blueprint $table) {
                $table->id();
                $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
                $table->string('unit_name', 64);
                $table->unsignedInteger('conversion_factor')->default(1);
                $table->decimal('selling_price', 12, 2);
                $table->decimal('cost_price', 12, 2)->nullable();
                $table->string('barcode', 100)->nullable()->unique();
                $table->boolean('is_default')->default(false);
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->index(['product_id', 'is_active']);
            });
        }

        if (Schema::hasTable('sale_lines')) {
            Schema::table('sale_lines', function (Blueprint $table) {
                if (!Schema::hasColumn('sale_lines', 'product_unit_id')) {
                    $table->unsignedBigInteger('product_unit_id')->nullable()->after('variant_id');
                }
                if (!Schema::hasColumn('sale_lines', 'unit_name')) {
                    $table->string('unit_name', 64)->nullable()->after('product_unit_id');
                }
                if (!Schema::hasColumn('sale_lines', 'unit_multiplier')) {
                    $table->unsignedInteger('unit_multiplier')->default(1)->after('unit_name');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('sale_lines')) {
            Schema::table('sale_lines', function (Blueprint $table) {
                if (Schema::hasColumn('sale_lines', 'unit_multiplier')) {
                    $table->dropColumn('unit_multiplier');
                }
                if (Schema::hasColumn('sale_lines', 'unit_name')) {
                    $table->dropColumn('unit_name');
                }
                if (Schema::hasColumn('sale_lines', 'product_unit_id')) {
                    $table->dropColumn('product_unit_id');
                }
            });
        }
        Schema::dropIfExists('product_units');
    }
};
