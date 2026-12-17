<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use Database\Factories\LabTestFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** Lab test catalogue entry with reference and critical ranges (synthetic seed data). */
class LabTest extends Model
{
    /** @use HasFactory<LabTestFactory> */
    use BelongsToBranch, HasFactory;

    protected $fillable = [
        'branch_id',
        'code',
        'name',
        'category',
        'specimen',
        'unit',
        'ref_low',
        'ref_high',
        'ref_text',
        'critical_low',
        'critical_high',
        'is_numeric',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'ref_low' => 'decimal:2',
            'ref_high' => 'decimal:2',
            'critical_low' => 'decimal:2',
            'critical_high' => 'decimal:2',
            'is_numeric' => 'boolean',
            'is_active' => 'boolean',
        ];
    }
}
