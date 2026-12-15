<?php

namespace App\Http\Controllers\Opd;

use App\Http\Requests\Opd\CancelEncounterRequest;
use App\Http\Requests\Opd\ReorderRequest;
use App\Models\Encounter;
use App\Services\Opd\EncounterStateMachine;
use App\Services\Opd\InvalidEncounterTransition;
use App\Services\Opd\OpdActionRejected;
use App\Services\Opd\QueueService;
use App\Services\Opd\TokenService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * POST /opd/encounters/{encounter}/call-in  (consultations.create; own patient only)
 * POST /opd/encounters/{encounter}/reorder  (queue.manage; reason required)
 * POST /opd/encounters/{encounter}/cancel   (queue.manage; reason required)
 *
 * Status changes go through EncounterStateMachine only (it audits them).
 */
class EncounterQueueController extends OpdController
{
    public function __construct(private readonly QueueService $queue) {}

    public function callIn(Request $request, Encounter $encounter, EncounterStateMachine $machine): JsonResponse|RedirectResponse
    {
        Gate::authorize('callIn', $encounter);

        try {
            $encounter = $machine->callIn($encounter, $this->user($request));
        } catch (InvalidEncounterTransition $e) {
            throw ValidationException::withMessages(['encounter_id' => $e->getMessage()]);
        }

        return $this->done($request, 'Called in token '.TokenService::label($encounter->token_no).'.', [
            'encounter_id' => (string) $encounter->getKey(),
            'status' => $encounter->status->value,
        ]);
    }

    public function reorder(ReorderRequest $request, Encounter $encounter): JsonResponse|RedirectResponse
    {
        Gate::authorize('reorder', $encounter);
        $user = $this->user($request);
        $reason = (string) $request->string('reason');

        try {
            $encounter = match (true) {
                $request->filled('direction') => $this->queue->move($encounter, (string) $request->string('direction'), $reason, $user),
                $request->filled('position') => $this->queue->reorder($encounter, $reason, $user, position: $request->integer('position')),
                default => $this->queue->reorder($encounter, $reason, $user, priority: $request->integer('priority')),
            };
        } catch (OpdActionRejected $e) {
            throw $this->rejected($e);
        }

        return $this->done($request, 'Queue order updated.', [
            'encounter_id' => (string) $encounter->getKey(),
            'queue_priority' => $encounter->queue_priority,
        ]);
    }

    public function cancel(CancelEncounterRequest $request, Encounter $encounter): JsonResponse|RedirectResponse
    {
        Gate::authorize('cancel', $encounter);

        try {
            $encounter = $this->queue->cancel($encounter, (string) $request->string('reason'), $this->user($request));
        } catch (OpdActionRejected $e) {
            throw $this->rejected($e);
        } catch (InvalidEncounterTransition $e) {
            throw ValidationException::withMessages(['encounter_id' => $e->getMessage()]);
        }

        return $this->done($request, 'Removed from the queue.', [
            'encounter_id' => (string) $encounter->getKey(),
            'status' => $encounter->status->value,
        ]);
    }
}
