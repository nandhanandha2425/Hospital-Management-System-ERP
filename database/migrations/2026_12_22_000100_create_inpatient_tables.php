<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4: wards, beds, admissions and their append-only history.
 *
 * Two portable unique indexes make double booking impossible even if two
 * requests race past the application checks:
 *  - beds.occupied_by_admission_id is UNIQUE: a bed holds one admission, an
 *    admission sits in one bed (NULL = free; NULLs never collide);
 *  - admissions.active_patient_id is UNIQUE and equals patient_id only while
 *    the patient is admitted (NULL after discharge), so a patient has at most
 *    one open admission. No partial/filtered index needed (MySQL and MariaDB).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->string('name', 80);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['branch_id', 'name']);
        });

        Schema::create('admissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('patient_id')->constrained()->restrictOnDelete();
            $table->foreignId('attending_doctor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('status', 20)->default('admitted');
            $table->unsignedBigInteger('active_patient_id')->nullable()->unique();
            $table->text('reason');
            $table->timestamp('admitted_at');
            $table->foreignId('admitted_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('discharged_at')->nullable();
            $table->foreignId('discharged_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('discharge_note')->nullable();
            $table->timestamps();

            $table->index(['branch_id', 'status']);
            $table->index('patient_id');
        });

        Schema::create('beds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('ward_id')->constrained()->restrictOnDelete();
            $table->string('code', 20);
            $table->boolean('is_active')->default(true);
            $table->foreignId('occupied_by_admission_id')->nullable()->unique()->constrained('admissions')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['ward_id', 'code']);
            $table->index('branch_id');
        });

        Schema::create('admission_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('admission_id')->constrained()->restrictOnDelete();
            $table->string('type', 20);
            $table->foreignId('from_bed_id')->nullable()->constrained('beds')->restrictOnDelete();
            $table->foreignId('to_bed_id')->nullable()->constrained('beds')->restrictOnDelete();
            $table->text('reason')->nullable();
            $table->foreignId('performed_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('occurred_at');
            $table->timestamps();

            $table->index(['admission_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admission_events');
        Schema::dropIfExists('beds');
        Schema::dropIfExists('admissions');
        Schema::dropIfExists('wards');
    }
};
