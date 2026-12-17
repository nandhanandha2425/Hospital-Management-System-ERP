<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Per-branch, per-day accession sequence. Read with lockForUpdate inside a
 * transaction when a sample is collected. Not branch-scoped: always filter by
 * branch_id explicitly (same pattern as UhidCounter).
 */
class LabAccessionCounter extends Model
{
    protected $fillable = ['branch_id', 'counter_date', 'last_no'];

    protected function casts(): array
    {
        return ['counter_date' => 'date', 'last_no' => 'integer'];
    }
}
