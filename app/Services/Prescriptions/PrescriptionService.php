<?php

namespace App\Services\Prescriptions;

use App\Enums\PrescriptionStatus;
use App\Models\Consultation;
use App\Models\Encounter;
use App\Models\Medicine;
use App\Models\Prescription;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PrescriptionService
{
    public function create(Encounter $encounter, User $user, array $data): Prescription
    {
        $this->authorize($user, $encounter, 'prescriptions.create');

        return DB::transaction(function () use ($encounter, $user, $data) {
            $consultation = Consultation::query()->where('encounter_id', $encounter->id)->lockForUpdate()->firstOrFail();
            $this->draft($consultation);
            if ($duplicate = $this->recentIdenticalDraft($encounter, $user, $data)) {
                return $duplicate;
            }
            $prescription = Prescription::query()->create([
                'branch_id' => $encounter->branch_id, 'encounter_id' => $encounter->id,
                'patient_id' => $encounter->patient_id, 'consultation_id' => $consultation->id,
                'doctor_id' => $user->id, 'status' => PrescriptionStatus::Active,
                'advice' => $data['advice'] ?? null,
            ]);
            $this->items($prescription, $data['items']);
            audit('prescription.created', $prescription, null, ['encounter_id' => $encounter->id, 'item_count' => count($data['items'])]);

            return $prescription->load('items');
        });
    }

    public function update(Prescription $prescription, User $user, array $data): Prescription
    {
        $this->authorize($user, $prescription->encounter, 'prescriptions.edit');

        return DB::transaction(function () use ($prescription, $data) {
            $consultation = Consultation::query()->whereKey($prescription->consultation_id)->lockForUpdate()->firstOrFail();
            $this->draft($consultation);
            $locked = Prescription::query()->whereKey($prescription->id)->lockForUpdate()->firstOrFail();
            $this->active($locked);
            if ($locked->isSigned()) {
                throw ValidationException::withMessages(['prescription' => 'A signed prescription cannot be changed. Cancel it and write a new one.']);
            }
            $locked->update(['advice' => $data['advice'] ?? null]);
            $locked->items()->delete();
            $this->items($locked, $data['items']);
            audit('prescription.updated', $locked, null, ['encounter_id' => $locked->encounter_id, 'item_count' => count($data['items'])]);

            return $locked->load('items');
        });
    }

    public function cancel(Prescription $prescription, User $user, string $reason): Prescription
    {
        $this->authorize($user, $prescription->encounter, 'prescriptions.cancel');
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 255) {
            throw ValidationException::withMessages(['reason' => 'Enter a reason of at most 255 characters.']);
        }

        return DB::transaction(function () use ($prescription, $user, $reason) {
            $locked = Prescription::query()->whereKey($prescription->id)->lockForUpdate()->firstOrFail();
            $this->active($locked);
            $locked->update(['status' => PrescriptionStatus::Cancelled, 'cancelled_at' => now(), 'cancelled_by' => $user->id, 'cancel_reason' => $reason]);
            audit('prescription.cancelled', $locked, $reason, ['encounter_id' => $locked->encounter_id]);

            return $locked;
        });
    }

    /**
     * Sign a prescription so the pharmacy can dispense it. Own doctor only. Allowed while the
     * consultation note is still a draft (the doctor does not have to sign the note first).
     * Signing twice is harmless (nothing changes).
     */
    public function sign(Prescription $prescription, User $user): Prescription
    {
        $this->authorize($user, $prescription->encounter, 'prescriptions.edit');

        return DB::transaction(function () use ($prescription, $user) {
            $locked = Prescription::query()->whereKey($prescription->id)->lockForUpdate()->firstOrFail();
            $this->active($locked);
            if (! $locked->isSigned()) {
                $locked->update(['signed_at' => now(), 'signed_by' => $user->id]);
                audit('prescription.signed', $locked, null, ['encounter_id' => $locked->encounter_id]);
            }

            return $locked->refresh();
        });
    }

    /** Signing the consultation note signs the doctor's remaining unsigned prescriptions in the same step. */
    public function signAllForConsultation(Consultation $consultation, User $user): int
    {
        $count = 0;
        Prescription::query()->where('consultation_id', $consultation->id)
            ->where('status', PrescriptionStatus::Active->value)->whereNull('signed_at')->lockForUpdate()->get()
            ->each(function (Prescription $prescription) use ($user, &$count) {
                $prescription->update(['signed_at' => now(), 'signed_by' => $user->id]);
                audit('prescription.signed', $prescription, null, ['encounter_id' => $prescription->encounter_id, 'with_consultation' => true]);
                $count++;
            });

        return $count;
    }

    /** A repeated click: same doctor, same encounter, same lines, still unsigned and created moments ago. */
    private function recentIdenticalDraft(Encounter $encounter, User $user, array $data): ?Prescription
    {
        $signature = fn (iterable $items) => collect($items)->map(fn ($i) => implode('|', [
            ! empty($i['medicine_id']) ? 'id:'.$i['medicine_id'] : mb_strtolower(trim((string) ($i['medicine_name'] ?? ''))), trim((string) ($i['dose'] ?? '')),
            trim((string) ($i['frequency'] ?? '')), (int) ($i['duration_days'] ?? 0),
        ]))->sort()->values()->all();
        $wanted = $signature($data['items']);

        return Prescription::query()->with('items')->where('encounter_id', $encounter->id)->where('doctor_id', $user->id)
            ->where('status', PrescriptionStatus::Active->value)->whereNull('signed_at')
            ->where('created_at', '>=', now()->subSeconds(30))->get()
            ->first(fn (Prescription $p) => $signature($p->items->toArray()) === $wanted);
    }

    private function authorize(User $user, Encounter $encounter, string $permission): void
    {
        if (! $user->hasPermission($permission) || (int) $encounter->doctor_id !== (int) $user->id || ! $user->belongsToBranch($encounter->branch_id)) {
            throw new AuthorizationException;
        }
    }

    private function draft(Consultation $consultation): void
    {
        if ($consultation->isSigned()) {
            throw ValidationException::withMessages(['consultation' => 'The consultation is signed.']);
        }
    }

    private function active(Prescription $prescription): void
    {
        if ($prescription->status !== PrescriptionStatus::Active) {
            throw ValidationException::withMessages(['prescription' => 'The prescription is cancelled.']);
        }
    }

    private function items(Prescription $prescription, array $items): void
    {
        foreach ($items as $position => $item) {
            if (! empty($item['medicine_id'])) {
                $medicine = Medicine::query()->where('branch_id', $prescription->branch_id)->where('is_active', true)->findOrFail($item['medicine_id']);
                $item['medicine_name'] = $medicine->name;
                $item['strength'] = $medicine->strength;
                $item['form'] = $medicine->form;
            }
            $prescription->items()->create([...$item, 'branch_id' => $prescription->branch_id, 'position' => $position]);
        }
    }
}
