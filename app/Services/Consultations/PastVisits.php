<?php

namespace App\Services\Consultations;

use App\Enums\ConsultationStatus;
use App\Models\Consultation;
use App\Models\Encounter;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * Read-only past visits for a patient: signed consultations only, same
 * branch, most recent 10, summarised as date + doctor + diagnosis.
 *
 * Break-glass: a doctor who has never treated the patient may still look,
 * but must give a reason (min 10 characters). That access is audited as
 * `patient.chart_opened_break_glass` with the reason. Nurses (view only)
 * are not treated as break-glass; their access is audited as a normal
 * chart open.
 */
class PastVisits
{
    public const LIMIT = 10;

    public const MIN_REASON_LENGTH = 10;

    /**
     * Look up and audit the access.
     *
     * @return list<array{encounter_id: string, visited_on: string, doctor_name: string, chief_complaint: string, diagnosis: string}>
     */
    public function lookup(Patient $patient, User $viewer, ?string $reason = null): array
    {
        if (! $viewer->hasPermission('consultations.view') || ! $viewer->belongsToBranch($patient->branch_id)) {
            throw new AuthorizationException;
        }

        $reason = trim((string) $reason);

        if ($this->isBreakGlass($patient, $viewer)) {
            if (mb_strlen($reason) < self::MIN_REASON_LENGTH) {
                throw ValidationException::withMessages([
                    'reason' => 'Give a reason of at least '.self::MIN_REASON_LENGTH.' characters to open a chart you have not treated.',
                ]);
            }

            audit('patient.chart_opened_break_glass', $patient, $reason, ['via' => 'past_visits']);
        } else {
            audit('patient.chart_opened', $patient, $reason === '' ? null : $reason, ['via' => 'past_visits']);
        }

        return $this->forPatient($patient);
    }

    /**
     * The list itself, with no audit. Callers that already audited the chart
     * open (the consultation page) use this directly.
     *
     * @return list<array{encounter_id: string, visited_on: string, doctor_name: string, chief_complaint: string, diagnosis: string}>
     */
    public function forPatient(Patient $patient, ?int $excludeEncounterId = null): array
    {
        return Consultation::query()
            ->with(['encounter', 'doctor'])
            ->where('status', ConsultationStatus::Signed->value)
            ->where('branch_id', $patient->branch_id)
            ->whereHas('encounter', function ($query) use ($patient, $excludeEncounterId) {
                $query->where('patient_id', $patient->id);
                if ($excludeEncounterId !== null) {
                    $query->where('id', '!=', $excludeEncounterId);
                }
            })
            ->orderByDesc('signed_at')
            ->orderByDesc('id')
            ->limit(self::LIMIT)
            ->get()
            ->map(fn (Consultation $consultation) => [
                'encounter_id' => (string) $consultation->encounter_id,
                'visited_on' => $consultation->signed_at->toDateString(),
                'doctor_name' => $consultation->doctor->name,
                // Summary is date + diagnosis only; the complaint stays in the full note.
                'chief_complaint' => '',
                'diagnosis' => (string) $consultation->diagnosis,
            ])
            ->values()
            ->all();
    }

    /** A doctor (can start consultations) who has no encounter of their own with this patient. */
    public function isBreakGlass(Patient $patient, User $viewer): bool
    {
        if (! $viewer->hasPermission('consultations.create')) {
            return false;
        }

        return ! Encounter::query()
            ->where('patient_id', $patient->id)
            ->where('doctor_id', $viewer->id)
            ->exists();
    }
}
