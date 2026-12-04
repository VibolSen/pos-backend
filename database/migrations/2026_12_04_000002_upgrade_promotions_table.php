<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('promotions', function (Blueprint $table) {
            $table->string('code', 64)->nullable()->change();
            $table->string('scope', 20)->default('cart')->after('type'); // cart, product, category
            $table->json('target_ids')->nullable()->after('scope');
            $table->unsignedInteger('buy_qty')->nullable()->after('target_ids');
            $table->unsignedInteger('get_qty')->nullable()->after('buy_qty');
            $table->unsignedBigInteger('reward_product_id')->nullable()->after('get_qty');
            $table->boolean('auto_apply')->default(false)->after('is_active');
            $table->string('event_name', 120)->nullable()->after('auto_apply');
        });
    }

    public function down(): void
    {
        Schema::table('promotions', function (Blueprint $table) {
            $table->dropColumn([
                'scope',
                'target_ids',
                'buy_qty',
                'get_qty',
                'reward_product_id',
                'auto_apply',
                'event_name',
            ]);
        });
    }
};
