<?php

namespace App\Services\Consultations;

use App\Models\Consultation;
use App\Models\User;
use App\Models\Vital;

/**
 * Props for `hms/doctor/Consultation` (docs/ui-contract.md section 4), plus
 * `abilities` (read-only for nurses) and `note.version` (autosave conflict token).
 */
class ConsultationPage
{
    public function __construct(private readonly PastVisits $pastVisits) {}

    /** @return array<string, mixed> */
    public function props(Consultation $consultation, User $viewer): array
    {
        $consultation->load(['encounter.patient', 'doctor', 'signer', 'addenda.author']);
        $encounter = $consultation->encounter;

        $vitals = Vital::query()
            ->with('recorder.roles')
            ->where('encounter_id', $encounter->id)
            ->whereNull('superseded_by_id')
            ->orderByDesc('recorded_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (Vital $vital) => ClinicalPresenter::vital($vital))
            ->all();

        $signed = $consultation->isSigned();
        $isOwner = (int) $consultation->doctor_id === (int) $viewer->id;

        return [
            'encounter' => [
                'id' => (string) $encounter->id,
                'token' => ClinicalPresenter::tokenLabel($encounter->token_no),
                'started_at' => ClinicalPresenter::iso($encounter->started_at ?? $encounter->checked_in_at),
            ],
            'patient' => [
                ...ClinicalPresenter::patientBrief($encounter->patient),
                // Allergies are not modelled yet: the page shows a non-blocking "not recorded" note.
                'allergies' => ['state' => 'not_assessed'],
            ],
            'doctor' => [
                'id' => (string) $consultation->doctor_id,
                'name' => $consultation->doctor->name,
                'department' => 'Outpatient',
            ],
            'vitals' => $vitals,
            'past_visits' => $this->pastVisits->forPatient($encounter->patient, $encounter->id),
            'note' => $this->note($consultation),
            'abilities' => [
                'edit' => ! $signed && $isOwner && $viewer->hasPermission('consultations.edit'),
                'sign' => ! $signed && $isOwner && $viewer->hasPermission('consultations.sign'),
                'add_addendum' => $signed && $viewer->hasPermission('consultations.edit')
                    && ($isOwner || $viewer->hasPermission('consultations.sign')),
            ],
            'endpoints' => [
                'save_draft' => route('consultations.draft', $consultation, false),
                'sign' => route('consultations.sign', $consultation, false),
                'add_addendum' => route('consultations.addenda.store', $consultation, false),
                'queue' => route($viewer->hasRole('doctor') ? 'opd.queue' : 'vitals.queue', absolute: false),
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function note(Consultation $consultation): array
    {
        $consultation->loadMissing(['signer', 'addenda.author']);
        $saved = $consultation->updated_at?->gt($consultation->created_at);

        return [
            'chief_complaint' => (string) $consultation->chief_complaint,
            'clinical_notes' => (string) $consultation->notes,
            'diagnosis' => (string) $consultation->diagnosis,
            'status' => $consultation->status->value,
            'draft_saved_at' => $saved ? ClinicalPresenter::iso($consultation->updated_at) : null,
            'signed_at' => ClinicalPresenter::iso($consultation->signed_at),
            'signed_by' => $consultation->signer?->name,
            'version' => ConsultationService::version($consultation),
            'addenda' => $consultation->addenda->map(fn ($addendum) => [
                'id' => (string) $addendum->id,
                'added_at' => ClinicalPresenter::iso($addendum->created_at),
                'added_by' => $addendum->author->name,
                'text' => $addendum->body,
            ])->values()->all(),
        ];
    }
}
