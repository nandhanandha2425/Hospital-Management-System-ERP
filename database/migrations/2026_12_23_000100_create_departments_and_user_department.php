<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Doctor specialties ("departments"). Departments are a hospital-wide list; a staff
 * account points at one (optional). Appointments and visits keep pointing at the
 * doctor, never at a department, so changing a doctor's specialty rewrites no history.
 */
return new class extends Migration
{
    /** Starting list. The first four match the OPD demo roster. */
    private const DEFAULTS = [
        'General Medicine',
        'Paediatrics',
        'Orthopaedics',
        'Gynaecology',
        'Cardiology',
        'Dermatology',
        'ENT',
        'Ophthalmology',
    ];

    public function up(): void
    {
        Schema::create('departments', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80)->unique();
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('department_id')->nullable()->after('staff_id')->constrained('departments')->restrictOnDelete();
        });

        $now = now();
        DB::table('departments')->insert(array_map(fn (string $name) => ['name' => $name, 'created_at' => $now, 'updated_at' => $now], self::DEFAULTS));
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('department_id');
        });

        Schema::dropIfExists('departments');
    }
};
