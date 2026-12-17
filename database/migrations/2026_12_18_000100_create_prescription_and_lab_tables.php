<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2: medicine catalogue, prescriptions, lab test catalogue, lab orders,
 * order items (one per test, carries the sample status), versioned results
 * and the accession-number counter. Clinical rows are never cascade-deleted.
 * Portable to MySQL 8 and MariaDB (string statuses, no DB enums, no JSON queries).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('medicines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->string('name', 150);
            $table->string('generic_name', 150)->nullable();
            $table->string('strength', 50)->nullable();
            $table->string('form', 30)->nullable(); // tablet|capsule|syrup|injection|...
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['branch_id', 'name']);
        });

        Schema::create('prescriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('encounter_id')->constrained()->restrictOnDelete();
            $table->foreignId('patient_id')->constrained()->restrictOnDelete();
            $table->foreignId('consultation_id')->constrained()->restrictOnDelete();
            $table->foreignId('doctor_id')->constrained('users')->restrictOnDelete();
            $table->string('status', 20)->default('active'); // active|cancelled (dispensing status is Phase 3)
            $table->string('advice', 500)->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('cancel_reason', 255)->nullable();
            $table->timestamps();

            $table->index(['encounter_id', 'status']);
            $table->index('patient_id');
        });

        Schema::create('prescription_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('prescription_id')->constrained()->restrictOnDelete();
            $table->foreignId('medicine_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('medicine_name', 150); // snapshot, or free text when not in the catalogue
            $table->string('strength', 50)->nullable();
            $table->string('form', 30)->nullable();
            $table->string('dose', 50);            // e.g. "1 tablet", "5 ml"
            $table->string('frequency', 50);       // e.g. "1-0-1", "TDS", "SOS"
            $table->unsignedSmallInteger('duration_days');
            $table->string('route', 30)->default('oral');
            $table->string('instructions', 255)->nullable(); // e.g. "after food"
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->index('prescription_id');
        });

        Schema::create('lab_tests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->string('code', 30);
            $table->string('name', 150);
            $table->string('category', 50)->nullable(); // haematology|biochemistry|...
            $table->string('specimen', 50)->nullable();  // blood|urine|...
            $table->string('unit', 30)->nullable();
            $table->decimal('ref_low', 10, 2)->nullable();
            $table->decimal('ref_high', 10, 2)->nullable();
            $table->string('ref_text', 150)->nullable(); // for non-numeric tests, e.g. "Negative"
            $table->decimal('critical_low', 10, 2)->nullable();
            $table->decimal('critical_high', 10, 2)->nullable();
            $table->boolean('is_numeric')->default(true);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['branch_id', 'code']);
        });

        Schema::create('lab_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('encounter_id')->constrained()->restrictOnDelete();
            $table->foreignId('patient_id')->constrained()->restrictOnDelete();
            $table->foreignId('consultation_id')->constrained()->restrictOnDelete();
            $table->foreignId('ordered_by')->constrained('users')->restrictOnDelete();
            $table->string('priority', 20)->default('routine'); // routine|urgent
            $table->string('clinical_note', 255)->nullable();
            $table->timestamps();

            $table->index('encounter_id');
            $table->index('patient_id');
        });

        Schema::create('lab_accession_counters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->date('counter_date');
            $table->unsignedInteger('last_no')->default(0); // row-locked when a sample is collected
            $table->timestamps();

            $table->unique(['branch_id', 'counter_date']);
        });

        Schema::create('lab_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('lab_order_id')->constrained()->restrictOnDelete();
            $table->foreignId('lab_test_id')->constrained()->restrictOnDelete();
            // Snapshot of the test at order time, so a catalogue edit never rewrites history.
            $table->string('test_code', 30);
            $table->string('test_name', 150);
            $table->string('specimen', 50)->nullable();
            // ordered|collected|received|rejected|entered|approved|cancelled (docs/phase2-contract.md)
            $table->string('status', 20)->default('ordered');
            $table->string('accession_no', 30)->nullable()->unique(); // set at collection
            $table->dateTime('collected_at')->nullable();
            $table->foreignId('collected_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('received_at')->nullable();
            $table->foreignId('received_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('rejected_at')->nullable();
            $table->foreignId('rejected_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('rejection_reason', 255)->nullable();
            $table->unsignedSmallInteger('rejection_count')->default(0);
            $table->dateTime('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('cancel_reason', 255)->nullable();
            $table->dateTime('doctor_viewed_at')->nullable();
            $table->timestamps();

            $table->index(['lab_order_id', 'status']);
            $table->index(['branch_id', 'status']);
        });

        Schema::create('lab_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('lab_order_item_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('version')->default(1);
            // entered (awaiting approval)|approved|returned (sent back by approver)|superseded (replaced by a correction)
            $table->string('status', 20)->default('entered');
            $table->string('value', 100);
            $table->string('unit', 30)->nullable();
            $table->string('ref_range', 100)->nullable(); // snapshot, e.g. "13.0 - 17.0"
            $table->string('flag', 20)->default('normal'); // normal|low|high|critical_low|critical_high|abnormal
            $table->string('comment', 500)->nullable();
            $table->foreignId('entered_by')->constrained('users')->restrictOnDelete();
            $table->dateTime('entered_at');
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('approved_at')->nullable();
            $table->foreignId('returned_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('returned_at')->nullable();
            $table->string('return_reason', 255)->nullable();
            $table->string('amend_reason', 255)->nullable(); // required on version > 1
            $table->timestamps();

            $table->unique(['lab_order_item_id', 'version']);
            $table->index(['branch_id', 'status']);
        });
    }

    public function down(): void
    {
        foreach (['lab_results', 'lab_order_items', 'lab_accession_counters', 'lab_orders', 'lab_tests', 'prescription_items', 'prescriptions', 'medicines'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
