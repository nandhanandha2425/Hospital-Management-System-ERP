<?php

namespace Database\Seeders;

use App\Enums\LabFlag;
use App\Enums\LabItemStatus;
use App\Enums\LabPriority;
use App\Enums\LabResultStatus;
use App\Enums\PrescriptionStatus;
use App\Models\Branch;
use App\Models\Consultation;
use App\Models\Encounter;
use App\Models\LabAccessionCounter;
use App\Models\LabOrder;
use App\Models\LabOrderItem;
use App\Models\LabResult;
use App\Models\LabTest;
use App\Models\Medicine;
use App\Models\Prescription;
use App\Models\PrescriptionItem;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\Support\DemoRoster;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * SYNTHETIC demo data for Phase 2: a few prescriptions and lab orders spread
 * over every sample/result status, on top of the Phase 1 demo OPD encounters.
 *
 * Refuses to run in production. Skips (with a message) when the Phase 1 demo
 * encounters or demo staff are missing, and does nothing when the Phase 2 demo
 * orders already exist. Uses models and factories only: none of the Phase 2
 * services are called, so audit rows are not written for these seeded rows.
 * Approved results are approved by `senior.lab@` and entered by `lab@`, never
 * by the same user.
 *
 * Run: php artisan db:seed --class=Phase2DemoSeeder
 */
class Phase2DemoSeeder extends Seeder
{
    public const MARKER = 'Synthetic demo';

    public const ENTERER_EMAIL = 'lab@example.test';

    public const APPROVER_EMAIL = 'senior.lab@example.test';

    /** @var array<string, int> */
    private array $counts = [];

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('Phase2DemoSeeder refuses to run when APP_ENV=production.');
        }

        $this->call([LabTestSeeder::class, MedicineSeeder::class]);

        $branch = Branch::query()->where('code', 'BR1')->firstOrFail();

        if (LabOrder::acrossBranches()->where('clinical_note', 'like', self::MARKER.'%')->exists()) {
            $this->command?->info('Phase 2 demo orders already exist; nothing to do.');

            return;
        }

        $enterer = User::query()->where('email', self::ENTERER_EMAIL)->first();
        $approver = User::query()->where('email', self::APPROVER_EMAIL)->first();
        $encounters = Encounter::acrossBranches()
            ->where('branch_id', $branch->id)
            ->whereHas('patient', fn ($q) => $q->withoutGlobalScopes()->whereBetween('mobile', [DemoRoster::MOBILE_MIN, DemoRoster::MOBILE_MAX]))
            ->whereDoesntHave('consultation')
            ->orderBy('id')
            ->limit(5)
            ->get();

        if ($enterer === null || $approver === null || $encounters->count() < 5) {
            $this->command?->warn('Phase 2 demo skipped: run DemoUsersSeeder and Phase1DemoSeeder first (needs demo lab staff and 5 demo encounters without a consultation).');

            return;
        }

        DB::transaction(function () use ($branch, $encounters, $enterer, $approver) {
            $this->seedPrescriptions($branch, $encounters->all());
            $this->seedLab($branch, $encounters->all(), $enterer, $approver);
        });

        $this->command?->info('Phase 2 demo data seeded: '.json_encode($this->counts));
    }

    /** @param list<Encounter> $encounters */
    private function seedPrescriptions(Branch $branch, array $encounters): void
    {
        // Encounter 0: draft consultation (prescription still editable). 1: signed. 2: signed, prescription cancelled.
        $plans = [
            0 => ['signed' => false, 'cancel' => false, 'medicines' => [['Paracetamol', '500 mg', 'tablet', '1 tablet', '1-1-1', 3, 'after food'], ['Cetirizine', '10 mg', 'tablet', '1 tablet', '0-0-1', 3, null]]],
            1 => ['signed' => true, 'cancel' => false, 'medicines' => [['Amoxicillin + Clavulanic acid', '625 mg', 'tablet', '1 tablet', '1-0-1', 5, 'after food'], ['Pantoprazole', '40 mg', 'tablet', '1 tablet', '1-0-0', 5, 'before food']]],
            2 => ['signed' => true, 'cancel' => true, 'medicines' => [['Metformin', '500 mg', 'tablet', '1 tablet', '1-0-1', 30, 'after food']]],
        ];

        $prescriptions = 0;

        foreach ($plans as $index => $plan) {
            $consultation = $this->consultation($branch, $encounters[$index], $plan['signed']);
            $prescription = Prescription::query()->create([
                'branch_id' => $branch->id,
                'encounter_id' => $consultation->encounter_id,
                'patient_id' => $encounters[$index]->patient_id,
                'consultation_id' => $consultation->id,
                'doctor_id' => $consultation->doctor_id,
                'status' => $plan['cancel'] ? PrescriptionStatus::Cancelled : PrescriptionStatus::Active,
                'advice' => self::MARKER.' advice: rest and fluids',
                'cancelled_at' => $plan['cancel'] ? now() : null,
                'cancelled_by' => $plan['cancel'] ? $consultation->doctor_id : null,
                'cancel_reason' => $plan['cancel'] ? 'Synthetic demo: entered by mistake' : null,
            ]);
            $prescriptions++;

            foreach ($plan['medicines'] as $position => [$name, $strength, $form, $dose, $frequency, $days, $instructions]) {
                $medicine = Medicine::acrossBranches()->where(['branch_id' => $branch->id, 'name' => $name, 'strength' => $strength, 'form' => $form])->first();

                PrescriptionItem::query()->create([
                    'branch_id' => $branch->id,
                    'prescription_id' => $prescription->id,
                    'medicine_id' => $medicine?->id,
                    'medicine_name' => $name,
                    'strength' => $strength,
                    'form' => $form,
                    'dose' => $dose,
                    'frequency' => $frequency,
                    'duration_days' => $days,
                    'route' => 'oral',
                    'instructions' => $instructions,
                    'position' => $position,
                ]);
            }
        }

        $this->counts['prescriptions'] = $prescriptions;
    }

    /**
     * Lab orders: one per status group, each on its own encounter.
     *
     * @param  list<Encounter>  $encounters
     */
    private function seedLab(Branch $branch, array $encounters, User $enterer, User $approver): void
    {
        $now = CarbonImmutable::now('UTC');

        // [encounter index, signed?, priority, items: [test code, state, value]]
        $orders = [
            [0, false, LabPriority::Routine, [['HB', 'ordered', null], ['TLC', 'ordered', null]]],
            [1, true, LabPriority::Routine, [['FBS', 'collected', null], ['CREAT', 'received', null]]],
            [2, true, LabPriority::Urgent, [['K', 'entered', '6.8'], ['NA', 'approved', '139'], ['HB', 'approved', '6.4']]],
            [3, false, LabPriority::Routine, [['SGPT', 'rejected_once', null], ['CRP', 'approved', '12']]],
            [4, true, LabPriority::Routine, [['MP-RAPID', 'approved', 'Negative'], ['URINE-ALB', 'received', null]]],
        ];

        $itemCount = 0;
        $resultCount = 0;

        foreach ($orders as [$index, $signed, $priority, $items]) {
            $encounter = $encounters[$index];
            $consultation = Consultation::acrossBranches()->where('encounter_id', $encounter->id)->first()
                ?? $this->consultation($branch, $encounter, $signed);

            $order = LabOrder::query()->create([
                'branch_id' => $branch->id,
                'encounter_id' => $encounter->id,
                'patient_id' => $encounter->patient_id,
                'consultation_id' => $consultation->id,
                'ordered_by' => $consultation->doctor_id,
                'priority' => $priority,
                'clinical_note' => self::MARKER.' order: fever work-up',
            ]);

            foreach ($items as [$code, $state, $value]) {
                $test = LabTest::acrossBranches()->where(['branch_id' => $branch->id, 'code' => $code])->firstOrFail();
                $past = in_array($state, ['collected', 'received', 'entered', 'approved'], true);
                $accession = $past ? $this->nextAccession($branch, $now) : null;
                $status = $state === 'rejected_once' ? LabItemStatus::Ordered : LabItemStatus::from($state);

                $item = LabOrderItem::query()->create([
                    'branch_id' => $branch->id,
                    'lab_order_id' => $order->id,
                    'lab_test_id' => $test->id,
                    'test_code' => $test->code,
                    'test_name' => $test->name,
                    'specimen' => $test->specimen,
                    'status' => $status,
                    'accession_no' => $accession,
                    'collected_at' => $past ? $now->subHours(3) : null,
                    'collected_by' => $past ? $enterer->id : null,
                    'received_at' => in_array($state, ['received', 'entered', 'approved'], true) ? $now->subHours(2) : null,
                    'received_by' => in_array($state, ['received', 'entered', 'approved'], true) ? $enterer->id : null,
                    'rejected_at' => $state === 'rejected_once' ? $now->subHour() : null,
                    'rejected_by' => $state === 'rejected_once' ? $enterer->id : null,
                    'rejection_reason' => $state === 'rejected_once' ? 'Synthetic demo: haemolysed sample' : null,
                    'rejection_count' => $state === 'rejected_once' ? 1 : 0,
                ]);
                $itemCount++;

                if ($value !== null) {
                    $this->makeResult($branch, $item, $test, $value, $state === 'approved', $enterer, $approver, $now);
                    $resultCount++;
                }
            }
        }

        $this->counts['lab_orders'] = count($orders);
        $this->counts['lab_order_items'] = $itemCount;
        $this->counts['lab_results'] = $resultCount;
    }

    private function makeResult(Branch $branch, LabOrderItem $item, LabTest $test, string $value, bool $approved, User $enterer, User $approver, CarbonImmutable $now): void
    {
        LabResult::query()->create([
            'branch_id' => $branch->id,
            'lab_order_item_id' => $item->id,
            'version' => 1,
            'status' => $approved ? LabResultStatus::Approved : LabResultStatus::Entered,
            'value' => $value,
            'unit' => $test->unit,
            'ref_range' => $test->is_numeric ? sprintf('%s - %s', (float) $test->ref_low, (float) $test->ref_high) : $test->ref_text,
            'flag' => $this->flag($test, $value),
            'comment' => null,
            'entered_by' => $enterer->id,
            'entered_at' => $now->subMinutes(90),
            'approved_by' => $approved ? $approver->id : null,
            'approved_at' => $approved ? $now->subMinutes(30) : null,
        ]);
    }

    private function flag(LabTest $test, string $value): LabFlag
    {
        if (! $test->is_numeric) {
            return strcasecmp($value, (string) $test->ref_text) === 0 ? LabFlag::Normal : LabFlag::Abnormal;
        }

        $v = (float) $value;

        return match (true) {
            $test->critical_low !== null && $v <= (float) $test->critical_low => LabFlag::CriticalLow,
            $test->critical_high !== null && $v >= (float) $test->critical_high => LabFlag::CriticalHigh,
            $v < (float) $test->ref_low => LabFlag::Low,
            $v > (float) $test->ref_high => LabFlag::High,
            default => LabFlag::Normal,
        };
    }

    private function nextAccession(Branch $branch, CarbonImmutable $now): string
    {
        $date = $now->toDateString();
        $counter = LabAccessionCounter::query()->where('branch_id', $branch->id)->whereDate('counter_date', $date)->first()
            ?? LabAccessionCounter::query()->create(['branch_id' => $branch->id, 'counter_date' => $date, 'last_no' => 0]);
        $number = max($counter->last_no, 0) + 1;
        $counter->update(['last_no' => $number]);

        return sprintf('L%s-%s-%04d', $branch->code, $now->format('ymd'), $number);
    }

    private function consultation(Branch $branch, Encounter $encounter, bool $signed): Consultation
    {
        $factory = Consultation::factory();

        return ($signed ? $factory->signed() : $factory)->create([
            'branch_id' => $branch->id,
            'encounter_id' => $encounter->id,
            'doctor_id' => $encounter->doctor_id,
        ]);
    }
}
