<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Task #38, #39, #40, #36 columns on sales
        if (Schema::hasTable('sales')) {
            Schema::table('sales', function (Blueprint $table) {
                if (!Schema::hasColumn('sales', 'tax_invoice_number')) {
                    $table->string('tax_invoice_number', 64)->nullable()->unique()->after('receipt_number');
                }
                if (!Schema::hasColumn('sales', 'discount_reason')) {
                    $table->string('discount_reason', 255)->nullable()->after('discount_total');
                }
                if (!Schema::hasColumn('sales', 'order_type')) {
                    $table->string('order_type', 24)->default('takeaway')->after('status');
                }
                if (!Schema::hasColumn('sales', 'table_id')) {
                    $table->unsignedBigInteger('table_id')->nullable()->after('order_type');
                }
                if (!Schema::hasColumn('sales', 'service_charge')) {
                    $table->decimal('service_charge', 12, 2)->default(0)->after('tax_total');
                }
            });
        }

        // Task #39: Customer marketing consent
        if (Schema::hasTable('customers')) {
            Schema::table('customers', function (Blueprint $table) {
                if (!Schema::hasColumn('customers', 'marketing_consent')) {
                    $table->boolean('marketing_consent')->default(false)->after('is_active');
                }
                if (!Schema::hasColumn('customers', 'marketing_consent_at')) {
                    $table->timestamp('marketing_consent_at')->nullable()->after('marketing_consent');
                }
            });
        }

        // Task #40: Gapless sequential invoice numbering (Cambodia GDT compliance)
        if (!Schema::hasTable('invoice_sequences')) {
            Schema::create('invoice_sequences', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('outlet_id')->default(1);
                $table->unsignedSmallInteger('year');
                $table->unsignedBigInteger('last_number')->default(0);
                $table->timestamps();
                $table->unique(['outlet_id', 'year']);
            });
        }

        // Task #40: Drag-and-drop user POS tile layout
        if (!Schema::hasTable('user_terminal_layouts')) {
            Schema::create('user_terminal_layouts', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id')->unique();
                $table->json('product_order')->nullable();
                $table->timestamps();
            });
        }

        // Task #36: Restaurant / F&B tables, modifiers, and KDS kitchen orders
        if (!Schema::hasTable('restaurant_tables')) {
            Schema::create('restaurant_tables', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('outlet_id')->default(1);
                $table->string('name', 64);
                $table->string('zone', 64)->default('Main Hall');
                $table->unsignedSmallInteger('seats')->default(4);
                $table->string('status', 24)->default('open'); // open, occupied, waiting_bill, cleaning
                $table->unsignedBigInteger('assigned_user_id')->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();
                $table->index(['outlet_id', 'status']);
            });
        }

        if (!Schema::hasTable('product_modifiers')) {
            Schema::create('product_modifiers', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('product_id')->nullable(); // null = global modifier
                $table->string('group_name', 64)->default('Add-ons');
                $table->string('name', 100);
                $table->decimal('price_delta', 12, 2)->default(0);
                $table->boolean('is_required')->default(false);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
                $table->index('product_id');
            });
        }

        if (!Schema::hasTable('kitchen_orders')) {
            Schema::create('kitchen_orders', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('outlet_id')->default(1);
                $table->unsignedBigInteger('sale_id')->nullable();
                $table->unsignedBigInteger('table_id')->nullable();
                $table->string('ticket_number', 64)->unique();
                $table->string('order_type', 24)->default('dine_in'); // dine_in, takeaway, delivery
                $table->string('station', 64)->default('Kitchen');
                $table->string('status', 24)->default('pending'); // pending, preparing, ready, served
                $table->json('items');
                $table->text('notes')->nullable();
                $table->timestamp('fired_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();
                $table->index(['outlet_id', 'status']);
            });
        }

        // Task #41: QR / Remote supervisor override approval requests
        if (!Schema::hasTable('override_requests')) {
            Schema::create('override_requests', function (Blueprint $table) {
                $table->id();
                $table->string('token', 64)->unique();
                $table->string('action', 64)->default('discount_override');
                $table->string('reason', 255)->nullable();
                $table->unsignedBigInteger('requested_by');
                $table->unsignedBigInteger('approved_by')->nullable();
                $table->string('approved_by_name', 120)->nullable();
                $table->string('approved_by_role', 64)->nullable();
                $table->string('status', 24)->default('pending'); // pending, approved, rejected, expired
                $table->timestamp('expires_at');
                $table->timestamps();
            });
        }

        // Task #41 & #42: ERP & E-Commerce integration sync logs
        if (!Schema::hasTable('integration_sync_logs')) {
            Schema::create('integration_sync_logs', function (Blueprint $table) {
                $table->id();
                $table->string('provider', 48); // quickbooks, xero, sap, shopify, woocommerce
                $table->string('direction', 24)->default('push'); // push, pull, export
                $table->unsignedInteger('records_processed')->default(0);
                $table->string('status', 24)->default('success'); // success, failed
                $table->text('summary')->nullable();
                $table->unsignedBigInteger('triggered_by')->nullable();
                $table->timestamps();
                $table->index(['provider', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('integration_sync_logs');
        Schema::dropIfExists('override_requests');
        Schema::dropIfExists('kitchen_orders');
        Schema::dropIfExists('product_modifiers');
        Schema::dropIfExists('restaurant_tables');
        Schema::dropIfExists('user_terminal_layouts');
        Schema::dropIfExists('invoice_sequences');
    }
};
