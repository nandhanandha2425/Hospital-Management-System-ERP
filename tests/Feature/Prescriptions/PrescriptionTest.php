<?php

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Encounter;
use App\Models\Medicine;
use App\Models\User;
use App\Services\Consultations\ConsultationService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

require_once __DIR__.'/../Consultations/helpers.php';

beforeEach(function () {
    $this->w = clinicWorld();
    $this->pharmacist = User::factory()->withRoles('pharmacist')->inBranch($this->w['branch'])->create();
    $this->lab = User::factory()->withRoles('lab_technician')->inBranch($this->w['branch'])->create();
    $this->consultation = app(ConsultationService::class)->open($this->w['encounter'], $this->w['doctor']);
    $this->payload = ['advice' => 'Rest', 'items' => [['medicine_name' => 'Synthetic medicine', 'dose' => '1 tablet', 'frequency' => 'daily', 'duration_days' => 5, 'route' => 'oral']]];
    $this->url = '/encounters/'.$this->w['encounter']->id.'/prescriptions';
});

it('creates, edits, views, prints and audits prescriptions with catalogue snapshots', function () {
    $medicine = Medicine::factory()->create(['branch_id' => $this->w['branch']->id, 'name' => 'Synthetic catalogue', 'strength' => '10 mg', 'form' => 'tablet', 'is_active' => true]);
    $payload = $this->payload;
    $payload['items'][0]['medicine_id'] = $medicine->id;
    $this->actingAs($this->w['doctor']);
    $created = $this->postJson($this->url, $payload)->assertCreated()->json();
    expect($created['items'][0]['medicine_name'])->toBe('Synthetic catalogue');
    $id = $created['id'];
    $this->putJson("/prescriptions/$id", $this->payload)->assertOk()->assertJsonPath('items.0.medicine_name', 'Synthetic medicine');
    $this->getJson($this->url)->assertOk()->assertJsonCount(1, 'prescriptions');
    $this->get("/prescriptions/$id/print")->assertOk()->assertSee('Synthetic medicine');
    $this->getJson('/medicines/search?q=Synthetic')->assertOk()->assertJsonCount(1, 'medicines');
    expect(AuditLog::whereIn('action', ['prescription.created', 'prescription.updated', 'prescription.viewed'])->count())->toBe(4);
    $this->artisan('audit:verify')->assertExitCode(0);
    expect(AuditLog::where('action', 'like', 'prescription.%')->get()->toJson())->not->toContain($this->w['encounter']->patient->name);
});

it('refuses other doctors and disallowed roles while pharmacists only view', function () {
    $id = $this->actingAs($this->w['doctor'])->postJson($this->url, $this->payload)->assertCreated()->json('id');
    $this->actingAs($this->w['otherDoctor'])->postJson($this->url, $this->payload)->assertForbidden();
    $this->actingAs($this->w['otherDoctor'])->putJson("/prescriptions/$id", $this->payload)->assertForbidden();
    foreach ([$this->w['nurse'], $this->w['reception'], $this->lab] as $user) {
        $this->actingAs($user)->getJson($this->url)->assertForbidden();
        $this->get("/prescriptions/$id/print")->assertForbidden();
        $this->postJson($this->url, $this->payload)->assertForbidden();
    }
    $this->actingAs($this->pharmacist)->getJson($this->url)->assertOk();
    $this->get("/prescriptions/$id/print")->assertOk();
    $this->postJson($this->url, $this->payload)->assertForbidden();
    $this->putJson("/prescriptions/$id", $this->payload)->assertForbidden();
    $this->postJson("/prescriptions/$id/cancel", ['reason' => 'Correction'])->assertForbidden();
});

it('blocks create and edit after signing but permits cancellation with a reason', function () {
    $this->actingAs($this->w['doctor']);
    $id = $this->postJson($this->url, $this->payload)->assertCreated()->json('id');
    app(ConsultationService::class)->sign($this->consultation, $this->w['doctor'], ['diagnosis' => 'Synthetic diagnosis']);
    $this->postJson($this->url, $this->payload)->assertUnprocessable();
    $this->putJson("/prescriptions/$id", $this->payload)->assertUnprocessable();
    $this->postJson("/prescriptions/$id/cancel", [])->assertUnprocessable();
    $this->postJson("/prescriptions/$id/cancel", ['reason' => 'Correction'])->assertOk()->assertJsonPath('status', 'cancelled');
    expect(AuditLog::where('action', 'prescription.cancelled')->count())->toBe(1);
    $this->artisan('audit:verify')->assertExitCode(0);
});

it('validates lines and hides other branches', function () {
    $this->actingAs($this->w['doctor']);
    $this->postJson($this->url, ['items' => []])->assertUnprocessable();
    $payload = $this->payload;
    $payload['items'][0]['duration_days'] = 366;
    $this->postJson($this->url, $payload)->assertUnprocessable();
    Auth::forgetUser();
    $branch = Branch::create(['code' => 'BR2', 'name' => 'Other', 'is_active' => true]);
    $encounter = Encounter::factory()->create(['branch_id' => $branch->id]);
    $this->actingAs($this->w['doctor'])->getJson("/encounters/$encounter->id/prescriptions")->assertNotFound();
});

it('does not log patient names during prescription operations', function () {
    Log::spy();
    $name = $this->w['encounter']->patient->name;
    $this->actingAs($this->w['doctor'])->postJson($this->url, $this->payload)->assertCreated();
    Log::shouldNotHaveReceived('error', fn ($message) => str_contains((string) $message, $name));
    expect(AuditLog::where('action', 'prescription.created')->firstOrFail()->toJson())->not->toContain($name);
});
