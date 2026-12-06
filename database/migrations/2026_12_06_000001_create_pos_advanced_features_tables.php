<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('product_batches')) {
            Schema::create('product_batches', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('outlet_id')->default(1);
                $table->unsignedBigInteger('product_id');
                $table->string('batch_number', 100);
                $table->string('lot_number', 100)->nullable();
                $table->string('serial_number', 120)->nullable();
                $table->integer('quantity')->default(0);
                $table->decimal('unit_cost', 12, 2)->default(0);
                $table->date('manufactured_date')->nullable();
                $table->date('expiry_date')->nullable();
                $table->string('status', 32)->default('active'); // active, depleted, expired, recalled
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index(['outlet_id', 'product_id']);
                $table->index(['batch_number']);
                $table->index(['serial_number']);
            });
        }

        if (!Schema::hasTable('gift_cards')) {
            Schema::create('gift_cards', function (Blueprint $table) {
                $table->id();
                $table->string('code', 64)->unique();
                $table->unsignedBigInteger('customer_id')->nullable();
                $table->decimal('initial_balance', 12, 2);
                $table->decimal('current_balance', 12, 2);
                $table->string('currency', 8)->default('USD');
                $table->string('status', 32)->default('active'); // active, depleted, disabled, expired
                $table->date('expires_at')->nullable();
                $table->unsignedBigInteger('issued_by')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('gift_card_transactions')) {
            Schema::create('gift_card_transactions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('gift_card_id');
                $table->unsignedBigInteger('sale_id')->nullable();
                $table->string('type', 32); // issue, topup, redeem, refund
                $table->decimal('amount', 12, 2);
                $table->decimal('balance_after', 12, 2);
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('notes')->nullable();
                $table->timestamps();

                $table->index('gift_card_id');
            });
        }

        if (!Schema::hasTable('receipt_dispatches')) {
            Schema::create('receipt_dispatches', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('sale_id');
                $table->string('channel', 16); // email, sms
                $table->string('recipient', 255);
                $table->string('status', 32)->default('sent'); // sent, failed, queued
                $table->text('error_message')->nullable();
                $table->unsignedBigInteger('sent_by')->nullable();
                $table->timestamps();

                $table->index('sale_id');
            });
        }

        if (!Schema::hasTable('user_biometrics')) {
            Schema::create('user_biometrics', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->string('credential_id', 255)->unique();
                $table->string('device_name', 120)->default('Terminal Device');
                $table->text('public_key');
                $table->timestamp('last_used_at')->nullable();
                $table->timestamps();

                $table->index('user_id');
            });
        }

        if (!Schema::hasTable('emv_transactions')) {
            Schema::create('emv_transactions', function (Blueprint $table) {
                $table->id();
                $table->string('reference', 64)->unique();
                $table->unsignedBigInteger('outlet_id')->default(1);
                $table->unsignedBigInteger('user_id')->nullable();
                $table->decimal('amount', 12, 2);
                $table->string('currency', 8)->default('USD');
                $table->string('entry_mode', 32)->default('chip'); // chip, contactless, swipe
                $table->string('card_brand', 32)->nullable();
                $table->string('card_last4', 4)->nullable();
                $table->string('auth_code', 32)->nullable();
                $table->string('p2pe_token', 128)->nullable();
                $table->string('status', 32)->default('approved'); // pending, approved, declined, cancelled
                $table->string('decline_reason')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('emv_transactions');
        Schema::dropIfExists('user_biometrics');
        Schema::dropIfExists('receipt_dispatches');
        Schema::dropIfExists('gift_card_transactions');
        Schema::dropIfExists('gift_cards');
        Schema::dropIfExists('product_batches');
    }
};
