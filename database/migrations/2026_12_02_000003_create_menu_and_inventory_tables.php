<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menu_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80)->unique();
            $table->string('station', 20)->index(); // bar | kitchen
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('menu_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('menu_category_id')->constrained('menu_categories')->restrictOnDelete();
            $table->string('name', 120);
            $table->decimal('price', 10, 2);
            $table->string('description', 255)->nullable();
            $table->string('image_path')->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['menu_category_id', 'name']);
        });

        Schema::create('inventory_items', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120)->unique();
            $table->string('station', 20)->index(); // bar | kitchen
            $table->string('unit', 20); // pcs, g, ml, kg, L, bottle, can, pack
            $table->decimal('stock_qty', 12, 3)->default(0);
            $table->decimal('min_qty', 12, 3)->default(0);
            $table->decimal('unit_cost', 10, 2)->nullable();
            $table->timestamps();
        });

        Schema::create('menu_ingredients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('menu_item_id')->constrained('menu_items')->cascadeOnDelete();
            $table->foreignId('inventory_item_id')->constrained('inventory_items')->restrictOnDelete();
            $table->decimal('quantity', 12, 3);
            $table->timestamps();

            $table->unique(['menu_item_id', 'inventory_item_id']);
        });

        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventory_item_id')->constrained('inventory_items')->restrictOnDelete();
            $table->string('type', 30)->index(); // initial_seed | order_deduction | void_restore | receiving | adjustment | spot_check
            $table->decimal('quantity', 12, 3); // signed: negative on deduction, positive on restore/receiving
            $table->decimal('balance_after', 12, 3);
            $table->nullableMorphs('reference');
            $table->date('shift_date')->index();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('notes', 255)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
        Schema::dropIfExists('menu_ingredients');
        Schema::dropIfExists('inventory_items');
        Schema::dropIfExists('menu_items');
        Schema::dropIfExists('menu_categories');
    }
};
