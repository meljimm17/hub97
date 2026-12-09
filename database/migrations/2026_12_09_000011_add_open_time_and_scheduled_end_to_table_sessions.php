<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('table_sessions', function (Blueprint $table) {
            $table->boolean('is_open_time')->default(false)->after('status');
            $table->timestamp('scheduled_end_at')->nullable()->after('ended_at');
        });
    }

    public function down(): void
    {
        Schema::table('table_sessions', function (Blueprint $table) {
            $table->dropColumn(['is_open_time', 'scheduled_end_at']);
        });
    }
};
