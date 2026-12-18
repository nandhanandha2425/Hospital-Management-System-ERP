<?php

namespace App\Models;

use App\Enums\InvoiceItemKind;
use App\Models\Concerns\BelongsToBranch;
use Database\Factories\InvoiceItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One invoice line. source_type/source_id link back to what was billed so nothing is billed twice. */
class InvoiceItem extends Model
{
    /** @use HasFactory<InvoiceItemFactory> */
    use BelongsToBranch, HasFactory;

    protected $fillable = [
        'branch_id',
        'invoice_id',
        'kind',
        'description',
        'source_type',
        'source_id',
        'quantity',
        'unit_price_paise',
        'amount_paise',
    ];

    protected function casts(): array
    {
        return [
            'kind' => InvoiceItemKind::class,
            'quantity' => 'integer',
            'unit_price_paise' => 'integer',
            'amount_paise' => 'integer',
        ];
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
