<?php

namespace App\Models;

use App\Enums\PaymentMethod;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Exceptions\ImmutableRecordException;
use Database\Factories\PaymentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Money received against an invoice. Has a receipt number. Never edited or deleted; a mistake is reversed by a refund. */
class Payment extends Model
{
    /** @use HasFactory<PaymentFactory> */
    use BelongsToBranch, HasFactory;

    protected $fillable = [
        'branch_id',
        'invoice_id',
        'receipt_no',
        'amount_paise',
        'method',
        'reference',
        'received_by',
        'received_at',
        'idempotency_key',
    ];

    protected static function booted(): void
    {
        static::updating(function () {
            throw ImmutableRecordException::appendOnly('Payment', 'update');
        });
        static::deleting(function () {
            throw ImmutableRecordException::appendOnly('Payment', 'delete');
        });
    }

    protected function casts(): array
    {
        return [
            'amount_paise' => 'integer',
            'method' => PaymentMethod::class,
            'received_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /** @return BelongsTo<User, $this> */
    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /** @return HasMany<Refund, $this> */
    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class)->orderBy('id');
    }
}
