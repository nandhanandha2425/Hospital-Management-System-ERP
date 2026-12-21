<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lab_orders', function (Blueprint $table) {
            $table->foreignId('release_covering_doctor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('release_coverage_until')->nullable();
            $table->index(['release_covering_doctor_id', 'release_coverage_until'], 'lab_orders_release_coverage_index');
        });
    }

    public function down(): void
    {
        Schema::table('lab_orders', function (Blueprint $table) {
            $table->dropForeign(['release_covering_doctor_id']);
            $table->dropIndex('lab_orders_release_coverage_index');
            $table->dropColumn(['release_covering_doctor_id', 'release_coverage_until']);
        });
    }
};
