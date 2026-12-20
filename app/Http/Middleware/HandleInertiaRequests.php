<?php

namespace App\Http\Middleware;

use App\Providers\PatientPortalServiceProvider;
use App\Services\PatientPortal\PortalSession;
use Illuminate\Foundation\Inspiring;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        [$message, $author] = str(Inspiring::quotes()->random())->explode('-');

        return array_merge(parent::share($request), [
            ...parent::share($request),
            'name' => config('app.name'),
            'quote' => ['message' => trim($message), 'author' => trim($author)],
            'auth' => [
                'user' => $request->user(),
                // Cosmetic only (show/hide UI); the server enforces every permission.
                'roles' => fn () => $request->user()?->roleNames() ?? [],
                'permissions' => fn () => $request->user()?->permissionNames() ?? [],
            ],
            // Patient portal pages only: who is signed in (first name), help details and the flash message.
            'portal' => fn () => $request->is('patient', 'patient/*') ? $this->portal($request) : null,
        ]);
    }

    /** @return array<string, mixed> */
    private function portal(Request $request): array
    {
        $account = PortalSession::account();
        $first = $account !== null ? strtok(trim($account->name), ' ') : false;

        return [
            'signed_in' => $account !== null,
            'first_name' => $first === false ? null : $first,
            'help_phone' => (string) config('hms.patient_portal.help_phone'),
            'help_hours' => (string) config('hms.patient_portal.help_hours'),
            'test_sms' => PatientPortalServiceProvider::showsFakeOutbox(),
            'flash' => $request->hasSession() ? $request->session()->get('status') : null,
        ];
    }
}
