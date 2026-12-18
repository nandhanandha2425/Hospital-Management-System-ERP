<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dispensing workstream: pharmacist-owned fields on a prescription line.
 * The doctor's columns (medicine_id, medicine_name, dose, frequency, ...) are never changed by the pharmacy.
 *
 * - mapped_medicine_id: the catalogue medicine a free-text line was mapped to (the original text stays in medicine_name).
 * - dispense_quantity: the total the pharmacist entered when the prescribed quantity cannot be derived from dose/frequency.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prescription_items', function (Blueprint $table) {
            $table->foreignId('mapped_medicine_id')->nullable()->after('medicine_id')->constrained('medicines')->restrictOnDelete();
            $table->foreignId('mapped_by')->nullable()->after('mapped_medicine_id')->constrained('users')->restrictOnDelete();
            $table->dateTime('mapped_at')->nullable()->after('mapped_by');
            $table->unsignedSmallInteger('dispense_quantity')->nullable()->after('mapped_at');
            $table->foreignId('dispense_quantity_by')->nullable()->after('dispense_quantity')->constrained('users')->restrictOnDelete();
            $table->dateTime('dispense_quantity_at')->nullable()->after('dispense_quantity_by');
        });
    }

    public function down(): void
    {
        Schema::table('prescription_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('mapped_medicine_id');
            $table->dropConstrainedForeignId('mapped_by');
            $table->dropConstrainedForeignId('dispense_quantity_by');
            $table->dropColumn(['mapped_at', 'dispense_quantity', 'dispense_quantity_at']);
        });
    }
};
