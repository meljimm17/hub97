<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tabs', function (Blueprint $table) {
            $table->id();
            $table->string('code', 24)->unique(); // TAB-YYYYMMDD-0001
            $table->string('type', 20)->index(); // table | counter
            $table->foreignId('table_session_id')->nullable()->unique()->constrained('table_sessions')->nullOnDelete();
            $table->string('customer_name', 120);
            $table->date('shift_date')->index();
            $table->string('status', 20)->default('open')->index(); // open | closed | void
            $table->foreignId('opened_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tab_id')->constrained('tabs')->cascadeOnDelete();
            $table->unsignedSmallInteger('round_no')->default(1);
            $table->string('status', 20)->default('confirmed')->index(); // draft | confirmed | void
            $table->timestamp('confirmed_at')->nullable();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason', 255)->nullable();
            $table->timestamps();

            $table->index(['tab_id', 'status']);
        });

        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('menu_item_id')->constrained('menu_items')->restrictOnDelete();
            $table->string('name', 120);
            $table->string('station', 20)->index(); // bar | kitchen
            $table->decimal('unit_price', 10, 2);
            $table->unsignedInteger('quantity');
            $table->decimal('line_total', 10, 2);
            $table->string('kitchen_status', 20)->nullable()->index(); // preparing | served
            $table->timestamp('served_at')->nullable();
            $table->string('notes', 255)->nullable();
            $table->timestamps();
        });

        Schema::create('receipts', function (Blueprint $table) {
            $table->id();
            $table->string('receipt_no', 24)->unique(); // OR-YYYYMMDD-0001
            $table->foreignId('tab_id')->unique()->constrained('tabs')->restrictOnDelete();
            $table->foreignId('table_session_id')->nullable()->constrained('table_sessions')->nullOnDelete();
            $table->foreignId('reservation_id')->nullable()->constrained('reservations')->nullOnDelete();
            $table->string('customer_name', 120);
            $table->date('shift_date')->index();
            $table->decimal('table_subtotal', 10, 2)->default(0);
            $table->decimal('fnb_subtotal', 10, 2)->default(0);
            $table->decimal('prepayment_deduction', 10, 2)->default(0);
            $table->decimal('total_due', 10, 2)->default(0);
            $table->decimal('amount_tendered', 10, 2)->default(0);
            $table->decimal('change_due', 10, 2)->default(0);
            $table->string('payment_method', 20)->index(); // cash | gcash | bank_transfer | qr
            $table->string('payment_reference', 100)->nullable();
            $table->foreignId('cashier_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('paid_at');
            $table->timestamps();
        });

        Schema::create('receipt_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('receipt_id')->constrained('receipts')->cascadeOnDelete();
            $table->string('line_type', 25); // table_segment | fnb | prepayment
            $table->string('description', 200);
            $table->decimal('quantity', 12, 3)->default(1);
            $table->decimal('unit_price', 10, 2)->default(0);
            $table->decimal('amount', 10, 2); // negative for prepayment deduction
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('receipt_lines');
        Schema::dropIfExists('receipts');
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
        Schema::dropIfExists('tabs');
    }
};
