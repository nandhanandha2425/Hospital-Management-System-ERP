<?php

namespace App\Services\Patients;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Saving was refused because existing patients match and no decision was
 * given. The message carries patient IDs only (never names or mobiles), and
 * the exception is never reported to the logs: it is an expected outcome.
 *
 * Rendered as HTTP 409 with match summaries for JSON clients. The patients
 * controller turns it into a redirect-back with `duplicate_match` for the
 * Inertia reception page.
 */
class DuplicatePatientException extends RuntimeException
{
    /** @param list<DuplicateMatch> $matches */
    public function __construct(public readonly array $matches, string $context = 'Possible duplicate patient')
    {
        $ids = array_map(fn (DuplicateMatch $m) => (int) $m->patient->id, $matches);

        parent::__construct($context.'; matching patient ids: '.implode(',', $ids).'.');
    }

    public function hasHardMatch(): bool
    {
        foreach ($this->matches as $match) {
            if ($match->isHard()) {
                return true;
            }
        }

        return false;
    }

    /** @return list<int> */
    public function patientIds(): array
    {
        return array_map(fn (DuplicateMatch $m) => (int) $m->patient->id, $this->matches);
    }

    /** Expected outcome, not an error: do not log. */
    public function report(): bool
    {
        return true;
    }

    public function render(Request $request): ?JsonResponse
    {
        return $request->expectsJson() && ! $request->header('X-Inertia') ? $this->toJsonResponse() : null;
    }

    public function toJsonResponse(): JsonResponse
    {
        $presenter = app(PatientPresenter::class);

        return response()->json([
            'message' => $this->hasHardMatch()
                ? 'A patient with the same name, date of birth and gender is already registered.'
                : 'A similar patient may already be registered.',
            'code' => 'duplicate_patient',
            'tier' => $this->hasHardMatch() ? DuplicateMatch::TIER_HARD : DuplicateMatch::TIER_POSSIBLE,
            'matches' => array_map(fn (DuplicateMatch $m) => $presenter->match($m), $this->matches),
            'decisions' => [DuplicateDecision::USE_EXISTING, DuplicateDecision::OVERRIDE],
        ], Response::HTTP_CONFLICT);
    }
}
