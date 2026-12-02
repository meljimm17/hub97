<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 60)->index();
            $table->string('module', 40)->index();
            $table->string('description', 255);
            $table->nullableMorphs('subject');
            $table->text('meta')->nullable();
            $table->timestamps();
        });

        Schema::table('menu_items', function (Blueprint $table) {
            $table->boolean('is_archived')->default(false)->index()->after('is_active');
        });

        Schema::table('inventory_items', function (Blueprint $table) {
            $table->boolean('is_archived')->default(false)->index()->after('unit_cost');
        });
    }

    public function down(): void
    {
        Schema::table('inventory_items', function (Blueprint $table) {
            $table->dropIndex(['is_archived']);
            $table->dropColumn('is_archived');
        });

        Schema::table('menu_items', function (Blueprint $table) {
            $table->dropIndex(['is_archived']);
            $table->dropColumn('is_archived');
        });

        Schema::dropIfExists('audit_logs');
    }
};
