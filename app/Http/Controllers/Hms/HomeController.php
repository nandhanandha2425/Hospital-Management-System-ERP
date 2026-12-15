<?php

namespace App\Http\Controllers\Hms;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Rbac\HomeRedirector;
use App\Services\Rbac\PermissionRegistry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Role-aware landing pages. The dashboards are placeholders; the real
 * screens live under resources/js/pages/hms/ (another workstream).
 */
class HomeController extends Controller
{
    public function redirect(Request $request, HomeRedirector $home): RedirectResponse
    {
        return redirect($home->pathFor($this->user($request)));
    }

    /** Role switcher for users holding several login roles. */
    public function roles(Request $request, HomeRedirector $home, PermissionRegistry $registry): Response
    {
        $roles = array_map(fn (string $role) => [
            'name' => $role,
            'label' => $registry->label($role),
            'href' => route($home->routeNameForRole($role), absolute: false),
        ], $this->user($request)->loginRoles());

        return Inertia::render('dashboards/RoleSwitcher', ['roles' => $roles]);
    }

    public function reception(): Response
    {
        return Inertia::render('dashboards/Reception');
    }

    public function doctor(): Response
    {
        return Inertia::render('dashboards/Doctor');
    }

    public function nurse(): Response
    {
        return Inertia::render('dashboards/Nurse');
    }

    public function admin(): Response
    {
        return Inertia::render('dashboards/Admin');
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
