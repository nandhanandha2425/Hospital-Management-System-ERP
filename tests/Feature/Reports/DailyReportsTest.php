<?php

use App\Enums\EncounterSource;
use App\Enums\EncounterStatus;
use App\Enums\PaymentMethod;
use App\Enums\RefundStatus;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Encounter;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\User;
use App\Services\Inpatient\AdmissionService;
use App\Services\Reports\DailyReports;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Inpatient\InpatientFixtures;

uses(InpatientFixtures::class);

/** "Now" is 2026-12-15 10:00 IST. Synthetic data only. */
function istAt(string $day, string $time): CarbonImmutable
{
    return CarbonImmutable::parse("{$day} {$time}:00", 'Asia/Kolkata');
}

beforeEach(function () {
    config(['hms.timezone' => 'Asia/Kolkata']);
    $this->travelTo(istAt('2026-12-15', '10:00'));
    $this->setUpInpatient();
    $this->withoutVite();
    $this->admin = $this->staff('admin');
    $this->reception = $this->staff('receptionist');
    $this->nurse = $this->staff('nurse');
    $this->doctor = $this->staff('doctor');
});

function buildReport(string $from = '2026-12-13', string $to = '2026-12-15', ?int $branch = null): array
{
    return app(DailyReports::class)->build($from, $to, $branch);
}

/** @return array<string, array<string, mixed>> rows keyed by date */
function rowsByDate(array $section): array
{
    return collect($section['rows'])->keyBy('date')->all();
}

/* ------------------------------ OPD visits ------------------------------ */

it('counts OPD visits per day: appointments, walk-ins, completed, and cancelled apart', function () {
    $doctor = $this->doctor;
    $make = fn (string $day, EncounterSource $source, EncounterStatus $status, ?Branch $branch = null) => Encounter::factory()->create([
        'branch_id' => ($branch ?? $this->branch)->id, 'doctor_id' => ($branch ? $this->staff('doctor', $branch) : $doctor)->id,
        'token_date' => $day, 'source' => $source, 'status' => $status,
    ]);
    $make('2026-12-14', EncounterSource::WalkIn, EncounterStatus::Completed);
    $make('2026-12-14', EncounterSource::Appointment, EncounterStatus::Waiting);
    $make('2026-12-14', EncounterSource::WalkIn, EncounterStatus::Cancelled);
    $make('2026-12-15', EncounterSource::WalkIn, EncounterStatus::InConsult);
    $make('2026-12-10', EncounterSource::WalkIn, EncounterStatus::Completed); // outside the range
    $make('2026-12-14', EncounterSource::WalkIn, EncounterStatus::Completed, $this->otherBranch()); // another branch

    $this->actingAs($this->admin);
    $opd = buildReport()['opd'];

    expect(rowsByDate($opd)['2026-12-14'])->toMatchArray(['visits' => 2, 'appointments' => 1, 'walk_ins' => 1, 'completed' => 1, 'cancelled' => 1])
        ->and(rowsByDate($opd)['2026-12-15'])->toMatchArray(['visits' => 1, 'walk_ins' => 1, 'completed' => 0])
        ->and(rowsByDate($opd)['2026-12-13']['visits'])->toBe(0)
        ->and($opd['totals'])->toMatchArray(['visits' => 3, 'appointments' => 1, 'walk_ins' => 2, 'completed' => 1, 'cancelled' => 1]);
});

/* ------------------------ admissions, discharges, occupancy ------------------------ */

it('counts admissions, moves and discharges on the day they happened, and the beds occupied at each day end', function () {
    $service = app(AdmissionService::class);
    $a = $this->bed('G-01');
    $b = $this->bed('G-02');
    $this->bed('G-03');
    $this->bed('G-04', ['is_active' => false]); // out of service: not counted as a bed

    $this->travelTo(istAt('2026-12-13', '09:00'));
    $one = $service->admit($this->patient(), $a->id, $this->reception, null, 'Fever and breathlessness');
    $this->travelTo(istAt('2026-12-14', '11:00'));
    $service->transfer($one, $b->id, $this->nurse, 'Needs monitoring');
    $service->admit($this->patient(), $a->id, $this->reception, null, 'Chest pain');
    $this->travelTo(istAt('2026-12-15', '10:00'));
    $service->discharge($one, $this->doctor, 'Recovered well');

    $this->actingAs($this->admin);
    $r = buildReport();
    $adm = rowsByDate($r['admissions']);
    $occ = rowsByDate($r['occupancy']);

    expect($adm['2026-12-13'])->toMatchArray(['admitted' => 1, 'transferred' => 0, 'discharged' => 0])
        ->and($adm['2026-12-14'])->toMatchArray(['admitted' => 1, 'transferred' => 1, 'discharged' => 0])
        ->and($adm['2026-12-15'])->toMatchArray(['admitted' => 0, 'transferred' => 0, 'discharged' => 1])
        ->and($r['admissions']['totals'])->toMatchArray(['admitted' => 2, 'transferred' => 1, 'discharged' => 1])
        // End of day: 13th one patient, 14th two patients, 15th one (the first was discharged).
        ->and([$occ['2026-12-13']['occupied'], $occ['2026-12-14']['occupied'], $occ['2026-12-15']['occupied']])->toBe([1, 2, 1])
        ->and($r['occupancy']['beds_in_service'])->toBe(3)
        ->and($occ['2026-12-14']['percent'])->toBe(66.7)
        ->and($r['occupancy']['peak'])->toBe(2)
        ->and($r['occupancy']['occupied_now'])->toBe(1);
});

it('has no occupancy percentage when no beds are in service', function () {
    $this->actingAs($this->admin);

    expect(rowsByDate(buildReport()['occupancy'])['2026-12-15'])->toMatchArray(['occupied' => 0, 'beds' => 0, 'percent' => null]);
});

/* ------------------------------ payments and refunds ------------------------------ */

it('totals payments per method by the hospital-local day, and only approved refunds, on the day they were approved', function () {
    $invoice = fn (?Branch $b = null) => Invoice::factory()->create(['branch_id' => ($b ?? $this->branch)->id]);
    $pay = fn (CarbonImmutable $at, int $paise, PaymentMethod $m, ?Branch $b = null) => Payment::factory()->create([
        'branch_id' => ($b ?? $this->branch)->id, 'invoice_id' => $invoice($b)->id, 'amount_paise' => $paise, 'method' => $m, 'received_at' => $at->utc(),
    ]);

    // 23:30 IST on the 14th is 18:00 UTC on the 14th; 00:30 IST on the 15th is 19:00 UTC on the 14th.
    // By UTC date both would land on the 14th, by hospital day they split.
    $late = $pay(istAt('2026-12-14', '23:30'), 50000, PaymentMethod::Cash);
    $pay(istAt('2026-12-15', '00:30'), 20000, PaymentMethod::Upi);
    $pay(istAt('2026-12-15', '09:00'), 30000, PaymentMethod::Card);
    $pay(istAt('2026-12-15', '09:30'), 1000, PaymentMethod::Other);
    $pay(istAt('2026-12-10', '09:00'), 99999, PaymentMethod::Cash);               // outside the range
    $pay(istAt('2026-12-14', '09:00'), 77700, PaymentMethod::Cash, $this->otherBranch()); // another branch

    $refund = fn (RefundStatus $s, int $paise, ?CarbonImmutable $decided) => Refund::factory()->create([
        'branch_id' => $this->branch->id, 'payment_id' => $late->id, 'invoice_id' => $late->invoice_id, 'amount_paise' => $paise,
        'status' => $s, 'requested_at' => istAt('2026-12-14', '12:00')->utc(), 'decided_by' => $decided ? $this->admin->id : null, 'decided_at' => $decided?->utc(),
        'refund_method' => $s === RefundStatus::Approved ? 'cash' : null,
        'decision_note' => $s === RefundStatus::Rejected ? 'Synthetic rejection note' : null,
    ]);
    $refund(RefundStatus::Approved, 10000, istAt('2026-12-15', '09:45'));
    $refund(RefundStatus::Requested, 5000, null);
    $refund(RefundStatus::Rejected, 4000, istAt('2026-12-15', '09:50'));

    $this->actingAs($this->admin);
    $p = buildReport()['payments'];
    $rows = rowsByDate($p);

    expect($rows['2026-12-14'])->toMatchArray(['payments' => 1, 'received_paise' => 50000, 'cash_paise' => 50000, 'refunded_paise' => 0, 'net_paise' => 50000])
        ->and($rows['2026-12-15'])->toMatchArray([
            'payments' => 3, 'received_paise' => 51000, 'upi_paise' => 20000, 'card_paise' => 30000, 'other_paise' => 1000, 'cash_paise' => 0,
            'refunds' => 1, 'refunded_paise' => 10000, 'net_paise' => 41000,
        ])
        ->and($p['totals'])->toMatchArray(['payments' => 4, 'received_paise' => 101000, 'refunds' => 1, 'refunded_paise' => 10000, 'net_paise' => 91000])
        ->and($p['refunds_awaiting_approval'])->toBe(1);
});

/* --------------------------------- branch filter --------------------------------- */

it('narrows to one branch when asked and never shows a branch the user is not in', function () {
    $other = $this->otherBranch();
    foreach ([$this->branch, $other] as $b) {
        Encounter::factory()->create(['branch_id' => $b->id, 'doctor_id' => $this->staff('doctor', $b)->id, 'token_date' => '2026-12-15', 'source' => EncounterSource::WalkIn, 'status' => EncounterStatus::Waiting]);
    }
    $both = User::factory()->withRoles('admin')->inBranch($this->branch)->create();
    $both->branches()->attach($other->id);

    $this->actingAs($both->fresh());
    expect(buildReport()['opd']['totals']['visits'])->toBe(2)
        ->and(buildReport(branch: $this->branch->id)['opd']['totals']['visits'])->toBe(1)
        ->and(buildReport(branch: $other->id)['opd']['totals']['visits'])->toBe(1);

    // An admin of branch 1 only: even naming branch 2 at the service level returns nothing of it.
    $this->actingAs($this->admin);
    expect(buildReport()['opd']['totals']['visits'])->toBe(1)
        ->and(buildReport(branch: $other->id)['opd']['totals']['visits'])->toBe(0);
});

/* ------------------------------------ HTTP ------------------------------------ */

it('shows the reports page to the admin, and audits each view', function () {
    $this->actingAs($this->admin)->get(route('reports.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $p) => $p
            ->component('hms/reports/Reports')
            ->where('filters.from', '2026-12-09')->where('filters.to', '2026-12-15')->where('filters.branch_id', null)
            ->has('report.days', 7)
            ->has('branches', 1)
            ->where('branches.0.code', 'BR1'));

    foreach (['receptionist', 'doctor', 'nurse', 'lab_technician', 'pharmacist'] as $role) {
        $this->actingAs($this->staff($role))->get(route('reports.index'))->assertForbidden();
    }
    auth()->logout();
    $this->get(route('reports.index'))->assertRedirect(route('login'));

    $views = AuditLog::query()->where('action', 'reports.viewed')->get();
    expect($views)->toHaveCount(1)->and($views[0]->user_id)->toBe($this->admin->id);
});

it('applies the date and branch filters from the query and keeps patient details out of the page', function () {
    $patient = $this->patient(['name' => 'Zzyzx Syntheticname']);
    $bed = $this->bed();
    app(AdmissionService::class)->admit($patient, $bed->id, $this->reception, null, 'Fever and breathlessness');

    $this->actingAs($this->admin)
        ->get(route('reports.index', ['from' => '2026-12-14', 'to' => '2026-12-15', 'branch_id' => $this->branch->id]))
        ->assertOk()
        ->assertInertia(fn (Assert $p) => $p
            ->where('filters', ['from' => '2026-12-14', 'to' => '2026-12-15', 'branch_id' => $this->branch->id])
            ->where('report.days', ['2026-12-14', '2026-12-15'])
            ->where('report.admissions.totals.admitted', 1)
            ->where('report.occupancy.occupied_now', 1)
            ->where('filter_errors', []));

    $json = $this->actingAs($this->admin)->get(route('reports.index'))->getContent();
    expect($json)->not->toContain('Zzyzx')->not->toContain($patient->uhid);
});

it('rejects bad filters with a message and falls back to the default range', function (array $query, string $field) {
    $this->actingAs($this->admin)->get(route('reports.index', $query))
        ->assertOk()
        ->assertInertia(fn (Assert $p) => $p->has("filter_errors.{$field}")->where('filters.to', '2026-12-15')->where('filters.branch_id', null));
})->with([
    'future end date' => [['from' => '2026-12-15', 'to' => '2026-12-31'], 'to'],
    'end before start' => [['from' => '2026-12-15', 'to' => '2026-12-10'], 'to'],
    'not a date' => [['from' => 'yesterday'], 'from'],
    'a branch that is not the user\'s' => [['branch_id' => 9999], 'branch_id'],
]);

it('limits a long range to 31 days and says so', function () {
    $this->actingAs($this->admin)->get(route('reports.index', ['from' => '2026-01-01', 'to' => '2026-12-15']))
        ->assertOk()
        ->assertInertia(fn (Assert $p) => $p->has('report.days', 31)->where('filters.from', '2026-11-15')->has('filter_errors.to'));
});

it('gives billing the payments report only, and never sends the clinical counts to it', function () {
    $billing = $this->staff('billing');
    $invoice = Invoice::factory()->create(['branch_id' => $this->branch->id]);
    Payment::factory()->create(['branch_id' => $this->branch->id, 'invoice_id' => $invoice->id, 'amount_paise' => 25000, 'received_at' => now()]);
    Encounter::factory()->create(['branch_id' => $this->branch->id, 'doctor_id' => $this->doctor->id, 'token_date' => '2026-12-15']);

    $this->actingAs($billing)->get(route('reports.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $p) => $p
            ->component('hms/reports/Reports')
            ->has('report.payments')
            ->where('report.payments.totals.received_paise', 25000)
            ->missing('report.opd')->missing('report.admissions')->missing('report.occupancy'));

    // The same filters apply, and the branch is still limited to the user's own.
    $this->actingAs($billing)->get(route('reports.index', ['branch_id' => 9999]))
        ->assertInertia(fn (Assert $p) => $p->has('filter_errors.branch_id')->missing('report.opd'));

    // The admin gets everything.
    $this->actingAs($this->admin)->get(route('reports.index'))
        ->assertInertia(fn (Assert $p) => $p->has('report.opd')->has('report.admissions')->has('report.occupancy')->has('report.payments'));
});

it('computes only the requested sections', function () {
    $this->actingAs($this->admin);

    expect(array_keys(app(DailyReports::class)->build('2026-12-15', '2026-12-15', null, ['payments'])))->toBe(['days', 'payments']);
});
