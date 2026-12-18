<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3: pharmacy batches, stock ledger and dispensing; billing prices,
 * invoices, payments (receipts) and refunds. Money is stored as integer paise
 * (never floats). Nothing is cascade-deleted; ledgers are append-only.
 * Portable to MySQL 8 and MariaDB (string statuses, no DB enums).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('medicine_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('medicine_id')->constrained()->restrictOnDelete();
            $table->string('batch_no', 50);
            $table->date('expiry_date');
            $table->unsignedBigInteger('unit_price_paise'); // selling price per unit
            $table->unsignedInteger('received_quantity');
            $table->unsignedInteger('quantity_on_hand'); // changed only by StockService under a row lock
            $table->string('supplier_name', 150)->nullable();
            $table->dateTime('received_at');
            $table->foreignId('received_by')->constrained('users')->restrictOnDelete();
            $table->boolean('is_active')->default(true); // false = quarantined / written off
            $table->timestamps();

            $table->unique(['branch_id', 'medicine_id', 'batch_no']);
            $table->index(['branch_id', 'medicine_id', 'expiry_date']);
        });

        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('medicine_batch_id')->constrained()->restrictOnDelete();
            $table->string('type', 20); // receipt|dispense|adjustment|write_off
            $table->integer('quantity'); // signed: + adds stock, - removes
            $table->unsignedInteger('balance_after');
            $table->string('reason', 255)->nullable(); // required for adjustment and write_off
            $table->string('reference_type', 40)->nullable(); // e.g. dispensing
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->dateTime('occurred_at');
            $table->timestamps();

            $table->index(['medicine_batch_id', 'id']);
            $table->index(['reference_type', 'reference_id']);
        });

        Schema::create('dispensings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('prescription_id')->constrained()->restrictOnDelete();
            $table->foreignId('patient_id')->constrained()->restrictOnDelete();
            $table->foreignId('encounter_id')->constrained()->restrictOnDelete();
            $table->foreignId('dispensed_by')->constrained('users')->restrictOnDelete();
            $table->dateTime('dispensed_at');
            $table->string('note', 255)->nullable();
            $table->timestamps();

            $table->index('prescription_id');
        });

        Schema::create('dispensing_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('dispensing_id')->constrained()->restrictOnDelete();
            $table->foreignId('prescription_item_id')->constrained()->restrictOnDelete();
            $table->foreignId('medicine_id')->constrained()->restrictOnDelete();
            $table->foreignId('medicine_batch_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->unsignedBigInteger('unit_price_paise');
            $table->unsignedBigInteger('line_total_paise');
            $table->timestamps();

            $table->index('prescription_item_id');
        });

        Schema::create('service_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->string('kind', 20); // consultation|lab_test|other
            $table->unsignedBigInteger('ref_id')->nullable(); // doctor user id (consultation) or lab_test id; null = default for the kind
            $table->string('label', 150);
            $table->unsignedBigInteger('price_paise');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['branch_id', 'kind', 'ref_id']);
        });

        Schema::create('invoice_counters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->string('series', 10); // INV or RCT
            $table->unsignedSmallInteger('fiscal_year'); // starting year of the Indian FY (Apr-Mar)
            $table->unsignedInteger('last_no')->default(0); // row-locked on issue
            $table->timestamps();

            $table->unique(['branch_id', 'series', 'fiscal_year']);
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('patient_id')->constrained()->restrictOnDelete();
            $table->foreignId('encounter_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('invoice_no', 30)->nullable()->unique(); // assigned when issued
            $table->string('status', 20)->default('draft'); // draft|issued|cancelled
            $table->unsignedBigInteger('subtotal_paise')->default(0);
            $table->unsignedBigInteger('discount_paise')->default(0);
            $table->unsignedBigInteger('total_paise')->default(0);
            $table->string('discount_reason', 255)->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->dateTime('issued_at')->nullable();
            $table->foreignId('issued_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('cancel_reason', 255)->nullable();
            $table->timestamps();

            $table->index(['branch_id', 'status']);
            $table->index('patient_id');
            $table->index('encounter_id');
        });

        Schema::create('invoice_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('invoice_id')->constrained()->restrictOnDelete();
            $table->string('kind', 20); // consultation|lab|pharmacy|other
            $table->string('description', 200);
            $table->string('source_type', 40)->nullable(); // encounter|lab_order_item|dispensing_item
            $table->unsignedBigInteger('source_id')->nullable();
            $table->unsignedInteger('quantity')->default(1);
            $table->unsignedBigInteger('unit_price_paise');
            $table->unsignedBigInteger('amount_paise');
            $table->timestamps();

            $table->index('invoice_id');
            $table->index(['source_type', 'source_id']);
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('invoice_id')->constrained()->restrictOnDelete();
            $table->string('receipt_no', 30)->unique();
            $table->unsignedBigInteger('amount_paise');
            $table->string('method', 20); // cash|card|upi|other
            $table->string('reference', 100)->nullable(); // card slip / UPI transaction id
            $table->foreignId('received_by')->constrained('users')->restrictOnDelete();
            $table->dateTime('received_at');
            $table->timestamps();

            $table->index('invoice_id');
        });

        Schema::create('refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('invoice_id')->constrained()->restrictOnDelete();
            $table->foreignId('payment_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('amount_paise');
            $table->string('reason', 255);
            $table->string('status', 20)->default('requested'); // requested|approved|rejected
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->dateTime('requested_at');
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('decided_at')->nullable();
            $table->string('decision_note', 255)->nullable();
            $table->string('refund_method', 20)->nullable(); // how the money went back
            $table->timestamps();

            $table->index(['branch_id', 'status']);
            $table->index('payment_id');
        });
    }

    public function down(): void
    {
        foreach (['refunds', 'payments', 'invoice_items', 'invoices', 'invoice_counters', 'service_prices', 'dispensing_items', 'dispensings', 'stock_movements', 'medicine_batches'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
