<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->string('key', 80)->unique();
            $table->text('value')->nullable();
            $table->timestamps();
        });

        Schema::create('inventory_counts', function (Blueprint $table) {
            $table->id();
            $table->date('shift_date')->index();
            $table->foreignId('inventory_item_id')->constrained('inventory_items')->restrictOnDelete();
            $table->decimal('expected_qty', 12, 3);
            $table->decimal('counted_qty', 12, 3);
            $table->decimal('variance', 12, 3);
            $table->foreignId('counted_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['shift_date', 'inventory_item_id']);
        });

        Schema::create('shift_closings', function (Blueprint $table) {
            $table->id();
            $table->date('shift_date')->unique();
            $table->decimal('table_sales', 10, 2)->default(0);
            $table->decimal('fnb_sales', 10, 2)->default(0);
            $table->decimal('cash_total', 10, 2)->default(0);
            $table->decimal('gcash_total', 10, 2)->default(0);
            $table->decimal('bank_transfer_total', 10, 2)->default(0);
            $table->decimal('qr_total', 10, 2)->default(0);
            $table->decimal('prepayments_applied', 10, 2)->default(0);
            $table->foreignId('closed_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('closed_at');
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shift_closings');
        Schema::dropIfExists('inventory_counts');
        Schema::dropIfExists('settings');
    }
};
