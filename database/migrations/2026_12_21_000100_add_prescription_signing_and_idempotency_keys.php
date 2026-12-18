<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Outpatient flow hardening:
 * - prescriptions are signed by the doctor (separately from the consultation note);
 *   only signed prescriptions can be dispensed;
 * - payments, dispensings and refund requests carry a one-time idempotency key so a
 *   repeated click or a retried request can never create a second record.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prescriptions', function (Blueprint $table) {
            $table->dateTime('signed_at')->nullable()->after('advice');
            $table->foreignId('signed_by')->nullable()->after('signed_at')->constrained('users')->restrictOnDelete();
        });

        foreach (['payments', 'dispensings', 'refunds'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->string('idempotency_key', 64)->nullable()->unique();
            });
        }
    }

    public function down(): void
    {
        foreach (['payments', 'dispensings', 'refunds'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropUnique(['idempotency_key']);
                $table->dropColumn('idempotency_key');
            });
        }
        Schema::table('prescriptions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('signed_by');
            $table->dropColumn('signed_at');
        });
    }
};
