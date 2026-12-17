<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use Database\Factories\MedicineFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** Medicine catalogue entry (prescribing aid; stock/batches are Phase 3). */
class Medicine extends Model
{
    /** @use HasFactory<MedicineFactory> */
    use BelongsToBranch, HasFactory;

    protected $fillable = [
        'branch_id',
        'name',
        'generic_name',
        'strength',
        'form',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }
}
