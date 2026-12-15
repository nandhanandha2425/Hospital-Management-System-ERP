<?php

namespace App\Providers;

use App\Http\Middleware\SensitiveAccess;
use App\Services\Audit\AuditLogger;
use App\Services\Audit\AuthEventAuditor;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;

/**
 * Wires the audit trail and log hygiene. Kept separate from
 * AppServiceProvider so parallel work on shared files stays conflict-free.
 */
final class AuditServiceProvider extends ServiceProvider
{
    /** Request fields that must never be flashed back to the session on errors. */
    private const DONT_FLASH = [
        'password', 'password_confirmation', 'current_password', 'token',
        'aadhaar', 'abha', 'mobile', 'phone', 'email', 'dob', 'address',
        'notes', 'diagnosis', 'complaint',
    ];

    public function register(): void
    {
        $this->app->singleton(AuditLogger::class);
    }

    public function boot(Router $router): void
    {
        $router->aliasMiddleware('audit.access', SensitiveAccess::class);

        Event::subscribe(AuthEventAuditor::class);

        // Laravel's default exception context is only ['userId' => ...]; it never
        // includes request input. Keep it that way, and keep sensitive inputs out
        // of the session flash. Messages are scrubbed by RedactSensitiveData.
        $this->callAfterResolving(ExceptionHandler::class, function ($handler) {
            if ($handler instanceof Handler) {
                $handler->dontFlash(self::DONT_FLASH);
            }
        });

        if ($this->app->isProduction() && config('app.debug')) {
            Log::critical('APP_DEBUG is enabled in production: error pages expose request data. Set APP_DEBUG=false.');
        }
    }
}
