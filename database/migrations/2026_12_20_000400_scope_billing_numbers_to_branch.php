<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Billing core: invoice and receipt numbers come from one `invoice_counters` row
 * per branch, series and financial year (docs/phase3-contract.md, Money), so two
 * branches both issue `INV/2026/000001`. The foundation made `invoice_no` and
 * `receipt_no` globally unique, which would make the second branch's first issue
 * fail. Uniqueness is per branch, matching the counters.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropUnique(['invoice_no']);
            $table->unique(['branch_id', 'invoice_no']);
        });
        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique(['receipt_no']);
            $table->unique(['branch_id', 'receipt_no']);
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique(['branch_id', 'receipt_no']);
            $table->unique('receipt_no');
        });
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropUnique(['branch_id', 'invoice_no']);
            $table->unique('invoice_no');
        });
    }
};
