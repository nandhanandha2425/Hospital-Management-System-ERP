<?php

namespace App\Http\Controllers\Opd;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Opd\OpdActionRejected;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;

/** Shared helpers for the OPD controllers. */
abstract class OpdController extends Controller
{
    protected function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    /** A business-rule refusal becomes a 422 on the rule's field (Inertia shows it next to the field). */
    protected function rejected(OpdActionRejected $e): ValidationException
    {
        return ValidationException::withMessages([$e->field => $e->getMessage()]);
    }

    /**
     * JSON for API/fetch callers, otherwise back to the page with a flash
     * message. Messages never contain patient names.
     *
     * @param  array<string, mixed>  $json
     */
    protected function done(Request $request, string $message, array $json = [], int $status = 200): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => $message] + $json, $status);
        }

        return back()->with('success', $message);
    }

    /**
     * URL of the first named route that exists (teammates' modules may not be
     * merged yet); '' when none. With $param, returns a template whose
     * placeholder is "{param}" for the page to fill in.
     *
     * @param  list<string>  $names
     */
    protected function endpoint(array $names, ?string $param = null): string
    {
        foreach ($names as $name) {
            $route = Route::getRoutes()->getByName($name);
            if ($route === null) {
                continue;
            }

            if ($param !== null && in_array($param, $route->parameterNames(), true)) {
                return str_replace('987654321', '{'.$param.'}', route($name, [$param => 987654321], false));
            }

            return route($name, [], false);
        }

        return '';
    }
}
