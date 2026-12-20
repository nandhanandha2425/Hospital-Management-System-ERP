<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Patient portal: patients sign in with a one-time SMS code to book OPD
 * appointments and read what the hospital released to them.
 *
 * - `patient_accounts`: one login per verified mobile. Not staff: no roles,
 *   no password, its own `patient` guard.
 * - `patient_account_links`: which patient record (UHID) an account may see,
 *   per branch. `pending` rows are Reception's verification queue: a sign-up
 *   that resembles an existing record is never linked automatically.
 * - `patient_login_codes`: hashed one-time codes (never the code itself).
 * - Bookings and registrations made by a patient have no staff author, so
 *   `appointments.created_by` and `patients.created_by` become nullable and the
 *   channel is recorded instead.
 *
 * Additive only. Portable to MySQL 8, MariaDB and SQLite: plain columns, no
 * JSON or enum types.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('patient_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('mobile', 10)->unique(); // normalised 10-digit Indian mobile, verified by SMS code
            $table->dateTime('mobile_verified_at');
            $table->string('name', 150); // as typed at sign-up; the linked patient record is the clinical identity
            $table->date('dob');
            $table->string('gender', 10); // male|female|other
            $table->string('status', 20)->default('active'); // active|suspended
            $table->dateTime('last_login_at')->nullable();
            $table->timestamps();
        });

        Schema::create('patient_account_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_account_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            // NULL while pending or rejected. One online account per patient record.
            $table->foreignId('patient_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->string('status', 20); // pending|active|rejected
            $table->text('candidate_patient_ids')->nullable(); // JSON list of possible matches, for Reception only
            $table->string('outcome', 30)->nullable(); // created_new|linked_existing|new_record_by_reception|rejected
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('reviewed_at')->nullable();
            $table->timestamps();

            $table->unique(['patient_account_id', 'branch_id']);
            $table->index(['branch_id', 'status']);
        });

        Schema::create('patient_login_codes', function (Blueprint $table) {
            $table->id();
            $table->string('mobile', 10);
            $table->char('code_hash', 64); // HMAC-SHA256 of mobile + code, keyed with the app key
            $table->dateTime('expires_at');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->dateTime('consumed_at')->nullable(); // used, or replaced by a newer code
            $table->dateTime('created_at');

            $table->index(['mobile', 'created_at']);
        });

        Schema::table('appointments', function (Blueprint $table) {
            $table->unsignedBigInteger('created_by')->nullable()->change();
            $table->string('source', 20)->default('staff'); // staff|patient_portal
            $table->foreignId('patient_account_id')->nullable()->constrained()->restrictOnDelete();
        });

        Schema::table('patients', function (Blueprint $table) {
            $table->unsignedBigInteger('created_by')->nullable()->change();
            $table->string('registered_via', 20)->default('staff'); // staff|patient_portal
        });
    }

    public function down(): void
    {
        Schema::table('patients', function (Blueprint $table) {
            $table->dropColumn('registered_via');
        });

        Schema::table('appointments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('patient_account_id');
            $table->dropColumn('source');
        });

        // created_by stays nullable on the way down: rows booked or registered online have no staff author.
        Schema::dropIfExists('patient_login_codes');
        Schema::dropIfExists('patient_account_links');
        Schema::dropIfExists('patient_accounts');
    }
};
