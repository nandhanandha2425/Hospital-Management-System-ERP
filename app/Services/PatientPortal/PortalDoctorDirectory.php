<?php

namespace App\Services\PatientPortal;

use App\Models\Branch;
use App\Models\Department;
use App\Models\DoctorSchedule;
use App\Models\User;
use App\Services\Scheduling\Slot;
use App\Services\Scheduling\SlotGenerator;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * The doctors a patient can book online, with each one's earliest free time.
 *
 * A doctor is bookable in a branch when they are active, have the doctor role,
 * belong to that (active) branch and have an active weekly schedule there:
 * exactly what Reception's booking screen needs. Availability comes from the
 * same SlotGenerator Reception uses.
 *
 * Only public directory facts leave this class: doctor name, specialty, branch
 * and free times. Never other patients' bookings.
 */
final class PortalDoctorDirectory
{
    public function __construct(private readonly SlotGenerator $slots) {}

    public static function searchDays(): int
    {
        return max(1, min(60, (int) config('hms.patient_portal.search_days', 14)));
    }

    /**
     * @return list<array{id: string, name: string, specialty: string, specialty_id: string|null, branch_id: string, branch: string, earliest: string|null, earliest_label: string|null}>
     */
    public function search(?string $name, ?int $specialtyId, ?int $branchId, ?CarbonInterface $now = null): array
    {
        $rows = [];
        foreach ($this->bookable($name, $specialtyId, $branchId) as [$doctor, $branch]) {
            $rows[] = $this->present($doctor, $branch, $this->slots->firstFree($doctor->id, $branch->id, self::searchDays(), $now), $now);
        }

        usort($rows, fn (array $a, array $b) => [$a['earliest'] === null, $a['earliest'] ?? '', $a['name']] <=> [$b['earliest'] === null, $b['earliest'] ?? '', $b['name']]);

        return $rows;
    }

    /**
     * One bookable doctor in one branch, or null.
     *
     * @return array{0: User, 1: Branch}|null
     */
    public function find(int $doctorId, int $branchId): ?array
    {
        foreach ($this->bookable(null, null, $branchId, $doctorId) as $pair) {
            return $pair;
        }

        return null;
    }

    /**
     * Free slots per day for the next search window, and the slots of one day.
     *
     * @return array{days: list<array{date: string, free: int, weekday: string, day: string}>, date: string|null, slots: list<array{start: string, end: string, label: string}>}
     */
    public function times(User $doctor, Branch $branch, ?string $date, ?CarbonInterface $now = null): array
    {
        $tz = SlotGenerator::timezone();
        $availability = $this->slots->availability($doctor->id, $branch->id, self::searchDays(), $now);
        $days = [];
        foreach ($availability as $day => $info) {
            $local = SlotGenerator::localDay($day);
            $days[] = [
                'date' => $day,
                'free' => $info['free'],
                'weekday' => self::dayWord($local, $now) ?? $local->format('D'),
                'day' => $local->format('j M'),
            ];
        }

        $chosen = $date !== null && isset($availability[$date]) ? $date : null;
        $chosen ??= collect($days)->firstWhere('free', '>', 0)['date'] ?? null;

        $slots = $chosen === null ? [] : $this->slots->forDoctorOnDate($doctor->id, $chosen, $branch->id, $now)
            ->filter(fn (Slot $slot) => $slot->isFree())
            ->map(fn (Slot $slot) => [
                'start' => $slot->start->setTimezone($tz)->toIso8601String(),
                'end' => $slot->end->setTimezone($tz)->toIso8601String(),
                'label' => $slot->start->setTimezone($tz)->format('g:i A'),
            ])
            ->values()
            ->all();

        return ['days' => $days, 'date' => $chosen, 'slots' => $slots];
    }

    /**
     * Specialties that have at least one bookable doctor, and the active branches.
     *
     * @return array{specialties: list<array{id: string, name: string}>, branches: list<array{id: string, name: string}>}
     */
    public function filters(): array
    {
        $departmentIds = collect($this->bookable(null, null, null))->map(fn (array $pair) => $pair[0]->department_id)->filter()->unique();

        return [
            'specialties' => Department::query()->whereIn('id', $departmentIds)->orderBy('name')->get(['id', 'name'])
                ->map(fn (Department $d) => ['id' => (string) $d->id, 'name' => $d->name])->values()->all(),
            'branches' => Branch::query()->active()->orderBy('name')->get(['id', 'name'])
                ->map(fn (Branch $b) => ['id' => (string) $b->id, 'name' => $b->name])->values()->all(),
        ];
    }

    /** @return array{id: string, name: string, specialty: string, specialty_id: string|null, branch_id: string, branch: string, earliest: string|null, earliest_label: string|null} */
    public function present(User $doctor, Branch $branch, ?Slot $earliest = null, ?CarbonInterface $now = null): array
    {
        $local = $earliest?->start->setTimezone(SlotGenerator::timezone());

        return [
            'id' => (string) $doctor->id,
            'name' => $doctor->name,
            'specialty' => (string) ($doctor->department?->name ?? 'General OPD'),
            'specialty_id' => $doctor->department_id === null ? null : (string) $doctor->department_id,
            'branch_id' => (string) $branch->id,
            'branch' => $branch->name,
            'earliest' => $local?->toIso8601String(),
            'earliest_label' => $local === null ? null : (self::dayWord($local, $now) ?? $local->format('D j M')).', '.$local->format('g:i A'),
        ];
    }

    /** "Today" or "Tomorrow" in hospital time, else null. */
    private static function dayWord(CarbonInterface $local, ?CarbonInterface $now): ?string
    {
        $today = SlotGenerator::localDay($now ?? now());
        $day = SlotGenerator::localDay($local);

        return match (true) {
            $day->equalTo($today) => 'Today',
            $day->equalTo($today->addDay()->startOfDay()) => 'Tomorrow',
            default => null,
        };
    }

    /**
     * @return Collection<int, array{0: User, 1: Branch}>
     */
    private function bookable(?string $name, ?int $specialtyId, ?int $branchId, ?int $doctorId = null): Collection
    {
        $branches = Branch::query()->active()->get(['id', 'name', 'code'])->keyBy('id');

        $pairs = DoctorSchedule::acrossBranches()
            ->where('is_active', true)
            ->whereIn('branch_id', $branches->keys())
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->when($doctorId !== null, fn ($q) => $q->where('doctor_id', $doctorId))
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', CarbonImmutable::now(SlotGenerator::timezone())->format('Y-m-d')))
            ->select(['doctor_id', 'branch_id'])
            ->distinct()
            ->get();

        $name = $name !== null ? trim($name) : '';
        $doctors = User::query()
            ->whereIn('id', $pairs->pluck('doctor_id')->unique()->values())
            ->where('is_active', true)
            ->whereHas('roles', fn ($q) => $q->where('roles.name', 'doctor'))
            ->when($specialtyId !== null, fn ($q) => $q->where('department_id', $specialtyId))
            ->when($name !== '', fn ($q) => $q->where('name', 'like', '%'.addcslashes($name, '\\%_').'%'))
            ->with(['department:id,name', 'branches:branches.id,branches.is_active'])
            ->get(['id', 'name', 'department_id', 'is_active'])
            ->keyBy('id');

        return $pairs
            ->map(function (DoctorSchedule $pair) use ($doctors, $branches) {
                $doctor = $doctors->get($pair->doctor_id);
                $branch = $branches->get($pair->branch_id);

                return $doctor !== null && $branch !== null && $doctor->belongsToBranch((int) $branch->id) ? [$doctor, $branch] : null;
            })
            ->filter()
            ->values();
    }
}
