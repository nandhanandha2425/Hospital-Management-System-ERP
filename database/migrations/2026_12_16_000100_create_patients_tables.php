<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 1: patient registry and per-branch UHID counters.
 *
 * Portable to MySQL 8, MariaDB and SQLite: plain columns, no JSON, no enums,
 * no partial/functional indexes. All foreign keys RESTRICT; nothing here is
 * ever deleted. See docs/phase1-schema.md for column ownership.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('patients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->string('uhid', 20)->unique(); // BR1-000231, produced by the patients service
            $table->string('name', 150);
            $table->string('name_normalized', 150)->index();
            $table->string('name_phonetic', 150)->nullable()->index(); // filled by the patients service
            $table->date('dob')->nullable();
            $table->unsignedTinyInteger('age_years_approx')->nullable(); // dob OR age required: enforced in app
            $table->string('gender', 10); // male|female|other
            $table->string('mobile', 15)->index();
            $table->string('guardian_name', 150)->nullable();
            $table->string('guardian_relation', 50)->nullable();
            $table->text('abha_id')->nullable(); // encrypted cast (ciphertext is long), not searchable
            // sha256(branch|name_normalized|dob|gender|mobile). NULL when dob is unknown or a duplicate override was approved.
            $table->char('dedup_key', 64)->nullable()->unique();
            $table->foreignId('duplicate_of_patient_id')->nullable()->constrained('patients')->restrictOnDelete();
            $table->text('duplicate_override_reason')->nullable();
            $table->foreignId('merged_into_id')->nullable()->constrained('patients')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['name_normalized', 'dob', 'gender']);
        });

        Schema::create('uhid_counters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->unique()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('last_number')->default(0); // row-locked by the UHID service
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('uhid_counters');
        Schema::dropIfExists('patients');
    }
};
