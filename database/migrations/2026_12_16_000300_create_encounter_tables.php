<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 1: encounters (check-in and queue), token counters, vitals,
 * consultations and addenda. Clinical rows are never cascade-deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('encounters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('patient_id')->constrained()->restrictOnDelete();
            $table->foreignId('doctor_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('appointment_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->string('type', 20)->default('OPD');
            $table->string('source', 20); // appointment|walk_in
            $table->string('status', 20); // waiting|in_consult|completed|cancelled
            $table->date('token_date');
            $table->unsignedInteger('token_no');
            $table->integer('queue_priority')->default(0); // reorder / emergency bump
            $table->string('queue_reorder_reason', 255)->nullable();
            $table->dateTime('checked_in_at');
            $table->dateTime('called_at')->nullable();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->string('cancel_reason', 255)->nullable();
            $table->string('fee_status', 20)->default('pending'); // pending|waived|paid
            $table->foreignId('checked_in_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['doctor_id', 'token_date', 'token_no']);
            $table->index(['doctor_id', 'token_date', 'status']);
            $table->index('patient_id');
        });

        Schema::create('token_counters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('doctor_id')->constrained('users')->restrictOnDelete();
            $table->date('token_date');
            $table->unsignedInteger('last_no')->default(0); // row-locked by the check-in service
            $table->timestamps();

            $table->unique(['doctor_id', 'token_date']);
        });

        Schema::create('vitals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('encounter_id')->constrained()->restrictOnDelete();
            $table->foreignId('patient_id')->constrained()->restrictOnDelete();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->dateTime('recorded_at');
            $table->unsignedSmallInteger('bp_systolic')->nullable();
            $table->unsignedSmallInteger('bp_diastolic')->nullable();
            $table->unsignedSmallInteger('pulse')->nullable();
            $table->decimal('temperature_c', 4, 1)->nullable();
            $table->decimal('weight_kg', 5, 2)->nullable();
            $table->decimal('height_cm', 5, 1)->nullable();
            $table->unsignedTinyInteger('spo2')->nullable();
            // A correction inserts a new row; the old row points at it and stays.
            $table->foreignId('superseded_by_id')->nullable()->constrained('vitals')->restrictOnDelete();
            $table->timestamps();

            $table->index(['encounter_id', 'recorded_at']);
            $table->index('patient_id');
        });

        Schema::create('consultations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('encounter_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('doctor_id')->constrained('users')->restrictOnDelete();
            $table->text('chief_complaint')->nullable();
            $table->longText('notes')->nullable(); // encrypted cast: not searchable
            $table->text('diagnosis')->nullable();
            $table->string('status', 20)->default('draft'); // draft|signed
            $table->dateTime('signed_at')->nullable();
            $table->foreignId('signed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index('doctor_id');
        });

        Schema::create('consultation_addenda', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('consultation_id')->constrained()->restrictOnDelete();
            $table->foreignId('author_id')->constrained('users')->restrictOnDelete();
            $table->text('body');
            $table->timestamp('created_at')->nullable(); // append-only: no updated_at
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('consultation_addenda');
        Schema::dropIfExists('consultations');
        Schema::dropIfExists('vitals');
        Schema::dropIfExists('token_counters');
        Schema::dropIfExists('encounters');
    }
};
