<?php

namespace App\Services\Vitals;

use App\Enums\EncounterStatus;
use App\Models\Encounter;
use App\Models\User;
use App\Models\Vital;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Records and corrects vital signs.
 *
 * - Reception or a nurse may record (`vitals.create`); every row keeps who
 *   entered it and when, so the doctor can see it.
 * - The person who entered a reading may edit it in place for
 *   `hms.vitals_edit_window_minutes` (default 15) minutes. After that, or
 *   for anyone else, a correction INSERTS a new row and points the old
 *   row's `superseded_by_id` at it. Rows are never deleted.
 * - Only while the encounter is waiting or in consultation.
 * - Audit rows carry IDs and field NAMES only, never readings.
 */
class VitalsService
{
    public const DEFAULT_EDIT_WINDOW_MINUTES = 15;

    /** @var array<string, string> request field => column */
    private const COLUMNS = [
        'systolic' => 'bp_systolic',
        'diastolic' => 'bp_diastolic',
        'pulse' => 'pulse',
        'temperature_c' => 'temperature_c',
        'weight_kg' => 'weight_kg',
        'height_cm' => 'height_cm',
        'spo2' => 'spo2',
    ];

    /**
     * @param  array<string, mixed>  $data  systolic, diastolic, pulse, temperature_c, weight_kg, height_cm, spo2
     */
    public function record(Encounter $encounter, array $data, User $by): Vital
    {
        $clean = VitalsValidator::validate($data);
        $this->assertMayAct($by, 'vitals.create', $encounter->branch_id);

        return DB::transaction(function () use ($encounter, $clean, $by) {
            $locked = $this->lockOpenEncounter($encounter->getKey());

            $vital = Vital::query()->create([
                'branch_id' => $locked->branch_id,
                'encounter_id' => $locked->id,
                'patient_id' => $locked->patient_id,
                'recorded_by' => $by->id,
                'recorded_at' => now(),
                ...$this->columns($clean),
            ]);

            audit('vitals.recorded', $vital, null, [
                'encounter_id' => $locked->id,
                'fields' => $this->filledFields($clean),
            ]);

            return $vital;
        });
    }

    /**
     * Correct a reading set. `$data` is the complete new set (blank fields clear).
     * Returns the row that now holds the corrected values: the same row when
     * edited in place, otherwise the new row that supersedes it.
     *
     * @param  array<string, mixed>  $data
     */
    public function correct(Vital $vital, array $data, User $by): Vital
    {
        $clean = VitalsValidator::validate($data);
        $this->assertMayAct($by, 'vitals.edit', $vital->branch_id);

        return DB::transaction(function () use ($vital, $clean, $by) {
            $old = Vital::query()->whereKey($vital->getKey())->lockForUpdate()->firstOrFail();

            if ($old->superseded_by_id !== null) {
                throw VitalsNotEditable::alreadyCorrected();
            }

            $encounter = $this->lockOpenEncounter($old->encounter_id);
            $changed = $this->changedFields($old, $clean);

            if ($changed === []) {
                return $old;
            }

            if ($this->canEditInPlace($old, $by)) {
                $old->forceFill($this->columns($clean))->save();

                audit('vitals.corrected', $old, null, [
                    'encounter_id' => $encounter->id,
                    'fields' => $changed,
                    'mode' => 'edited_in_place',
                ]);

                return $old;
            }

            $new = Vital::query()->create([
                'branch_id' => $old->branch_id,
                'encounter_id' => $old->encounter_id,
                'patient_id' => $old->patient_id,
                'recorded_by' => $by->id,
                'recorded_at' => now(),
                ...$this->columns($clean),
            ]);
            $old->forceFill(['superseded_by_id' => $new->id])->save();

            audit('vitals.corrected', $new, null, [
                'encounter_id' => $encounter->id,
                'fields' => $changed,
                'mode' => 'superseded',
                'supersedes_vital_id' => $old->id,
            ]);

            return $new;
        });
    }

    /** True when `$by` entered this row and the edit window has not closed. */
    public function canEditInPlace(Vital $vital, User $by): bool
    {
        return $vital->superseded_by_id === null
            && (int) $vital->recorded_by === (int) $by->id
            && $this->editDeadline($vital)->isFuture();
    }

    public function editDeadline(Vital $vital): CarbonImmutable
    {
        $minutes = (int) config('hms.vitals_edit_window_minutes', self::DEFAULT_EDIT_WINDOW_MINUTES);

        return CarbonImmutable::instance($vital->recorded_at)->addMinutes($minutes);
    }

    private function assertMayAct(User $by, string $permission, int $branchId): void
    {
        if (! $by->hasPermission($permission) || ! $by->belongsToBranch($branchId)) {
            throw new AuthorizationException;
        }
    }

    private function lockOpenEncounter(int $encounterId): Encounter
    {
        $encounter = Encounter::query()->whereKey($encounterId)->lockForUpdate()->firstOrFail();

        if (! in_array($encounter->status, [EncounterStatus::Waiting, EncounterStatus::InConsult], true)) {
            throw VitalsNotEditable::encounterClosed();
        }

        return $encounter;
    }

    /**
     * @param  array<string, mixed>  $clean
     * @return array<string, mixed>
     */
    private function columns(array $clean): array
    {
        $columns = [];
        foreach (self::COLUMNS as $field => $column) {
            $columns[$column] = $clean[$field] ?? null;
        }

        return $columns;
    }

    /**
     * @param  array<string, mixed>  $clean
     * @return list<string>
     */
    private function filledFields(array $clean): array
    {
        return array_values(array_keys(array_filter($clean, fn ($value) => $value !== null)));
    }

    /**
     * Names of the fields whose value differs from the stored row.
     *
     * @param  array<string, mixed>  $clean
     * @return list<string>
     */
    private function changedFields(Vital $row, array $clean): array
    {
        $changed = [];
        foreach (self::COLUMNS as $field => $column) {
            $before = $row->getAttribute($column);
            $after = $clean[$field] ?? null;

            if (($before === null) !== ($after === null)
                || ($before !== null && abs((float) $before - (float) $after) > 0.00001)) {
                $changed[] = $field;
            }
        }

        return $changed;
    }
}
