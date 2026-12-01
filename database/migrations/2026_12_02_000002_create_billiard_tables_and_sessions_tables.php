<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billiard_tables', function (Blueprint $table) {
            $table->id();
            $table->string('name', 50)->unique();
            $table->string('type', 20)->index(); // standard | vip
            $table->decimal('hourly_rate', 10, 2);
            $table->string('photo_path')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('reservations', function (Blueprint $table) {
            $table->id();
            $table->string('code', 16)->unique(); // H97-XXXXXX
            $table->string('source', 20)->default('online')->index(); // online | owner | walk_in
            $table->string('status', 30)->default('held')->index();
            $table->string('customer_name', 120);
            $table->string('customer_mobile', 30);
            $table->string('customer_email', 160)->nullable();
            $table->decimal('total_amount', 10, 2)->default(0);
            $table->decimal('prepaid_amount', 10, 2)->default(0);
            $table->timestamp('hold_expires_at')->nullable()->index();
            $table->string('gcash_reference', 80)->nullable();
            $table->string('payment_proof_path')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->string('rejection_reason', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('reservation_slots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reservation_id')->constrained('reservations')->cascadeOnDelete();
            $table->foreignId('billiard_table_id')->constrained('billiard_tables')->restrictOnDelete();
            $table->date('shift_date')->index();
            $table->unsignedSmallInteger('slot_hour'); // 15..24
            $table->decimal('rate', 10, 2);
            $table->timestamp('released_at')->nullable();
            $table->timestamps();

            $table->index(['billiard_table_id', 'shift_date', 'slot_hour']);
        });

        // Partial unique index enforcing overlap lock on unreleased slots (PostgreSQL & SQLite compatible).
        DB::statement(
            'CREATE UNIQUE INDEX reservation_slots_active_lock ON reservation_slots (billiard_table_id, shift_date, slot_hour) WHERE released_at IS NULL'
        );

        Schema::create('table_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reservation_id')->nullable()->constrained('reservations')->nullOnDelete();
            $table->string('customer_name', 120);
            $table->date('shift_date')->index();
            $table->string('status', 20)->default('active')->index(); // active | stopped | billed
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable();
            $table->foreignId('opened_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('session_segments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('table_session_id')->constrained('table_sessions')->cascadeOnDelete();
            $table->foreignId('billiard_table_id')->constrained('billiard_tables')->restrictOnDelete();
            $table->decimal('hourly_rate', 10, 2);
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable();
            $table->unsignedInteger('minutes')->nullable();
            $table->decimal('amount', 10, 2)->nullable();
            $table->timestamps();

            $table->index(['billiard_table_id', 'ended_at']);
        });

        Schema::create('waiting_list_entries', function (Blueprint $table) {
            $table->id();
            $table->date('shift_date')->index();
            $table->string('customer_name', 120);
            $table->string('customer_mobile', 30)->nullable();
            $table->unsignedSmallInteger('party_size')->default(2);
            $table->string('preferred_type', 20)->nullable(); // null (any) | standard | vip
            $table->string('status', 20)->default('waiting')->index(); // waiting | seated | cancelled
            $table->foreignId('table_session_id')->nullable()->constrained('table_sessions')->nullOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->string('notes', 255)->nullable();
            $table->timestamp('seated_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('waiting_list_entries');
        Schema::dropIfExists('session_segments');
        Schema::dropIfExists('table_sessions');
        Schema::dropIfExists('reservation_slots');
        Schema::dropIfExists('reservations');
        Schema::dropIfExists('billiard_tables');
    }
};
