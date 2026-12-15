<?php

namespace App\Services\Consultations;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Domain exceptions that mean "the record is not in a state that allows this".
 * JSON callers get HTTP 409; Inertia/form callers are sent back with an error.
 */
trait RendersAsConflict
{
    public function render(Request $request): JsonResponse|RedirectResponse
    {
        if ($request->wantsJson()) {
            return response()->json(['message' => $this->getMessage()], 409);
        }

        return back()->withErrors(['conflict' => $this->getMessage()]);
    }
}
