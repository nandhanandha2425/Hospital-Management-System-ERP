<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Append-only, hash-chained audit trail.
 *
 * Portable to MySQL 8, MariaDB and SQLite: no JSON columns, no generated
 * columns, no triggers. branch_id intentionally has no foreign key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->dateTime('occurred_at', 6)->index(); // UTC, microseconds
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->unsignedBigInteger('branch_id')->nullable()->index();
            $table->string('action', 100)->index();
            $table->string('entity_type', 100)->nullable();
            $table->string('entity_id', 64)->nullable();
            $table->string('reason', 500)->nullable();
            $table->string('ip', 45)->nullable();
            $table->char('user_agent_hash', 64)->nullable();
            $table->text('metadata')->nullable(); // canonical JSON text, non-PII only
            $table->char('prev_hash', 64);
            $table->char('hash', 64)->unique();

            $table->index(['entity_type', 'entity_id']);
        });

        // Single-row table holding the tip of the chain. Writers take a row
        // lock on it so concurrent requests append strictly one after another.
        Schema::create('audit_chain_heads', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('last_log_id')->nullable();
            $table->char('last_hash', 64);
            $table->dateTime('updated_at', 6)->nullable();
        });

        DB::table('audit_chain_heads')->insert([
            'id' => 1,
            'last_log_id' => null,
            'last_hash' => str_repeat('0', 64),
            'updated_at' => null,
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_chain_heads');
        Schema::dropIfExists('audit_logs');
    }
};
