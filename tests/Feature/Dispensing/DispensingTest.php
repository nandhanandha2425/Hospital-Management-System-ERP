<?php

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Consultation;
use App\Models\Dispensing;
use App\Models\DispensingItem;
use App\Models\Medicine;
use App\Models\MedicineBatch;
use App\Models\Prescription;
use App\Models\PrescriptionItem;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Pharmacy\StockService;
use Inertia\Testing\AssertableInertia as Page;

beforeEach(function () {
    $this->rx = Prescription::factory()->create(['consultation_id' => Consultation::factory()->signed()->create()->id, 'created_at' => now()->subDays(40)]);
    $this->actor = User::factory()->withRoles('pharmacist')->inBranch($this->rx->branch)->create();
    $this->medicine = Medicine::factory()->create();
    $this->item = PrescriptionItem::factory()->create(['prescription_id' => $this->rx->id, 'medicine_id' => $this->medicine->id]);
    $this->url = "/pharmacy/prescriptions/{$this->rx->id}";
    $this->line = ['prescription_item_id' => $this->item->id];
    $this->actingAs($this->actor);
});

afterEach(function () {
    foreach (MedicineBatch::acrossBranches()->get() as $batch) {
        expect((int) StockMovement::acrossBranches()->where('medicine_batch_id', $batch->id)->sum('quantity'))->toBe($batch->quantity_on_hand);
    }
});

function receiveDispenseTestStock(User $actor, Medicine $medicine, string $batch, int $days, int $qty, int $price = 200): MedicineBatch
{
    return app(StockService::class)->receive($actor, $medicine, ['batch_no' => $batch, 'expiry_date' => now()->addDays($days)->toDateString(), 'quantity' => $qty, 'unit_price_paise' => $price]);
}

it('dispenses across eligible batches in FEFO order at allocated prices and removes a complete prescription from the queue', function () {
    $late = receiveDispenseTestStock($this->actor, $this->medicine, 'late', 60, 10, 199);
    $soon = receiveDispenseTestStock($this->actor, $this->medicine, 'soon', 30, 4, 121);
    receiveDispenseTestStock($this->actor, $this->medicine, 'expired', 1, 10);
    receiveDispenseTestStock($this->actor, $this->medicine, 'inactive', 4, 10)->update(['is_active' => false]);
    $this->travel(2)->days();
    foreach ([$this->rx->patient->uhid, $this->rx->encounter->token_no] as $query) {
        $this->get('/pharmacy/queue?q='.$query)->assertInertia(fn (Page $p) => $p->component('hms/pharmacy/DispenseQueue')->has('prescriptions', 1)->where('prescriptions.0.status', 'none')->missing('prescriptions.0.mobile')->missing('prescriptions.0.address')->missing('prescriptions.0.name'));
    }
    $this->get($this->url)->assertInertia(fn (Page $p) => $p->component('hms/pharmacy/DispenseForm')->where('items.0.available', 14)->where('items.0.expired_on_hand', 10)->where('items.0.batches.0.batch_no', 'soon'));
    $response = $this->postJson($this->url.'/dispense', ['items' => [[...$this->line, 'quantity' => 6]]]);
    $slip = Dispensing::sole();
    $response->assertRedirect(route('pharmacy.dispensings.show', $slip));
    $this->get(route('pharmacy.dispensings.show', $slip))->assertInertia(fn (Page $p) => $p->component('hms/pharmacy/DispensingSlip')->where('dispensing.total_paise', 882)->has('lines', 2));
    expect($slip->items->pluck('medicine_batch_id')->all())->toBe([$soon->id, $late->id])
        ->and($slip->items->pluck('quantity')->all())->toBe([4, 2])
        ->and($slip->items->pluck('unit_price_paise')->all())->toBe([121, 199]);
    $this->get('/pharmacy/queue')->assertInertia(fn (Page $p) => $p->has('prescriptions', 0));
    $audit = AuditLog::where('action', 'pharmacy.dispensed')->sole();
    expect($audit->metadata)->toEqual(['prescription_id' => $this->rx->id, 'dispensing_id' => $slip->id, 'item_count' => 1, 'batch_line_count' => 2, 'unit_count' => 6]);
    expect($audit->toJson())->not->toContain($this->rx->patient->name, $this->rx->patient->uhid, $this->medicine->name);
    $this->artisan('audit:verify')->assertExitCode(0);
});

it('caps sequential partial handovers at the remaining quantity', function () {
    $batch = receiveDispenseTestStock($this->actor, $this->medicine, 'one', 15, 10);
    $give = fn ($quantity) => $this->postJson($this->url.'/dispense', ['items' => [[...$this->line, 'quantity' => $quantity]]]);
    $give(2)->assertRedirect();
    $this->get('/pharmacy/queue')->assertInertia(fn (Page $p) => $p->where('prescriptions.0.status', 'partial'));
    $give(5)->assertJsonValidationErrors('items.0.quantity');
    $give(4)->assertRedirect();
    $give(1)->assertJsonValidationErrors('items.0.quantity');
    expect(Dispensing::count())->toBe(2)->and($batch->refresh()->quantity_on_hand)->toBe(4);
});

it('rolls back earlier lines and the manual total when a later line has insufficient stock', function () {
    $batch = receiveDispenseTestStock($this->actor, $this->medicine, 'one', 15, 5);
    $this->item->update(['dose' => '5 ml']);
    $next = PrescriptionItem::factory()->create(['prescription_id' => $this->rx->id, 'medicine_id' => $this->medicine->id]);
    $this->postJson($this->url.'/dispense', ['items' => [[...$this->line, 'quantity' => 3, 'prescribed_quantity' => 4], ['prescription_item_id' => $next->id, 'quantity' => 3]]])->assertJsonValidationErrors('quantity');
    expect($batch->refresh()->quantity_on_hand)->toBe(5)->and(StockMovement::count())->toBe(1)->and(Dispensing::count())->toBe(0)->and(DispensingItem::count())->toBe(0)->and($this->item->refresh()->dispense_quantity)->toBeNull()->and(AuditLog::whereIn('action', ['pharmacy.dispensed', 'pharmacy.item.quantity_entered'])->count())->toBe(0);
});

it('requires a mapping and audited manual total while retaining the original line', function () {
    $this->item->update(['medicine_id' => null, 'dose' => '5 ml']);
    receiveDispenseTestStock($this->actor, $this->medicine, 'one', 15, 8);
    $give = fn ($total, $medicine = null) => $this->postJson($this->url.'/dispense', ['items' => [[...$this->line, 'quantity' => 3, 'prescribed_quantity' => $total, 'medicine_id' => $medicine]]]);
    $give(5)->assertJsonValidationErrors('items.0.quantity');
    $this->postJson('/pharmacy/prescription-items/'.$this->item->id.'/map', ['medicine_id' => $this->medicine->id])->assertRedirect();
    $give(5, $this->medicine->id + 1)->assertJsonValidationErrors('items.0.medicine_id');
    foreach ([null, 0, 1000] as $invalid) {
        $give($invalid)->assertJsonValidationErrors('items.0.prescribed_quantity');
    }
    $give(5, $this->medicine->id)->assertRedirect();
    $give(9)->assertJsonValidationErrors('items.0.quantity');
    expect($this->item->refresh()->medicine_name)->toBe('Paracetamol')->and($this->item->medicine_id)->toBeNull()->and($this->item->dispense_quantity)->toBe(5);
    foreach (['pharmacy.item.mapped', 'pharmacy.item.quantity_entered'] as $action) {
        expect(AuditLog::where('action', $action)->sole()->toJson())->not->toContain($this->medicine->name, $this->rx->patient->uhid, $this->rx->patient->name, 'Paracetamol');
    }
    $this->artisan('audit:verify')->assertExitCode(0);
});

it('refuses cancelled prescriptions', function () {
    $this->rx->update(['status' => 'cancelled']);
    $this->postJson($this->url.'/dispense', ['items' => [[...$this->line, 'quantity' => 1]]])->assertJsonValidationErrors('prescription');
    expect(Dispensing::count())->toBe(0);
});

it('hides another branch prescription and its lines', function () {
    $branch = Branch::create(['code' => 'BR2', 'name' => 'Other', 'is_active' => true]);
    $this->actingAs(User::factory()->withRoles('pharmacist')->inBranch($branch)->create());
    $this->get($this->url)->assertNotFound();
    $this->postJson($this->url.'/dispense', ['items' => [[...$this->line, 'quantity' => 1]]])->assertNotFound();
    $this->postJson('/pharmacy/prescription-items/'.$this->item->id.'/map', ['medicine_id' => $this->medicine->id])->assertNotFound();
});

it('denies dispensing access to other roles', function (string $role) {
    $this->actingAs(User::factory()->withRoles($role)->inBranch($this->rx->branch)->create());
    $this->get('/pharmacy/queue')->assertForbidden();
    $this->get($this->url)->assertForbidden();
    $this->postJson($this->url.'/dispense', ['items' => [[...$this->line, 'quantity' => 1]]])->assertForbidden();
})->with(['doctor', 'nurse', 'receptionist', 'lab_technician', 'billing', 'admin']);

it('lists unsigned active prescriptions in chronological order and waits for signing before handover', function () {
    $draft = Prescription::factory()->create();
    $line = PrescriptionItem::factory()->create(['prescription_id' => $draft->id, 'medicine_id' => $this->medicine->id]);
    $this->get('/pharmacy/queue')->assertInertia(fn (Page $page) => $page
        ->has('prescriptions', 2)
        ->where('prescriptions.0.id', $this->rx->id)
        ->where('prescriptions.1.id', $draft->id));
    $this->postJson("/pharmacy/prescriptions/{$draft->id}/dispense", [
        'items' => [['prescription_item_id' => $line->id, 'quantity' => 1]],
    ])->assertJsonValidationErrors('prescription');
    expect(Dispensing::count())->toBe(0);
});

it('hides the completed dispensing slip from another branch', function () {
    receiveDispenseTestStock($this->actor, $this->medicine, 'one', 15, 6);
    $this->postJson($this->url.'/dispense', ['items' => [[...$this->line, 'quantity' => 6]]])->assertRedirect();
    $slip = Dispensing::sole();
    $other = Branch::create(['code' => 'BR2', 'name' => 'Other', 'is_active' => true]);
    $this->actingAs(User::factory()->withRoles('pharmacist')->inBranch($other)->create());
    $this->get(route('pharmacy.dispensings.show', $slip))->assertNotFound();
});
