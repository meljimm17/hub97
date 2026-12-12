<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('menu_items', function (Blueprint $table) {
            if (! Schema::hasColumn('menu_items', 'is_bucket_eligible')) {
                $table->boolean('is_bucket_eligible')->default(false)->after('is_active');
            }
            if (! Schema::hasColumn('menu_items', 'bucket_discount')) {
                $table->decimal('bucket_discount', 8, 2)->default(0.00)->after('is_bucket_eligible');
            }
        });

        Schema::table('orders', function (Blueprint $table) {
            if (! Schema::hasColumn('orders', 'bucket_count')) {
                $table->unsignedInteger('bucket_count')->default(0)->after('round_no');
            }
            if (! Schema::hasColumn('orders', 'bucket_discount')) {
                $table->decimal('bucket_discount', 8, 2)->default(0.00)->after('bucket_count');
            }
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['bucket_count', 'bucket_discount']);
        });

        Schema::table('menu_items', function (Blueprint $table) {
            $table->dropColumn('bucket_discount');
        });
    }
};
