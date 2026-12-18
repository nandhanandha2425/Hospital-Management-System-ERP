<?php

/*
| Shared fixtures for the billing-core tests (required by each *Test.php here).
| Synthetic data only.
*/

use App\Enums\PaymentMethod;
use App\Models\Branch;
use App\Models\Consultation;
use App\Models\Encounter;
use App\Models\Invoice;
use App\Models\ServicePrice;
use App\Models\User;
use App\Services\Billing\InvoiceService;
use App\Services\Billing\PaymentService;

function billingBranch(string $code = 'BR1'): Branch
{
    return Branch::query()->firstOrCreate(['code' => $code], ['name' => $code === 'BR1' ? 'Main Branch' : "Branch {$code}", 'is_active' => true]);
}

/** @param  list<string>  $roles */
function billingStaff(array $roles = ['billing'], ?Branch $branch = null): User
{
    return User::factory()->withRoles(...$roles)->inBranch($branch ?? billingBranch())->create();
}

/** A visit whose consultation is signed (unless $signed is false), with a default consultation price. */
function billableEncounter(?Branch $branch = null, bool $signed = true, int $pricePaise = 30000): Encounter
{
    $branch ??= billingBranch();
    ServicePrice::query()->firstOrCreate(
        ['branch_id' => $branch->id, 'kind' => 'consultation', 'ref_id' => null],
        ['label' => 'Consultation fee', 'price_paise' => $pricePaise, 'is_active' => true],
    );
    $encounter = Encounter::factory()->completed()->create(['branch_id' => $branch->id]);
    ($signed ? Consultation::factory()->signed() : Consultation::factory())->create(['branch_id' => $branch->id, 'encounter_id' => $encounter->id]);

    return $encounter->refresh();
}

/** An issued invoice holding the consultation line, made through the services as $user. */
function issuedInvoice(User $user, ?Encounter $encounter = null): Invoice
{
    $service = app(InvoiceService::class);

    return $service->issue($user, $service->createForEncounter($user, $encounter ?? billableEncounter()));
}

/** Records a cash payment (or another method) through PaymentService. */
function payInvoice(User $user, Invoice $invoice, int $paise, string $method = 'cash', ?string $reference = null)
{
    return app(PaymentService::class)->record($user, $invoice, $paise, PaymentMethod::from($method), $reference);
}
