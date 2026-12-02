<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supply_receivings', function (Blueprint $table) {
            $table->id();
            $table->string('receiving_no', 24)->unique(); // RCV-YYYYMMDD-0001
            $table->date('shift_date')->index();
            $table->foreignId('received_by')->constrained('users')->restrictOnDelete();
            $table->string('supplier', 120)->nullable();
            $table->string('notes', 255)->nullable();
            $table->timestamp('received_at');
            $table->timestamps();
        });

        Schema::create('supply_receiving_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supply_receiving_id')->constrained('supply_receivings')->cascadeOnDelete();
            $table->foreignId('inventory_item_id')->constrained('inventory_items')->restrictOnDelete();
            $table->decimal('quantity', 12, 3);
            $table->decimal('unit_cost', 10, 2)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supply_receiving_items');
        Schema::dropIfExists('supply_receivings');
    }
};
