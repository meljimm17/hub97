<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billiard_tables', function (Blueprint $table) {
            $table->decimal('peak_hourly_rate', 10, 2)->nullable()->after('hourly_rate');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->boolean('is_paid')->default(false)->after('status');
            $table->timestamp('paid_at')->nullable()->after('is_paid');
            $table->string('paid_method', 20)->nullable()->after('paid_at');
        });

        Schema::table('receipts', function (Blueprint $table) {
            $table->json('split_payments')->nullable()->after('payment_reference');
        });
    }

    public function down(): void
    {
        Schema::table('receipts', function (Blueprint $table) {
            $table->dropColumn('split_payments');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['is_paid', 'paid_at', 'paid_method']);
        });

        Schema::table('billiard_tables', function (Blueprint $table) {
            $table->dropColumn('peak_hourly_rate');
        });
    }
};
