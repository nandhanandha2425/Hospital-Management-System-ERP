<?php

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Dispensing;
use App\Models\Medicine;
use App\Models\MedicineBatch;
use App\Models\Prescription;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Opd\OpdClock;
use App\Services\Pharmacy\RupeesToPaise;
use App\Services\Pharmacy\StockService;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(fn () => config()->set('inertia.testing.page_paths', [resource_path('js/pages')]));

function stockUser(array $roles, ?Branch $branch = null): User
{
    $branch ??= Branch::query()->firstOrCreate(['code' => 'BR1'], ['name' => 'Main Branch', 'is_active' => true]);

    return User::factory()->withRoles(...$roles)->inBranch($branch)->create();
}

function receivePayload(Medicine $medicine, array $overrides = []): array
{
    return [
        'medicine_id' => $medicine->id,
        'batch_no' => 'LOT-001',
        'expiry_date' => now()->addMonths(8)->toDateString(),
        'unit_price' => '12.50',
        'quantity' => 40,
        'supplier_name' => 'Synthetic Supplier',
        ...$overrides,
    ];
}

function headPharmacist(): User
{
    return stockUser(['pharmacist', 'head_pharmacist']);
}

/* ---- receive ---- */

it('receives a batch over HTTP, converts rupees to paise and writes ledger and audit rows', function () {
    $medicine = Medicine::factory()->create();
    $pharmacist = stockUser(['pharmacist']);

    $response = $this->actingAs($pharmacist)->post(route('pharmacy.stock.receive.store'), receivePayload($medicine));

    $batch = MedicineBatch::query()->sole();
    $response->assertRedirect(route('pharmacy.stock.batch', ['batch' => $batch->id, 'done' => 'received']));
    expect($batch->unit_price_paise)->toBe(1250)
        ->and($batch->quantity_on_hand)->toBe(40)
        ->and($batch->received_by)->toBe($pharmacist->id)
        ->and(StockMovement::query()->sole()->type->value)->toBe('receipt');
    $this->assertDatabaseHas('audit_logs', ['action' => 'pharmacy.stock.received', 'user_id' => $pharmacist->id]);
    $this->artisan('audit:verify')->assertSuccessful();
});

it('converts rupees to paise without floats and rejects every ambiguous form', function () {
    expect(RupeesToPaise::convert('0.5'))->toBe(50)
        ->and(RupeesToPaise::convert('0.05'))->toBe(5)
        ->and(RupeesToPaise::convert('12'))->toBe(1200)
        ->and(RupeesToPaise::convert('12.5'))->toBe(1250)
        ->and(RupeesToPaise::convert('0.29'))->toBe(29)
        ->and(RupeesToPaise::convert('19.99'))->toBe(1999)
        ->and(RupeesToPaise::convert('9999999.99'))->toBe(999999999);

    foreach (['10.005', '1e3', '1E3', '-5', '+5', '', ' 5', '5 ', '1,000', '.5', '5.', '0x10', 'abc', '12345678', '1.234'] as $bad) {
        expect(RupeesToPaise::isValid($bad))->toBeFalse("'{$bad}' must be rejected");
    }
    expect(RupeesToPaise::isValid(0.5))->toBeFalse();
});

it('rejects bad prices over HTTP and stores nothing', function (mixed $price) {
    $medicine = Medicine::factory()->create();

    $this->actingAs(stockUser(['pharmacist']))->postJson(route('pharmacy.stock.receive.store'), receivePayload($medicine, ['unit_price' => $price]))
        ->assertUnprocessable()->assertJsonValidationErrors('unit_price');

    expect(MedicineBatch::query()->count())->toBe(0)->and(StockMovement::query()->count())->toBe(0);
})->with(['three decimals' => ['10.005'], 'exponent' => ['1e3'], 'negative' => ['-1'], 'zero' => ['0'], 'zero decimals' => ['0.00'], 'float type' => [0.5], 'blank' => ['']]);

it('accepts a price of half a rupee', function () {
    $medicine = Medicine::factory()->create();

    $this->actingAs(stockUser(['pharmacist']))->post(route('pharmacy.stock.receive.store'), receivePayload($medicine, ['unit_price' => '0.5']))->assertRedirect();

    expect(MedicineBatch::query()->sole()->unit_price_paise)->toBe(50);
});

it('refuses an expired or same-day expiry, a bad date format, a duplicate batch and a bad quantity', function () {
    $medicine = Medicine::factory()->create();
    $pharmacist = stockUser(['pharmacist']);
    $url = route('pharmacy.stock.receive.store');

    $this->actingAs($pharmacist)->postJson($url, receivePayload($medicine, ['expiry_date' => now()->subDay()->toDateString()]))->assertJsonValidationErrors('expiry_date');
    $this->postJson($url, receivePayload($medicine, ['expiry_date' => app(OpdClock::class)->today()]))->assertJsonValidationErrors('expiry_date');
    $this->postJson($url, receivePayload($medicine, ['expiry_date' => '31/12/2030']))->assertJsonValidationErrors('expiry_date');
    $this->postJson($url, receivePayload($medicine, ['quantity' => 0]))->assertJsonValidationErrors('quantity');
    $this->postJson($url, receivePayload($medicine, ['quantity' => '1e3']))->assertJsonValidationErrors('quantity');
    $this->postJson($url, receivePayload($medicine, ['quantity' => -5]))->assertJsonValidationErrors('quantity');
    expect(MedicineBatch::query()->count())->toBe(0);

    $this->postJson($url, receivePayload($medicine))->assertRedirect();
    $this->postJson($url, receivePayload($medicine))->assertUnprocessable()->assertJsonValidationErrors('batch_no');
    expect(MedicineBatch::query()->count())->toBe(1);
});

it('returns 404 for a medicine of another branch and never lists it in the search', function () {
    $other = Branch::query()->create(['name' => 'Other Branch', 'code' => 'BR2']);
    $foreign = Medicine::factory()->create(['branch_id' => $other->id, 'name' => 'Foreignol 500 mg']);
    Medicine::factory()->create(['name' => 'Localcillin 250 mg']);

    $pharmacist = stockUser(['pharmacist']);
    $this->actingAs($pharmacist)->postJson(route('pharmacy.stock.receive.store'), receivePayload($foreign))->assertNotFound();
    expect(MedicineBatch::query()->count())->toBe(0);

    $names = $this->getJson(route('pharmacy.stock.medicines', ['q' => 'ol']))->assertOk()->json('*.name');
    expect($names)->toContain('Localcillin 250 mg')->not->toContain('Foreignol 500 mg');
});

it('does not receive for an inactive medicine', function () {
    $medicine = Medicine::factory()->create(['is_active' => false]);

    $this->actingAs(stockUser(['pharmacist']))->postJson(route('pharmacy.stock.receive.store'), receivePayload($medicine))->assertNotFound();
});

/* ---- adjust and write off ---- */

it('lets the head pharmacist adjust, with ledger and audit rows', function () {
    $batch = MedicineBatch::factory()->create(['quantity_on_hand' => 50, 'received_quantity' => 50]);
    $head = headPharmacist();

    $this->actingAs($head)->post(route('pharmacy.stock.adjust', $batch), ['delta' => -8, 'reason' => 'Damaged in storage'])
        ->assertRedirect(route('pharmacy.stock.batch', ['batch' => $batch->id, 'done' => 'adjusted']));
    $this->post(route('pharmacy.stock.adjust', $batch), ['delta' => 3, 'reason' => 'Count correction'])->assertRedirect();

    expect($batch->fresh()->quantity_on_hand)->toBe(45);
    $movements = StockMovement::query()->where('medicine_batch_id', $batch->id)->orderBy('id')->get();
    expect($movements->pluck('quantity')->all())->toBe([-8, 3])->and($movements->last()->balance_after)->toBe(45);
    expect(AuditLog::query()->where('action', 'pharmacy.stock.adjusted')->count())->toBe(2);
    $this->artisan('audit:verify')->assertSuccessful();
});

it('requires a reason and a non-zero whole-number change to adjust, and refuses negative stock', function () {
    $batch = MedicineBatch::factory()->create(['quantity_on_hand' => 5]);
    $url = route('pharmacy.stock.adjust', $batch);
    $this->actingAs(headPharmacist());

    $this->postJson($url, ['delta' => -1])->assertJsonValidationErrors('reason');
    $this->postJson($url, ['delta' => -1, 'reason' => '   '])->assertJsonValidationErrors('reason');
    $this->postJson($url, ['delta' => 0, 'reason' => 'No change at all'])->assertJsonValidationErrors('delta');
    $this->postJson($url, ['delta' => 1.5, 'reason' => 'Half a tablet'])->assertJsonValidationErrors('delta');
    $this->postJson($url, ['delta' => '1e1', 'reason' => 'Exponent form'])->assertJsonValidationErrors('delta');
    $this->postJson($url, ['delta' => -6, 'reason' => 'More than exists'])->assertJsonValidationErrors('quantity');

    expect($batch->fresh()->quantity_on_hand)->toBe(5)->and(StockMovement::query()->count())->toBe(0);
});

it('refuses to adjust a written-off batch', function () {
    $batch = MedicineBatch::factory()->create(['quantity_on_hand' => 5, 'is_active' => false]);

    $this->actingAs(headPharmacist())->postJson(route('pharmacy.stock.adjust', $batch), ['delta' => 10, 'reason' => 'Trying to revive'])->assertUnprocessable();
    expect($batch->fresh()->quantity_on_hand)->toBe(5);
});

it('writes off the whole batch with a reason, ledger row and audit row', function () {
    $batch = MedicineBatch::factory()->create(['quantity_on_hand' => 12, 'expiry_date' => now()->subDays(3)->toDateString()]);
    $head = headPharmacist();

    $this->actingAs($head)->postJson(route('pharmacy.stock.write-off', $batch), ['reason' => '  '])->assertJsonValidationErrors('reason');
    expect($batch->fresh()->quantity_on_hand)->toBe(12);

    $this->post(route('pharmacy.stock.write-off', $batch), ['reason' => 'Expired stock', 'return' => 'expiry'])
        ->assertRedirect(route('pharmacy.stock.expiry', ['done' => 'written_off']));

    $fresh = $batch->fresh();
    expect($fresh->quantity_on_hand)->toBe(0)->and($fresh->is_active)->toBeFalse();
    $movement = StockMovement::query()->sole();
    expect($movement->type->value)->toBe('write_off')->and($movement->quantity)->toBe(-12)->and($movement->reason)->toBe('Expired stock');
    $this->assertDatabaseHas('audit_logs', ['action' => 'pharmacy.stock.written_off', 'user_id' => $head->id]);
    $this->artisan('audit:verify')->assertSuccessful();

    // Nothing left to write off the second time.
    $this->postJson(route('pharmacy.stock.write-off', $batch), ['reason' => 'Again'])->assertUnprocessable();
    expect(StockMovement::query()->count())->toBe(1);
});

/* ---- who may do what ---- */

it('lets a plain pharmacist receive but not adjust or write off', function () {
    $batch = MedicineBatch::factory()->create(['quantity_on_hand' => 10]);
    $medicine = Medicine::factory()->create();
    $this->actingAs(stockUser(['pharmacist']));

    $this->postJson(route('pharmacy.stock.receive.store'), receivePayload($medicine))->assertRedirect();
    $this->postJson(route('pharmacy.stock.adjust', $batch), ['delta' => -1, 'reason' => 'Not allowed to do this'])->assertForbidden();
    $this->postJson(route('pharmacy.stock.write-off', $batch), ['reason' => 'Not allowed to do this'])->assertForbidden();

    expect($batch->fresh()->quantity_on_hand)->toBe(10)->and(StockMovement::query()->where('medicine_batch_id', $batch->id)->count())->toBe(0);
    $this->get(route('pharmacy.stock.batch', $batch))->assertInertia(fn (Assert $page) => $page->where('canAdjust', false));
});

it('denies stock actions to every other role', function (string $role) {
    $batch = MedicineBatch::factory()->create(['quantity_on_hand' => 10]);
    $medicine = Medicine::factory()->create();
    $user = stockUser([$role]);

    $this->actingAs($user);
    $this->postJson(route('pharmacy.stock.receive.store'), receivePayload($medicine))->assertForbidden();
    $this->postJson(route('pharmacy.stock.adjust', $batch), ['delta' => -1, 'reason' => 'Not allowed to do this'])->assertForbidden();
    $this->postJson(route('pharmacy.stock.write-off', $batch), ['reason' => 'Not allowed to do this'])->assertForbidden();
    $this->get(route('pharmacy.stock.receive'))->assertForbidden();
    $this->getJson(route('pharmacy.stock.medicines', ['q' => 'pa']))->assertForbidden();
    foreach (['pharmacy.stock.index', 'pharmacy.stock.expiry', 'dashboard.pharmacy'] as $name) {
        $this->get(route($name))->assertForbidden();
    }
    $this->get(route('pharmacy.stock.batch', $batch))->assertForbidden();

    expect($batch->fresh()->quantity_on_hand)->toBe(10)->and(MedicineBatch::query()->count())->toBe(1)->and(StockMovement::query()->count())->toBe(0);
})->with(['receptionist', 'nurse', 'doctor', 'lab_technician', 'billing', 'admin']);

it('sends guests to login', function () {
    $batch = MedicineBatch::factory()->create();

    $this->get(route('pharmacy.stock.index'))->assertRedirect('/login');
    $this->post(route('pharmacy.stock.adjust', $batch), [])->assertRedirect('/login');
});

it('hides another branch batch as 404 for every action', function () {
    $other = Branch::query()->create(['name' => 'Other Branch', 'code' => 'BR2']);
    $foreign = MedicineBatch::factory()->create(['branch_id' => $other->id, 'quantity_on_hand' => 10]);
    $this->actingAs(headPharmacist());

    $this->get(route('pharmacy.stock.batch', $foreign))->assertNotFound();
    $this->postJson(route('pharmacy.stock.adjust', $foreign), ['delta' => -1, 'reason' => 'Cross branch attempt'])->assertNotFound();
    $this->postJson(route('pharmacy.stock.write-off', $foreign), ['reason' => 'Cross branch attempt'])->assertNotFound();

    expect($foreign->fresh()->quantity_on_hand)->toBe(10);
    $this->get(route('pharmacy.stock.index'))->assertInertia(fn (Assert $page) => $page->has('medicines.data', 0));
});

/* ---- ledger, list and reports ---- */

it('keeps the ledger consistent with the on-hand quantity across receive, dispense, adjust and write off', function () {
    $medicine = Medicine::factory()->create();
    $head = headPharmacist();
    $this->actingAs($head)->post(route('pharmacy.stock.receive.store'), receivePayload($medicine, ['quantity' => 30]))->assertRedirect();
    $batch = MedicineBatch::query()->sole();

    app(StockService::class)->consume($head, $medicine, 7, 'dispensing', 1);
    $this->post(route('pharmacy.stock.adjust', $batch), ['delta' => -3, 'reason' => 'Broken strips'])->assertRedirect();
    $this->post(route('pharmacy.stock.adjust', $batch), ['delta' => 2, 'reason' => 'Found in another rack'])->assertRedirect();

    expect((int) StockMovement::query()->where('medicine_batch_id', $batch->id)->sum('quantity'))->toBe($batch->fresh()->quantity_on_hand)->toBe(22);

    $this->get(route('pharmacy.stock.batch', $batch))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('hms/pharmacy/BatchDetail')
        ->where('batch.quantity_on_hand', 22)
        ->where('batch.unit_price_paise', 1250)
        ->has('ledger.data', 4)
        ->where('ledger.data.0.balance_after', 22)
        ->where('ledger.data.3.type', 'receipt')
        ->where('canAdjust', true));

    $this->post(route('pharmacy.stock.write-off', $batch), ['reason' => 'Recalled by supplier'])->assertRedirect();
    expect((int) StockMovement::query()->where('medicine_batch_id', $batch->id)->sum('quantity'))->toBe(0)->and($batch->fresh()->quantity_on_hand)->toBe(0);
});

it('lists medicines with unexpired on-hand, low-stock flags and search', function () {
    $low = Medicine::factory()->create(['name' => 'Lowmycin 100 mg']);
    $ok = Medicine::factory()->create(['name' => 'Plentyfen 200 mg']);
    $expiredOnly = Medicine::factory()->create(['name' => 'Staleol 50 mg']);
    $never = Medicine::factory()->create(['name' => 'Neverstockin 10 mg']);
    $batch = fn (Medicine $m, array $attrs) => MedicineBatch::factory()->create(['medicine_id' => $m->id, 'branch_id' => $m->branch_id, ...$attrs]);
    $batch($low, ['quantity_on_hand' => 10]);
    $batch($low, ['quantity_on_hand' => 5, 'expiry_date' => now()->subMonth()->toDateString()]); // expired: not counted
    $batch($low, ['quantity_on_hand' => 7, 'is_active' => false]); // written off: not counted
    $batch($ok, ['quantity_on_hand' => 20]);
    $batch($ok, ['quantity_on_hand' => 200]);
    $batch($expiredOnly, ['quantity_on_hand' => 90, 'expiry_date' => now()->subDay()->toDateString()]);

    $this->actingAs(stockUser(['pharmacist']));
    $rows = fn (array $query = []) => collect($this->get(route('pharmacy.stock.index', $query))->assertOk()->viewData('page')['props']['medicines']['data'])->keyBy('name');

    $all = $rows();
    expect($all['Lowmycin 100 mg']['on_hand'])->toBe(10)->and($all['Lowmycin 100 mg']['low'])->toBeTrue()
        ->and($all['Plentyfen 200 mg']['on_hand'])->toBe(220)->and($all['Plentyfen 200 mg']['low'])->toBeFalse()
        ->and($all['Staleol 50 mg']['on_hand'])->toBe(0)->and($all['Staleol 50 mg']['low'])->toBeTrue()
        ->and($all['Neverstockin 10 mg']['stocked'])->toBeFalse()->and($all['Neverstockin 10 mg']['low'])->toBeFalse();

    expect($rows(['low' => 1])->keys()->all())->toBe(['Lowmycin 100 mg', 'Staleol 50 mg'])
        ->and($rows(['q' => 'plenty'])->keys()->all())->toBe(['Plentyfen 200 mg']);

    config()->set('hms.pharmacy.low_stock_threshold', 10);
    expect($rows()['Lowmycin 100 mg']['low'])->toBeFalse()->and($rows()['Lowmycin 100 mg']['on_hand'])->toBe(10);
});

it('buckets the expiry report and treats a batch expiring today as expired', function () {
    $today = app(OpdClock::class)->today();
    $at = fn (int $days) => CarbonImmutable::parse($today)->addDays($days)->toDateString();
    $make = fn (string $no, int $days, array $attrs = []) => MedicineBatch::factory()->create(['batch_no' => $no, 'expiry_date' => $at($days), 'quantity_on_hand' => 5, ...$attrs]);
    $make('EXPIRED-1', -10);
    $make('TODAY', 0);
    $make('IN-30', 30);
    $make('IN-31', 31);
    $make('IN-60', 60);
    $make('IN-61', 61);
    $make('IN-90', 90);
    $make('IN-91', 91);
    $make('EMPTY', -5, ['quantity_on_hand' => 0]);
    $make('SOON-OFF', 10, ['is_active' => false]);

    $this->actingAs(stockUser(['pharmacist']));
    $props = $this->get(route('pharmacy.stock.expiry'))->assertOk()->viewData('page')['props'];
    $nos = fn (string $key) => collect($props[$key])->pluck('batch_no')->sort()->values()->all();

    expect($nos('expired'))->toBe(['EXPIRED-1', 'TODAY'])
        ->and($nos('within30'))->toBe(['IN-30'])
        ->and($nos('within60'))->toBe(['IN-31', 'IN-60'])
        ->and($nos('within90'))->toBe(['IN-61', 'IN-90'])
        ->and($props['canWriteOff'])->toBeFalse();
});

it('audits views of stock pages without patient data', function () {
    $batch = MedicineBatch::factory()->create();
    $this->actingAs(stockUser(['pharmacist']));

    $this->get(route('pharmacy.stock.index'))->assertOk();
    $this->get(route('pharmacy.stock.expiry'))->assertOk();
    $this->get(route('pharmacy.stock.batch', $batch))->assertOk();

    expect(AuditLog::query()->where('action', 'pharmacy.stock.viewed')->count())->toBe(3);
    $this->artisan('audit:verify')->assertSuccessful();
});

/* ---- dashboard ---- */

it('shows the pharmacist dashboard counts and is the pharmacist home', function () {
    $today = app(OpdClock::class)->today();
    $at = fn (int $days) => CarbonImmutable::parse($today)->addDays($days)->toDateString();
    $lowMedicine = Medicine::factory()->create();
    MedicineBatch::factory()->create(['medicine_id' => $lowMedicine->id, 'branch_id' => $lowMedicine->branch_id, 'quantity_on_hand' => 3, 'expiry_date' => $at(20)]); // low + expiring 30
    $fine = Medicine::factory()->create();
    MedicineBatch::factory()->create(['medicine_id' => $fine->id, 'branch_id' => $fine->branch_id, 'quantity_on_hand' => 500, 'expiry_date' => $at(200)]);
    MedicineBatch::factory()->create(['quantity_on_hand' => 4, 'expiry_date' => $at(-2)]); // expired with stock (its medicine is low too)
    MedicineBatch::factory()->create(['quantity_on_hand' => 0, 'expiry_date' => $at(-2)]);   // expired, empty: not counted
    MedicineBatch::factory()->create(['quantity_on_hand' => 50, 'expiry_date' => $at(45)]);  // beyond 30 days

    $waiting = Prescription::factory()->create();
    Prescription::factory()->create(['status' => 'cancelled']);
    $done = Prescription::factory()->create();
    Dispensing::factory()->create(['prescription_id' => $done->id, 'patient_id' => $done->patient_id, 'encounter_id' => $done->encounter_id, 'branch_id' => $done->branch_id]);

    $pharmacist = stockUser(['pharmacist']);
    $this->post('/logout');
    $this->post('/login', ['email' => $pharmacist->email, 'password' => 'password'])->assertRedirect('/dashboards/pharmacy');

    $stats = $this->actingAs($pharmacist)->get(route('dashboard.pharmacy'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('dashboards/Pharmacy'))->viewData('page')['props']['stats'];

    expect($stats)->toBe(['low_stock' => 3, 'expiring_30' => 1, 'expired_with_stock' => 1, 'awaiting_dispense' => 1]);
    expect($waiting->exists)->toBeTrue();
});
