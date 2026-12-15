<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 1: doctor schedules and appointments. All datetimes are UTC.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('doctor_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('doctor_id')->constrained('users')->restrictOnDelete();
            $table->unsignedTinyInteger('weekday'); // 0 (Sunday) to 6 (Saturday), as Carbon::dayOfWeek
            $table->time('start_time');
            $table->time('end_time');
            $table->unsignedSmallInteger('slot_minutes')->default(15);
            $table->date('valid_from')->nullable();
            $table->date('valid_to')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['doctor_id', 'weekday', 'is_active']);
        });

        Schema::create('appointments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('patient_id')->constrained()->restrictOnDelete();
            $table->foreignId('doctor_id')->constrained('users')->restrictOnDelete();
            $table->dateTime('slot_start');
            $table->dateTime('slot_end');
            $table->string('visit_type', 20); // new|follow_up
            $table->string('status', 20); // booked|checked_in|cancelled|no_show|completed
            // "{doctor_id}|{slot_start}" while the appointment is active, NULL after cancel/no-show.
            // The UNIQUE index is the portable double-booking guard (NULLs never collide).
            $table->string('slot_lock', 64)->nullable()->unique();
            $table->dateTime('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('cancel_reason', 255)->nullable();
            $table->text('notes')->nullable(); // short, non-clinical; encrypted cast so the column must be text
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['doctor_id', 'slot_start']);
            $table->index('patient_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('appointments');
        Schema::dropIfExists('doctor_schedules');
    }
};
