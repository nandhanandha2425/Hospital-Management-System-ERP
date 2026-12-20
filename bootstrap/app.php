<?php

use App\Http\Middleware\EnforceAccountSecurity;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->web(append: [
            EnsureUserIsActive::class,
            EnforceAccountSecurity::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Staff see a plain-language page with a way back, not a bare "403 | Unauthorized".
        // The status code is unchanged. In local debugging a 500 keeps Laravel's error screen.
        $exceptions->respond(function (Response $response, Throwable $e, Request $request) {
            $status = $response->getStatusCode();
            $friendly = in_array($status, [403, 404, 419, 503], true)
                || ($status === 500 && ! app()->hasDebugModeEnabled());

            if (! $friendly || $request->expectsJson() && ! $request->header('X-Inertia')) {
                return $response;
            }

            return Inertia::render('ErrorPage', [
                'status' => $status,
                // Patients get patient words and a way back to the patient portal, not the staff login.
                'audience' => $request->is('patient', 'patient/*') ? 'patient' : 'staff',
            ])
                ->toResponse($request)
                ->setStatusCode($status);
        });
    })->create();
