<?php

namespace App\Http\Middleware;

use App\Services\Audit\AuditLogger;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Audits a view of a sensitive record once the response is known to be
 * successful (2xx). Alias: `audit.access:{action}[,{routeParameter}]`.
 *
 *   Route::get('/patients/{patient}', ...)->middleware('audit.access:patient.viewed');
 *
 * The entity is the route-model-bound parameter (the named one, or the first
 * bound model). Only the route name and HTTP method go into metadata: the
 * request body, query string and headers are never read.
 */
final class SensitiveAccess
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function handle(Request $request, Closure $next, string $action, ?string $parameter = null): Response
    {
        $response = $next($request);

        if ($response->isSuccessful()) {
            $this->audit->record($action, $this->boundEntity($request, $parameter), metadata: array_filter([
                'route' => $request->route()?->getName(),
                'method' => $request->method(),
            ]));
        }

        return $response;
    }

    private function boundEntity(Request $request, ?string $parameter): ?Model
    {
        $route = $request->route();

        if ($route === null) {
            return null;
        }

        if ($parameter !== null) {
            $value = $route->parameter($parameter);

            return $value instanceof Model ? $value : null;
        }

        foreach ($route->parameters() as $value) {
            if ($value instanceof Model) {
                return $value;
            }
        }

        return null;
    }
}
