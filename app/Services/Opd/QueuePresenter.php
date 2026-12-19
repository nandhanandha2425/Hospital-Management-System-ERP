<?php

namespace App\Services\Opd;

use App\Enums\AppointmentStatus;
use App\Enums\EncounterSource;
use App\Enums\EncounterStatus;
use App\Models\Appointment;
use App\Models\Encounter;
use App\Models\Patient;
use App\Models\User;
use App\Models\Vital;
use App\Services\Scheduling\AppointmentService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Shapes encounters and appointments into the props in
 * resources/js/types/hms.ts. Ids are strings; timestamps are ISO-8601 in the
 * hospital timezone. Nothing clinical is sent (chief_complaint is null).
 */
class QueuePresenter
{
    public function __construct(private readonly OpdClock $clock) {}

    /**
     * `department` is the doctor's saved specialty, or "OPD" when none is assigned yet.
     *
     * @return array{id: string, name: string, department: string, department_id: string|null}
     */
    public function doctor(User $doctor): array
    {
        return [
            'id' => (string) $doctor->getKey(),
            'name' => (string) $doctor->name,
            'department' => (string) ($doctor->department?->name ?? 'OPD'),
            'department_id' => $doctor->department_id === null ? null : (string) $doctor->department_id,
        ];
    }

    /** @return array{id: string, uhid: string, full_name: string, sex: string, age_label: string} */
    public function patient(Patient $patient): array
    {
        return [
            'id' => (string) $patient->getKey(),
            'uhid' => (string) $patient->uhid,
            'full_name' => (string) $patient->name,
            'sex' => $patient->gender->value,
            'age_label' => $this->ageLabel($patient),
        ];
    }

    public function ageLabel(Patient $patient): string
    {
        if ($patient->dob === null) {
            return $patient->age_years_approx === null ? '' : '~'.$patient->age_years_approx.' y';
        }

        $today = $this->clock->now()->startOfDay();
        $years = (int) $patient->dob->diffInYears($today);

        return $years >= 1 ? "{$years} y" : ((int) $patient->dob->diffInMonths($today)).' m';
    }

    /** "Aarav S.": enough for a waiting-room or tablet display. */
    public function displayName(Patient $patient): string
    {
        $parts = preg_split('/\s+/', trim((string) $patient->name)) ?: [];
        $first = array_shift($parts) ?? '';
        $last = array_pop($parts);

        return $last === null ? $first : $first.' '.mb_strtoupper(mb_substr($last, 0, 1)).'.';
    }

    public function waitingMinutes(Encounter $encounter, CarbonImmutable $now): int
    {
        $until = $encounter->status === EncounterStatus::Waiting ? $now : ($encounter->started_at ?? $now);

        return max(0, intdiv($until->getTimestamp() - $encounter->checked_in_at->getTimestamp(), 60));
    }

    /**
     * QueueEntry for the doctor queue and the desk.
     *
     * @return array<string, mixed>
     */
    public function entry(Encounter $encounter, CarbonImmutable $now, bool $withVitals = false): array
    {
        $patient = $encounter->patient;

        return [
            'encounter_id' => (string) $encounter->getKey(),
            'token' => TokenService::label($encounter->token_no),
            'token_no' => $encounter->token_no,
            'patient' => $patient ? $this->patient($patient) : null,
            'visit_type' => $encounter->appointment?->visit_type->value ?? 'new',
            'arrival_source' => $encounter->source === EncounterSource::Appointment ? 'appointment' : 'walk_in',
            'appointment_time' => $this->iso($encounter->appointment?->slot_start),
            'arrived_at' => $this->iso($encounter->checked_in_at),
            'waiting_minutes' => $this->waitingMinutes($encounter, $now),
            'status' => $encounter->status->value,
            'queue_priority' => $encounter->queue_priority,
            'chief_complaint' => null,
            'vitals' => $withVitals ? $this->latestVitals($encounter) : null,
        ];
    }

    /**
     * Minimal row for the polling JSON: no clinical text, no UHID, short name.
     *
     * @return array<string, mixed>
     */
    public function pollEntry(Encounter $encounter, CarbonImmutable $now, int $position): array
    {
        $patient = $encounter->patient;

        return [
            'encounter_id' => (string) $encounter->getKey(),
            'doctor_id' => (string) $encounter->doctor_id,
            'position' => $position,
            'token' => TokenService::label($encounter->token_no),
            'status' => $encounter->status->value,
            'display_name' => $patient ? $this->displayName($patient) : '',
            'age_sex' => $patient ? trim($this->ageLabel($patient).' '.strtoupper(substr($patient->gender->value, 0, 1))) : '',
            'waiting_minutes' => $this->waitingMinutes($encounter, $now),
        ];
    }

    /**
     * @param  Collection<int, Encounter>  $queue
     * @return array{in_consult: int, waiting: int, avg_wait_minutes: int|null}
     */
    public function summary(Collection $queue, CarbonImmutable $now): array
    {
        $waiting = $queue->filter(fn (Encounter $e) => $e->status === EncounterStatus::Waiting);
        $avg = $waiting->isEmpty() ? null : (int) round($waiting->avg(fn (Encounter $e) => $this->waitingMinutes($e, $now)));

        return [
            'in_consult' => $queue->count() - $waiting->count(),
            'waiting' => $waiting->count(),
            'avg_wait_minutes' => $avg,
        ];
    }

    /** @return array<string, mixed> */
    public function appointmentRow(Appointment $appointment, ?Encounter $encounter, CarbonImmutable $now): array
    {
        $status = match ($appointment->status) {
            AppointmentStatus::Booked => 'booked',
            AppointmentStatus::NoShow => 'no_show',
            default => 'checked_in',
        };

        return [
            'id' => (string) $appointment->getKey(),
            'slot_start' => $this->iso($appointment->slot_start),
            'patient' => $appointment->patient ? $this->patient($appointment->patient) : null,
            'visit_type' => $appointment->visit_type->value,
            'status' => $status,
            'is_overdue' => AppointmentService::isOverdue($appointment, $now),
            'check_in_opens_at' => $this->iso($appointment->slot_start->toImmutable()->subMinutes($this->clock->checkinEarlyMinutes())),
            'token' => $encounter ? TokenService::label($encounter->token_no) : null,
            'encounter_id' => $encounter ? (string) $encounter->getKey() : null,
            'booked_online' => $appointment->bookedOnline(),
        ];
    }

    /** @return array<string, mixed>|null */
    private function latestVitals(Encounter $encounter): ?array
    {
        /** @var Vital|null $v */
        $v = $encounter->relationLoaded('vitals')
            ? $encounter->vitals->whereNull('superseded_by_id')->sortByDesc('recorded_at')->first()
            : null;
        if ($v === null) {
            return null;
        }

        $recorder = $v->recorder;
        $role = $recorder ? (collect(['nurse', 'receptionist', 'doctor'])->first(fn ($r) => $recorder->hasRole($r)) ?? 'nurse') : 'nurse';

        return [
            'id' => (string) $v->getKey(),
            'recorded_at' => $this->iso($v->recorded_at),
            'entered_by' => ['name' => (string) ($recorder->name ?? ''), 'role' => $role],
            'systolic' => $v->bp_systolic,
            'diastolic' => $v->bp_diastolic,
            'pulse' => $v->pulse,
            'temperature_c' => $v->temperature_c === null ? null : (float) $v->temperature_c,
            'weight_kg' => $v->weight_kg === null ? null : (float) $v->weight_kg,
            'height_cm' => $v->height_cm === null ? null : (float) $v->height_cm,
            'spo2' => $v->spo2,
        ];
    }

    public function iso(?CarbonImmutable $at): ?string
    {
        return $at?->setTimezone($this->clock->timezone())->toIso8601String();
    }
}
