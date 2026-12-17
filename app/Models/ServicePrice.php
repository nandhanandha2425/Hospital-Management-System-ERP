<?php

namespace App\Models;

use App\Enums\ServicePriceKind;
use App\Models\Concerns\BelongsToBranch;
use Database\Factories\ServicePriceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** Price list entry (paise). kind=consultation: ref_id is the doctor (null = default); kind=lab_test: ref_id is the lab test. */
class ServicePrice extends Model
{
    /** @use HasFactory<ServicePriceFactory> */
    use BelongsToBranch, HasFactory;

    protected $fillable = [
        'branch_id',
        'kind',
        'ref_id',
        'label',
        'price_paise',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'kind' => ServicePriceKind::class,
            'price_paise' => 'integer',
            'is_active' => 'boolean',
        ];
    }
}
