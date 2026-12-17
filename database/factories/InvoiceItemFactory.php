<?php

namespace Database\Factories;

use App\Enums\InvoiceItemKind;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use Database\Factories\Concerns\BuildsClinicalFixtures;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<InvoiceItem> */
class InvoiceItemFactory extends Factory
{
    use BuildsClinicalFixtures;

    protected $model = InvoiceItem::class;

    public function definition(): array
    {
        return [
            'branch_id' => fn () => self::defaultBranchId(),
            'invoice_id' => fn (array $a) => Invoice::factory()->create(['branch_id' => $a['branch_id']])->id,
            'kind' => InvoiceItemKind::Other,
            'description' => 'Synthetic service',
            'quantity' => 1,
            'unit_price_paise' => 10000,
            'amount_paise' => 10000,
        ];
    }
}
