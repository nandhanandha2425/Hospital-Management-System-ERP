<?php

namespace App\Http\Controllers\Hms;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Dashboard\DashboardStats;
use App\Services\Rbac\HomeRedirector;
use App\Services\Rbac\PermissionRegistry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Role-aware landing pages. The dashboards show today's counts; the working
 * screens live under resources/js/pages/hms/.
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

    public function reception(DashboardStats $stats): Response
    {
        return Inertia::render('dashboards/Reception', ['stats' => $stats->reception()]);
    }

    public function doctor(Request $request, DashboardStats $stats): Response
    {
        return Inertia::render('dashboards/Doctor', ['stats' => $stats->doctor($this->user($request))]);
    }

    public function nurse(Request $request, DashboardStats $stats): Response
    {
        return Inertia::render('dashboards/Nurse', ['stats' => $stats->nurse($this->user($request))]);
    }

    public function admin(Request $request, DashboardStats $stats): Response
    {
        return Inertia::render('dashboards/Admin', ['stats' => $stats->admin($this->user($request))]);
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
