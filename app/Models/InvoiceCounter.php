<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Per-branch, per-series (INV|RCT), per-Indian-financial-year number sequence.
 * Read with lockForUpdate in a transaction. Not branch-scoped: always filter by
 * branch_id explicitly (same pattern as UhidCounter).
 */
class InvoiceCounter extends Model
{
    protected $fillable = ['branch_id', 'series', 'fiscal_year', 'last_no'];

    protected function casts(): array
    {
        return ['fiscal_year' => 'integer', 'last_no' => 'integer'];
    }
}
