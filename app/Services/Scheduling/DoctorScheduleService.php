<?php

namespace App\Services\Scheduling;

use App\Models\DoctorSchedule;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Admin changes to a doctor's weekly windows. Overlap rule: two ACTIVE windows
 * of the same doctor on the same weekday may not share any time while their
 * validity periods overlap (NULL = open ended). Split sessions (09-13, 16-19)
 * are fine. A doctor works in one place at a time, so the check ignores branch.
 *
 * Existing appointments are never touched by schedule changes.
 */
class DoctorScheduleService
{
    /**
     * @param  array{weekday: int, start_time: string, end_time: string, slot_minutes: int, valid_from?: ?string, valid_to?: ?string, is_active?: bool}  $data  times are "HH:MM"
     *
     * @throws SchedulingException
     */
    public function create(User $actor, int $branchId, User $doctor, array $data): DoctorSchedule
    {
        $attributes = $this->attributes($data) + ['is_active' => true];

        return DB::transaction(function () use ($branchId, $doctor, $attributes) {
            if ($attributes['is_active']) {
                $this->assertNoOverlap($doctor->id, $attributes, null);
            }

            $schedule = DoctorSchedule::query()->create($attributes + [
                'branch_id' => $branchId,
                'doctor_id' => $doctor->id,
            ]);

            audit('doctor_schedule.created', $schedule, metadata: $this->summary($schedule));

            return $schedule;
        });
    }

    /**
     * @param  array{weekday: int, start_time: string, end_time: string, slot_minutes: int, valid_from?: ?string, valid_to?: ?string, is_active?: bool}  $data
     *
     * @throws SchedulingException
     */
    public function update(User $actor, DoctorSchedule $schedule, array $data): DoctorSchedule
    {
        $attributes = $this->attributes($data);

        return DB::transaction(function () use ($schedule, $attributes) {
            $schedule->fill($attributes);
            $changed = array_keys($schedule->getDirty());

            if ($schedule->is_active) {
                $this->assertNoOverlap($schedule->doctor_id, [
                    'weekday' => $schedule->weekday,
                    'start_time' => $schedule->start_time,
                    'end_time' => $schedule->end_time,
                    'valid_from' => $schedule->valid_from?->format('Y-m-d'),
                    'valid_to' => $schedule->valid_to?->format('Y-m-d'),
                ], $schedule->id);
            }

            if ($changed !== []) {
                $schedule->save();
                audit('doctor_schedule.updated', $schedule, metadata: ['fields' => $changed] + $this->summary($schedule));
            }

            return $schedule;
        });
    }

    public function deactivate(User $actor, DoctorSchedule $schedule): DoctorSchedule
    {
        return DB::transaction(function () use ($schedule) {
            if ($schedule->is_active) {
                $schedule->is_active = false;
                $schedule->save();
                audit('doctor_schedule.deactivated', $schedule, metadata: $this->summary($schedule));
            }

            return $schedule;
        });
    }

    /**
     * @param  array{weekday: int, start_time: string, end_time: string, valid_from?: ?string, valid_to?: ?string}  $candidate
     *
     * @throws SchedulingException
     */
    private function assertNoOverlap(int $doctorId, array $candidate, ?int $ignoreId): void
    {
        $from = $candidate['valid_from'] ?? null;
        $to = $candidate['valid_to'] ?? null;

        $overlaps = DoctorSchedule::acrossBranches()
            ->where('doctor_id', $doctorId)
            ->where('is_active', true)
            ->where('weekday', $candidate['weekday'])
            ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->where('start_time', '<', $this->seconds($candidate['end_time']))
            ->where('end_time', '>', $this->seconds($candidate['start_time']))
            ->when($from !== null, fn ($q) => $q->where(fn ($w) => $w->whereNull('valid_to')->orWhereDate('valid_to', '>=', $from)))
            ->when($to !== null, fn ($q) => $q->where(fn ($w) => $w->whereNull('valid_from')->orWhereDate('valid_from', '<=', $to)))
            ->exists();

        if ($overlaps) {
            throw new SchedulingException(
                'This window overlaps another active schedule of the same doctor on that weekday. Change or deactivate the other one first.',
                'start_time',
            );
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data): array
    {
        $attributes = [
            'weekday' => (int) $data['weekday'],
            'start_time' => $this->seconds($data['start_time']),
            'end_time' => $this->seconds($data['end_time']),
            'slot_minutes' => (int) $data['slot_minutes'],
            'valid_from' => $data['valid_from'] ?? null,
            'valid_to' => $data['valid_to'] ?? null,
        ];

        if (array_key_exists('is_active', $data)) {
            $attributes['is_active'] = (bool) $data['is_active'];
        }

        return $attributes;
    }

    /** "09:00" -> "09:00:00" */
    private function seconds(string $time): string
    {
        return strlen($time) === 5 ? $time.':00' : $time;
    }

    /** @return array<string, mixed> IDs, numbers and codes only */
    private function summary(DoctorSchedule $schedule): array
    {
        return [
            'doctor_id' => $schedule->doctor_id,
            'weekday' => $schedule->weekday,
            'start_time' => substr($schedule->start_time, 0, 5),
            'end_time' => substr($schedule->end_time, 0, 5),
            'slot_minutes' => $schedule->slot_minutes,
        ];
    }
}
