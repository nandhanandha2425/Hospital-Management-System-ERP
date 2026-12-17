<?php

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Consultation;
use App\Models\LabOrderItem;
use App\Models\LabTest;
use App\Models\User;
use App\Services\Opd\OpdClock;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia as Assert;

function labStaff(string $role, ?Branch $branch = null): User
{
    return User::factory()->withRoles($role)->inBranch(...($branch ? [$branch] : []))->create();
}

it('places a snapshot order and tracks rejection, recollection, receipt and cancellation', function () {
    $consult = Consultation::factory()->create();
    $encounter = $consult->encounter;
    $doctor = $encounter->doctor;
    $tests = LabTest::factory()->count(2)->create();
    $url = route('lab.orders.store', $encounter);
    $logs = [];
    Event::listen(MessageLogged::class, function ($event) use (&$logs) {
        $logs[] = [$event->message, $event->context];
    });
    $this->actingAs($doctor)->postJson($url, ['test_ids' => $tests->modelKeys(), 'priority' => 'urgent', 'clinical_note' => 'Synthetic sensitive note'])->assertCreated();
    $first = LabOrderItem::firstOrFail();
    $name = $tests[0]->name;
    $tests[0]->update(['name' => 'Changed catalogue label']);
    $this->getJson($url)->assertOk()->assertJsonPath('orders.0.status', 'open')->assertJsonPath('orders.0.items.0.test_name', $name)->assertJsonPath('orders.0.items.0.specimen', $tests[0]->specimen)->assertJsonPath('orders.0.items.0.test_code', $tests[0]->code);
    $second = LabOrderItem::latest('id')->firstOrFail();
    $this->postJson(route('lab.items.cancel', $second), ['reason' => '  '])->assertUnprocessable();
    $this->postJson(route('lab.items.cancel', $second), ['reason' => 'Duplicate request'])->assertNoContent();
    expect($second->fresh()->status->value)->toBe('cancelled');
    $tech = labStaff('lab_technician');
    $this->actingAs(labStaff('nurse'))->postJson(route('lab.items.collect', $first))->assertNoContent();
    $old = $first->fresh()->accession_no;
    $this->postJson(route('lab.items.receive', $first))->assertForbidden();
    $this->actingAs($tech)->postJson(route('lab.items.reject', $first))->assertUnprocessable();
    $this->postJson(route('lab.items.reject', $first), ['reason' => 'Insufficient sample'])->assertNoContent();
    expect($first->fresh()->accession_no)->toBeNull()->and($first->fresh()->rejection_count)->toBe(1)
        ->and(AuditLog::where('action', 'lab.sample.rejected')->sole()->metadata['accession_no'])->toBe($old);
    $this->postJson(route('lab.items.collect', $first))->assertNoContent();
    expect($first->fresh()->accession_no)->not->toBe($old);
    $this->postJson(route('lab.items.receive', $first))->assertNoContent();
    expect($first->fresh()->status->value)->toBe('received');
    foreach (['lab.order.created', 'lab.order.viewed', 'lab.item.cancelled', 'lab.sample.collected', 'lab.sample.received', 'lab.sample.rejected'] as $action) {
        $this->assertDatabaseHas('audit_logs', ['action' => $action]);
    }
    expect(json_encode([AuditLog::pluck('metadata'), $logs]))->not->toContain($encounter->patient->name, 'Synthetic sensitive note');
    $this->artisan('audit:verify')->assertSuccessful();
});

it('refuses each action outside its permitted state', function (string $state) {
    $item = LabOrderItem::factory()->create(['status' => $state]);
    $doctor = labStaff('doctor');
    $tech = labStaff('lab_technician');
    foreach (['collect' => 'ordered', 'receive' => 'collected', 'reject' => 'collected', 'cancel' => 'ordered'] as $action => $required) {
        if ($required === $state) {
            continue;
        }
        $this->actingAs($action === 'cancel' ? $doctor : $tech)->postJson(route('lab.items.'.$action, $item), ['reason' => 'Sample issue'])->assertUnprocessable();
    }
    expect($item->fresh()->status->value)->toBe($state);
})->with(['ordered', 'collected', 'received', 'entered', 'approved', 'cancelled', 'rejected']);

it('restricts ordering to the treating doctor and an active draft', function () {
    $consult = Consultation::factory()->create();
    $payload = ['priority' => 'routine', 'test_ids' => [LabTest::factory()->create()->id]];
    $url = route('lab.orders.store', $consult->encounter);
    $this->actingAs(labStaff('doctor'))->postJson($url, $payload)->assertForbidden();
    $this->getJson($url)->assertForbidden();
    $this->actingAs($consult->encounter->doctor);
    $consult->update(['status' => 'signed']);
    $this->postJson($url, $payload)->assertUnprocessable();
    $this->assertDatabaseCount('lab_orders', 0);
});

it('validates selection, priority and catalogue scope atomically', function () {
    $consult = Consultation::factory()->create();
    $url = route('lab.orders.store', $consult->encounter);
    $active = LabTest::factory()->create();
    $inactive = LabTest::factory()->create(['is_active' => false]);
    $other = Branch::create(['name' => 'Other', 'code' => 'BR2', 'is_active' => true]);
    $foreign = LabTest::factory()->create(['branch_id' => $other->id]);
    $this->actingAs($consult->encounter->doctor);
    $this->getJson(route('lab.tests.search', $consult->encounter))->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $active->id);
    foreach ([[], [$active->id, $active->id], range(1, 31), [$active->id, $inactive->id]] as $ids) {
        $this->postJson($url, ['priority' => 'routine', 'test_ids' => $ids])->assertUnprocessable();
    }
    $this->postJson($url, ['priority' => 'stat', 'test_ids' => [$active->id]])->assertUnprocessable();
    $this->postJson($url, ['priority' => 'routine', 'test_ids' => [$foreign->id]])->assertNotFound();
    $this->assertDatabaseCount('lab_orders', 0);
});

it('denies unrelated roles all lab routes', function (string $role) {
    $item = LabOrderItem::factory()->create();
    $encounter = $item->order->encounter;
    $this->actingAs(labStaff($role));
    foreach (['lab.orders.for-encounter', 'lab.tests.search'] as $route) {
        $this->getJson(route($route, $encounter))->assertForbidden();
    }
    $this->postJson(route('lab.orders.store', $encounter))->assertForbidden();
    foreach (['collect', 'receive', 'reject', 'cancel'] as $action) {
        $this->postJson(route('lab.items.'.$action, $item))->assertForbidden();
    }
    foreach (['lab.worklist', 'dashboard.lab'] as $route) {
        $this->get(route($route))->assertForbidden();
    }
})->with(['admin', 'billing', 'pharmacist', 'receptionist']);

it('resets accession sequences at local midnight and by branch', function () {
    config(['hms.timezone' => 'Asia/Kolkata']);
    $other = Branch::create(['name' => 'Other', 'code' => 'BR2', 'is_active' => true]);
    $items = LabOrderItem::factory()->count(3)->create();
    $foreign = LabOrderItem::factory()->create(['branch_id' => $other->id]);
    $tech = labStaff('lab_technician');
    $this->travelTo(now('UTC')->setDate(2026, 12, 18)->setTime(18, 29));
    $this->actingAs($tech);
    foreach ([0, 1] as $i) {
        $this->postJson(route('lab.items.collect', $items[$i]))->assertNoContent();
        expect($items[$i]->fresh()->accession_no)->toBe(sprintf('LBR1-261218-%04d', $i + 1));
    }
    $this->postJson(route('lab.items.collect', $foreign))->assertNotFound();
    $this->getJson(route('lab.orders.for-encounter', $foreign->order()->withoutGlobalScopes()->firstOrFail()->encounter_id))->assertNotFound();
    $this->actingAs(labStaff('lab_technician', $other))->postJson(route('lab.items.collect', $foreign))->assertNoContent();
    expect($foreign->fresh()->accession_no)->toBe('LBR2-261218-0001');
    $this->travel(1)->minutes();
    $this->actingAs($tech)->postJson(route('lab.items.collect', $items[2]))->assertNoContent();
    expect($items[2]->fresh()->accession_no)->toBe('LBR1-261219-0001');
});

it('groups open work, limits technician demographics and counts only visible items', function () {
    $normal = LabOrderItem::factory()->create();
    $urgent = LabOrderItem::factory()->create();
    $urgent->order->update(['priority' => 'urgent']);
    foreach (['collected', 'received', 'entered', 'approved', 'cancelled'] as $state) {
        LabOrderItem::factory()->create(['status' => $state]);
    }
    $other = Branch::create(['name' => 'Other', 'code' => 'BR2', 'is_active' => true]);
    LabOrderItem::factory()->create(['branch_id' => $other->id]);
    $this->actingAs(labStaff('lab_technician'))->get(route('lab.worklist'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p
            ->component('hms/lab/Worklist', false)
            ->has('groups.ordered', 2)
            ->where('groups.ordered.0.id', $urgent->id)
            ->where('groups.ordered.1.uhid', $normal->order->patient->uhid)
            ->has('groups.ordered.0.age')
            ->has('groups.ordered.0.sex')
            ->missing('groups.ordered.0.mobile')
            ->missing('groups.ordered.0.name')
            ->missing('groups.collected.0.name')
            ->missing('groups.approved')
            ->missing('groups.cancelled')
            ->where('canReceive', true));
    $this->get(route('dashboard.lab'))
        ->assertInertia(fn (Assert $p) => $p
            ->where('stats.awaiting_collection', 2)
            ->where('stats.awaiting_receipt', 1)
            ->where('stats.awaiting_entry', 1)
            ->where('stats.awaiting_approval', 1)
            ->where('stats.urgent', 1));
    $this->actingAs(labStaff('nurse'))->get(route('lab.worklist'))
        ->assertInertia(fn (Assert $p) => $p
            ->where('canCollect', true)
            ->where('canReceive', false));
});

it('derives the order status from every ordered item', function (string $state, string $expected) {
    $item = LabOrderItem::factory()->create(['status' => 'cancelled']);
    $order = $item->order;
    LabOrderItem::factory()->create(['lab_order_id' => $order->id, 'status' => $state]);
    $this->actingAs($order->encounter->doctor)->getJson(route('lab.orders.for-encounter', $order->encounter))
        ->assertOk()->assertJsonPath('orders.0.status', $expected);
})->with([['cancelled', 'cancelled'], ['approved', 'completed'], ['received', 'open']]);

it('leaves an item ordered if the four-digit accession sequence is exhausted', function () {
    $item = LabOrderItem::factory()->create();
    DB::table('lab_accession_counters')->insert([
        'branch_id' => $item->branch_id, 'counter_date' => app(OpdClock::class)->today(), 'last_no' => 9999,
    ]);
    $this->actingAs(labStaff('lab_technician'))->postJson(route('lab.items.collect', $item))->assertUnprocessable();
    expect($item->fresh()->status->value)->toBe('ordered')->and($item->fresh()->accession_no)->toBeNull();
});
