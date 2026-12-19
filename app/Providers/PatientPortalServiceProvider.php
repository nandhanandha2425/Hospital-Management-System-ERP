<?php

namespace App\Providers;

use App\Http\Middleware\EnsurePatientSignedIn;
use App\Http\Middleware\RedirectSignedInPatient;
use App\Services\PatientPortal\PortalSession;
use App\Services\PatientPortal\Sms\DisabledSmsSender;
use App\Services\PatientPortal\Sms\FakeSmsSender;
use App\Services\PatientPortal\Sms\SmsSender;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Patient portal wiring: the SMS driver, the patient middleware, request limits
 * for the sign-in endpoints and the rule that one browser session holds either a
 * patient or a staff member, never both.
 */
final class PatientPortalServiceProvider extends ServiceProvider
{
    /** Environments where the fake SMS driver may run. Never production. */
    public const FAKE_SMS_ENVIRONMENTS = ['local', 'testing', 'staging'];

    public function register(): void
    {
        $this->app->singleton(PortalSession::class);

        $this->app->singleton(SmsSender::class, function ($app): SmsSender {
            $driver = (string) config('hms.sms.driver', 'disabled');

            if ($driver === 'fake' && $app->environment(self::FAKE_SMS_ENVIRONMENTS)) {
                return new FakeSmsSender;
            }

            // 'fake' outside the allowed environments, 'disabled', or a provider not built yet.
            return new DisabledSmsSender;
        });
    }

    public function boot(Router $router): void
    {
        $router->aliasMiddleware('patient.auth', EnsurePatientSignedIn::class);
        $router->aliasMiddleware('patient.guest', RedirectSignedInPatient::class);

        Event::subscribe(PortalSession::class);

        // Sign-in form posts per IP. Code sending has its own per-mobile and per-IP limits.
        RateLimiter::for('patient-sign-in', fn (Request $request) => Limit::perMinute(10)->by('patient-sign-in|'.$request->ip()));
    }

    /** True when the local SMS outbox page may be shown. */
    public static function showsFakeOutbox(): bool
    {
        return app(SmsSender::class) instanceof FakeSmsSender && app()->environment(['local', 'testing']);
    }
}
