<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('menu_items', function (Blueprint $table) {
            $table->string('drink_temp', 20)->nullable()->after('description'); // hot | cold | null
            $table->boolean('is_bucket_eligible')->default(false)->after('is_active');
        });

        Schema::table('inventory_items', function (Blueprint $table) {
            $table->string('item_type', 20)->default('ingredient')->after('station'); // ingredient | equipment | supply
            $table->decimal('addon_price', 10, 2)->nullable()->after('unit_cost');
            $table->decimal('addon_qty', 12, 3)->nullable()->after('addon_price');
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->json('customizations')->nullable()->after('notes');
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn('customizations');
        });

        Schema::table('inventory_items', function (Blueprint $table) {
            $table->dropColumn(['item_type', 'addon_price', 'addon_qty']);
        });

        Schema::table('menu_items', function (Blueprint $table) {
            $table->dropColumn(['drink_temp', 'is_bucket_eligible']);
        });
    }
};
