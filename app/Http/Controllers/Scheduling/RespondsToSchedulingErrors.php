<?php

namespace App\Http\Controllers\Scheduling;

use App\Services\Scheduling\SchedulingException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

trait RespondsToSchedulingErrors
{
    /**
     * JSON clients get the status (409 slot conflict, 422 rule) and a Laravel-style error bag;
     * page requests go back with the message on the offending field.
     */
    protected function schedulingFailure(Request $request, SchedulingException $e): JsonResponse|RedirectResponse
    {
        if ($request->wantsJson()) {
            return response()->json([
                'message' => $e->getMessage(),
                'errors' => [$e->field => [$e->getMessage()]],
            ], $e->status);
        }

        return back()->withErrors([$e->field => $e->getMessage()]);
    }
}
