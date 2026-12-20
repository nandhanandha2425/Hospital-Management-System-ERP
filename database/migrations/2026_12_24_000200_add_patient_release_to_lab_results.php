<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lab approval and release to the patient are separate steps
 * (docs/lab-results.md, "Release to the patient").
 *
 * Approval by a second lab technician shows a result to the doctor. The
 * patient portal shows it only after the treating doctor releases that exact
 * version: `released_by` / `released_at` are stamped once on the approved row
 * and never change. A correction is a new version, so it needs its own release.
 *
 * Additive only, no backfill: results approved before this change stay hidden
 * from patients until a doctor releases them. Portable to MySQL 8, MariaDB and SQLite.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lab_results', function (Blueprint $table) {
            $table->foreignId('released_by')->nullable()->after('approved_at')->constrained('users')->restrictOnDelete();
            $table->dateTime('released_at')->nullable()->after('released_by');
        });
    }

    public function down(): void
    {
        Schema::table('lab_results', function (Blueprint $table) {
            $table->dropConstrainedForeignId('released_by');
            $table->dropColumn('released_at');
        });
    }
};
