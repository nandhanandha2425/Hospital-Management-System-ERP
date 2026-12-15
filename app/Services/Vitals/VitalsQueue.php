<?php

namespace App\Services\Vitals;

use App\Enums\EncounterStatus;
use App\Models\Encounter;
use App\Models\User;
use App\Models\Vital;
use App\Services\Consultations\ClinicalPresenter;
use App\Services\Opd\OpdClock;

/**
 * The nurse's list: today's WAITING encounters in the user's branches.
 * Encounters with no current (non-superseded) vitals come first, longest
 * wait first; those that already have vitals follow so a reading can be
 * corrected. Branch scope applies through the models.
 */
class VitalsQueue
{
    public function __construct(private readonly OpdClock $clock) {}

    /** @return list<array<string, mixed>> */
    public function entriesFor(User $viewer): array
    {
        $encounters = Encounter::query()
            ->with(['patient', 'doctor'])
            ->where('status', EncounterStatus::Waiting->value)
            ->whereDate('token_date', $this->clock->today())
            ->orderBy('checked_in_at')
            ->orderBy('id')
            ->get();

        $current = Vital::query()
            ->with('recorder.roles')
            ->whereIn('encounter_id', $encounters->pluck('id'))
            ->whereNull('superseded_by_id')
            ->orderByDesc('recorded_at')
            ->orderByDesc('id')
            ->get()
            ->groupBy('encounter_id');

        $entries = $encounters->map(function (Encounter $encounter) use ($current, $viewer) {
            $latest = $current->get($encounter->id)?->first();

            return [
                'encounter_id' => (string) $encounter->id,
                'token' => ClinicalPresenter::tokenLabel($encounter->token_no),
                'patient' => ClinicalPresenter::patientBrief($encounter->patient),
                'doctor_name' => $encounter->doctor->name,
                'arrived_at' => ClinicalPresenter::iso($encounter->checked_in_at),
                'waiting_minutes' => max(0, (int) $encounter->checked_in_at->diffInMinutes(now())),
                'vitals' => $latest ? ClinicalPresenter::vital($latest, $viewer) : null,
            ];
        });

        // Stable: keeps longest-wait-first inside each group.
        return $entries
            ->sortBy(fn (array $entry) => $entry['vitals'] === null ? 0 : 1)
            ->values()
            ->all();
    }
}
