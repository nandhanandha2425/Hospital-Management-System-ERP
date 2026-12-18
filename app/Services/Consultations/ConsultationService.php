<?php

namespace App\Services\Consultations;

use App\Enums\ConsultationStatus;
use App\Enums\EncounterStatus;
use App\Models\AuditLog;
use App\Models\Consultation;
use App\Models\ConsultationAddendum;
use App\Models\Encounter;
use App\Models\User;
use App\Services\Opd\EncounterStateMachine;
use App\Services\Prescriptions\PrescriptionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The consultation lifecycle: open -> draft (autosave) -> sign -> addenda.
 *
 * - Only the encounter's own doctor opens, edits and signs.
 * - Encounter status changes go through EncounterStateMachine only
 *   (callIn on open, complete on sign).
 * - A signed consultation is immutable; corrections are append-only addenda.
 * - Audit rows hold IDs and field NAMES only. Clinical text (complaint,
 *   notes, diagnosis, addendum body) is never logged or audited.
 *
 * Draft fields: `chief_complaint`, `clinical_notes` (stored encrypted in
 * `notes`) and `diagnosis`.
 */
class ConsultationService
{
    /** Autosave audit rows are limited to one per consultation per this many minutes. */
    private const DRAFT_AUDIT_MINUTES = 5;

    /** @var array<string, string> request field => column */
    private const FIELDS = [
        'chief_complaint' => 'chief_complaint',
        'clinical_notes' => 'notes',
        'diagnosis' => 'diagnosis',
    ];

    public function __construct(private readonly EncounterStateMachine $machine) {}

    /**
     * Start (or resume) the consultation for the doctor's own encounter. A
     * waiting patient is called in. Opening is a chart access and is audited.
     */
    public function open(Encounter $encounter, User $doctor, ?string $reason = null): Consultation
    {
        if (! $doctor->hasPermission('consultations.create')
            || (int) $encounter->doctor_id !== (int) $doctor->id
            || ! $doctor->belongsToBranch($encounter->branch_id)) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($encounter, $doctor, $reason) {
            $locked = Encounter::query()->whereKey($encounter->getKey())->lockForUpdate()->firstOrFail();
            $consultation = Consultation::query()->where('encounter_id', $locked->id)->first();

            if ($locked->status === EncounterStatus::Cancelled
                || ($locked->status === EncounterStatus::Completed && $consultation === null)) {
                throw ConsultationConflict::encounterClosed();
            }

            if ($locked->status === EncounterStatus::Waiting) {
                $locked = $this->machine->callIn($locked, $doctor);
            }

            if ($consultation === null) {
                $consultation = Consultation::query()->create([
                    'branch_id' => $locked->branch_id,
                    'encounter_id' => $locked->id,
                    'doctor_id' => $doctor->id,
                    'status' => ConsultationStatus::Draft,
                ]);
                audit('consultation.created', $consultation, null, ['encounter_id' => $locked->id]);
            }

            audit('patient.chart_opened', $locked->patient, $this->cleanReason($reason), [
                'encounter_id' => $locked->id,
                'consultation_id' => $consultation->id,
                'via' => 'open',
            ]);

            return $consultation;
        });
    }

    /**
     * Autosave. `$version` is the token the client last received (see
     * version()); when the stored draft has moved on, DraftConflict is thrown
     * and nothing is written.
     *
     * @param  array<string, mixed>  $data
     */
    public function saveDraft(Consultation $consultation, User $by, array $data, string $version): Consultation
    {
        $this->assertOwner($consultation, $by, 'consultations.edit');

        return DB::transaction(function () use ($consultation, $data, $version) {
            $locked = $this->lockDraft($consultation);
            $this->assertEncounterOpen($locked);

            if (! hash_equals(self::version($locked), $version)) {
                throw new DraftConflict($locked);
            }

            $changed = $this->apply($locked, $data);

            if ($changed !== []) {
                $locked->save();

                if (! $this->recentDraftAudit($locked)) {
                    audit('consultation.draft_saved', $locked, null, [
                        'encounter_id' => $locked->encounter_id,
                        'fields' => $changed,
                    ]);
                }
            }

            return $locked->refresh();
        });
    }

    /**
     * Sign: requires a diagnosis, locks the note and completes the encounter.
     * `$data` (the final field values) is applied in the same step.
     *
     * @param  array<string, mixed>  $data
     */
    public function sign(Consultation $consultation, User $by, array $data = [], ?string $version = null): Consultation
    {
        $this->assertOwner($consultation, $by, 'consultations.sign');

        return DB::transaction(function () use ($consultation, $by, $data, $version) {
            $locked = $this->lockDraft($consultation);

            if ($version !== null && ! hash_equals(self::version($locked), $version)) {
                throw new DraftConflict($locked);
            }

            $changed = $this->apply($locked, $data);

            if (trim((string) $locked->diagnosis) === '') {
                throw ValidationException::withMessages(['diagnosis' => 'Enter a diagnosis before signing.']);
            }

            $encounter = Encounter::query()->whereKey($locked->encounter_id)->lockForUpdate()->firstOrFail();
            if (! in_array($encounter->status, [EncounterStatus::Waiting, EncounterStatus::InConsult], true)) {
                throw ConsultationConflict::encounterClosed();
            }
            if ($encounter->status === EncounterStatus::Waiting) {
                $encounter = $this->machine->callIn($encounter, $by);
            }

            $locked->forceFill([
                'status' => ConsultationStatus::Signed,
                'signed_at' => now(),
                'signed_by' => $by->id,
            ])->save();

            $this->machine->complete($encounter, $by);
            app(PrescriptionService::class)->signAllForConsultation($locked, $by);

            audit('consultation.signed', $locked, null, [
                'encounter_id' => $locked->encounter_id,
                'fields' => $changed,
            ]);

            return $locked->refresh();
        });
    }

    /**
     * Append a dated correction to a signed consultation. Allowed for the
     * consultation's own doctor (`consultations.edit`) or any doctor holding
     * `consultations.sign`. Never changes existing rows.
     */
    public function addAddendum(Consultation $consultation, User $by, string $body): ConsultationAddendum
    {
        $isOwner = (int) $consultation->doctor_id === (int) $by->id;

        if (! $by->hasPermission('consultations.edit')
            || ! ($isOwner || $by->hasPermission('consultations.sign'))
            || ! $by->belongsToBranch($consultation->branch_id)) {
            throw new AuthorizationException;
        }

        $body = trim($body);
        if (mb_strlen($body) < 5) {
            throw ValidationException::withMessages(['text' => 'Enter at least 5 characters.']);
        }

        return DB::transaction(function () use ($consultation, $by, $body) {
            $locked = Consultation::query()->whereKey($consultation->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->isSigned()) {
                throw ConsultationConflict::notSigned();
            }

            $addendum = ConsultationAddendum::query()->create([
                'branch_id' => $locked->branch_id,
                'consultation_id' => $locked->id,
                'author_id' => $by->id,
                'body' => $body,
            ]);

            audit('consultation.addendum_added', $locked, null, [
                'encounter_id' => $locked->encounter_id,
                'addendum_id' => $addendum->id,
            ]);

            return $addendum;
        });
    }

    /**
     * Opaque token that changes whenever the draft is saved: the last-write
     * timestamp plus a short content fingerprint (so two saves in the same
     * second still conflict).
     */
    public static function version(Consultation $consultation): string
    {
        $fingerprint = substr(hash('sha256', implode("\x1f", [
            (string) $consultation->chief_complaint,
            (string) $consultation->notes,
            (string) $consultation->diagnosis,
        ])), 0, 8);

        return ($consultation->updated_at?->getTimestamp() ?? 0).'-'.$fingerprint;
    }

    private function assertOwner(Consultation $consultation, User $by, string $permission): void
    {
        if (! $by->hasPermission($permission)
            || (int) $consultation->doctor_id !== (int) $by->id
            || ! $by->belongsToBranch($consultation->branch_id)) {
            throw new AuthorizationException;
        }
    }

    private function lockDraft(Consultation $consultation): Consultation
    {
        $locked = Consultation::query()->whereKey($consultation->getKey())->lockForUpdate()->firstOrFail();

        if ($locked->isSigned()) {
            throw ConsultationConflict::signed();
        }

        return $locked;
    }

    private function assertEncounterOpen(Consultation $consultation): void
    {
        $status = Encounter::query()->findOrFail($consultation->encounter_id)->status;

        if (! in_array($status, [EncounterStatus::Waiting, EncounterStatus::InConsult], true)) {
            throw ConsultationConflict::encounterClosed();
        }
    }

    /**
     * Fill the given fields (absent keys are left alone). Returns the NAMES of fields that changed.
     *
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    private function apply(Consultation $consultation, array $data): array
    {
        $changed = [];

        foreach (self::FIELDS as $field => $column) {
            if (! array_key_exists($field, $data)) {
                continue;
            }

            $value = $data[$field] === null ? null : (string) $data[$field];

            if ($value !== $consultation->getAttribute($column)) {
                $consultation->setAttribute($column, $value);
                $changed[] = $column;
            }
        }

        return $changed;
    }

    private function recentDraftAudit(Consultation $consultation): bool
    {
        return AuditLog::query()
            ->where('action', 'consultation.draft_saved')
            ->where('entity_type', $consultation->getMorphClass())
            ->where('entity_id', (string) $consultation->getKey())
            ->where('occurred_at', '>=', now()->utc()->subMinutes(self::DRAFT_AUDIT_MINUTES)->format('Y-m-d H:i:s.u'))
            ->exists();
    }

    private function cleanReason(?string $reason): ?string
    {
        $reason = trim((string) $reason);

        return $reason === '' ? null : $reason;
    }
}
