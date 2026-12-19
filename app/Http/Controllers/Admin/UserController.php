<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Department;
use App\Models\User;
use App\Services\Auth\TwoFactorService;
use App\Services\Rbac\PermissionRegistry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Staff account management (routes guarded by `can:users.manage`).
 *
 * - An admin sees and edits only users who share one of the admin's branches,
 *   and can only grant those branches; anything else is a 404.
 * - New accounts get a generated password that is shown once in the response
 *   (never flashed to the session, logged or audited).
 * - Accounts are deactivated, never deleted. Deactivation ends their sessions.
 */
class UserController extends Controller
{
    public function __construct(private readonly PermissionRegistry $registry) {}

    public function index(Request $request): Response
    {
        $users = $this->managedUsers($request)
            ->with(['roles:id,name', 'branches:id,code', 'department:id,name'])
            ->orderBy('name')
            ->paginate(50)
            ->through(fn (User $user) => $this->present($user));

        return Inertia::render('admin/users/Index', [
            'users' => $users,
            'status' => $request->session()->get('status'),
        ]);
    }

    public function create(Request $request): Response
    {
        return Inertia::render('admin/users/Create', $this->formOptions($request));
    }

    public function store(Request $request): Response
    {
        $data = $this->validated($request);
        $password = Str::password(16, symbols: false);

        $user = DB::transaction(function () use ($data, $password) {
            $user = new User([
                'name' => $data['name'],
                'email' => $data['email'],
                'staff_id' => $data['staff_id'] ?? null,
                'password' => $password,
            ]);
            $user->is_active = true;
            $user->department_id = $data['department_id'];
            // The generated password is temporary: the user must choose their own at first login.
            $user->must_change_password = true;
            $user->save();

            $user->syncRoles($data['roles']);
            $user->syncBranches($data['branches']);

            audit('user.created', $user, metadata: [
                'roles' => $this->sorted($data['roles']),
                'branch_ids' => $this->sorted($data['branches']),
                ...($data['department_id'] === null ? [] : ['department_id' => $data['department_id']]),
            ]);

            return $user;
        });

        // Rendered directly (not redirect + flash) so the password never
        // touches the session store. It is shown once and not retrievable.
        return Inertia::render('admin/users/Created', [
            'user' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email],
            'password' => $password,
        ]);
    }

    public function edit(Request $request, int $user): Response
    {
        $target = $this->findManaged($request, $user);
        $target->load(['roles:id,name', 'branches:id,code', 'department:id,name']);

        return Inertia::render('admin/users/Edit', [
            ...$this->formOptions($request),
            'user' => $this->present($target),
        ]);
    }

    public function update(Request $request, int $user): RedirectResponse
    {
        $target = $this->findManaged($request, $user);
        $data = $this->validated($request, $target);
        $admin = $this->admin($request);

        if ($target->is($admin) && ! in_array('admin', $data['roles'], true)) {
            throw ValidationException::withMessages(['roles' => 'You cannot remove your own admin role.']);
        }

        $before = ['department_id' => $target->department_id];

        DB::transaction(function () use ($target, $data, $admin, $before) {
            $target->fill([
                'name' => $data['name'],
                'email' => $data['email'],
                'staff_id' => $data['staff_id'] ?? null,
            ]);
            $target->department_id = $data['department_id'];
            $changedFields = array_keys($target->getDirty());
            $target->save();

            if ($changedFields !== []) {
                audit('user.updated', $target, metadata: ['fields' => $changedFields]);
            }

            if (in_array('department_id', $changedFields, true)) {
                audit('user.specialty_changed', $target, metadata: [
                    'from_department_id' => $before['department_id'],
                    'to_department_id' => $data['department_id'],
                ]);
            }

            $roleChange = $target->syncRoles($data['roles']);
            if ($roleChange['added'] !== [] || $roleChange['removed'] !== []) {
                audit('user.role_changed', $target, metadata: [
                    'added' => $this->sorted($roleChange['added']),
                    'removed' => $this->sorted($roleChange['removed']),
                ]);
            }

            // Keep memberships in branches this admin does not manage.
            $before = $target->branches()->pluck('branches.id')->map(fn ($id) => (int) $id)->all();
            $outside = array_diff($before, $admin->branchIds());
            $after = array_values(array_unique([...$outside, ...$data['branches']]));

            if ($this->sorted($before) !== $this->sorted($after)) {
                $target->syncBranches($after);
                audit('user.branches_changed', $target, metadata: [
                    'added' => $this->sorted(array_diff($after, $before)),
                    'removed' => $this->sorted(array_diff($before, $after)),
                ]);
            }
        });

        return to_route('admin.users.index')->with('status', 'User updated.');
    }

    public function deactivate(Request $request, int $user): RedirectResponse
    {
        $target = $this->findManaged($request, $user);

        if ($target->is($this->admin($request))) {
            throw ValidationException::withMessages(['user' => 'You cannot deactivate your own account.']);
        }

        if ($target->isActive()) {
            DB::transaction(function () use ($target) {
                $target->is_active = false;
                $target->setRememberToken(Str::random(60)); // invalidates "remember me" cookies
                $target->save();

                if (config('session.driver') === 'database') {
                    DB::table((string) config('session.table', 'sessions'))->where('user_id', $target->id)->delete();
                }

                audit('user.deactivated', $target);
            });
        }

        return to_route('admin.users.index')->with('status', 'User deactivated.');
    }

    /**
     * Remove a user's two-factor enrolment after a lost device. They enrol again at next login.
     * Needs a reason (audited) and cannot be used on your own account.
     */
    public function resetTwoFactor(Request $request, int $user, TwoFactorService $twoFactor): RedirectResponse
    {
        $target = $this->findManaged($request, $user);
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:255']]);

        if ($target->is($this->admin($request))) {
            throw ValidationException::withMessages(['reason' => 'Ask another administrator to reset your two-factor setup.']);
        }

        DB::transaction(function () use ($target, $twoFactor, $data) {
            $twoFactor->reset($target);
            $target->setRememberToken(Str::random(60));
            $target->save();

            if (config('session.driver') === 'database') {
                DB::table((string) config('session.table', 'sessions'))->where('user_id', $target->id)->delete();
            }

            audit('user.two_factor_reset', $target, reason: $data['reason']);
        });

        return back()->with('status', 'Two-factor setup reset. The user will enrol again at next login.');
    }

    public function reactivate(Request $request, int $user): RedirectResponse
    {
        $target = $this->findManaged($request, $user);

        if (! $target->isActive()) {
            DB::transaction(function () use ($target) {
                $target->is_active = true;
                $target->save();

                audit('user.reactivated', $target);
            });
        }

        return to_route('admin.users.index')->with('status', 'User reactivated.');
    }

    /** @return Builder<User> */
    private function managedUsers(Request $request): Builder
    {
        $branchIds = $this->admin($request)->branchIds();

        return User::query()->whereHas('branches', fn (Builder $q) => $q->whereIn('branches.id', $branchIds));
    }

    private function findManaged(Request $request, int $id): User
    {
        return $this->managedUsers($request)->findOrFail($id);
    }

    private function admin(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    /**
     * @return array{name: string, email: string, staff_id?: string|null, department_id: int|null, roles: list<string>, branches: list<int>}
     */
    private function validated(Request $request, ?User $target = null): array
    {
        $assignable = [...$this->registry->roleNames(), ...$this->registry->bundleNames()];

        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'string', 'email', 'max:191', Rule::unique('users', 'email')->ignore($target?->id)],
            'staff_id' => ['nullable', 'string', 'max:32', 'regex:/^[A-Za-z0-9._-]+$/', Rule::unique('users', 'staff_id')->ignore($target?->id)],
            'department_id' => ['nullable', 'integer', Rule::exists('departments', 'id')],
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['string', 'distinct', Rule::in($assignable)],
            'branches' => ['required', 'array', 'min:1'],
            'branches.*' => ['integer', 'distinct', Rule::in($this->admin($request)->branchIds())],
        ]);

        $data['roles'] = array_values($data['roles']);
        $data['branches'] = array_map('intval', array_values($data['branches']));
        // A specialty only applies to doctors; anyone else is saved without one.
        $data['department_id'] = in_array('doctor', $data['roles'], true) && ($data['department_id'] ?? null) !== null
            ? (int) $data['department_id']
            : null;

        if (array_intersect($data['roles'], $this->registry->roleNames()) === []) {
            throw ValidationException::withMessages(['roles' => 'Choose at least one login role.']);
        }

        foreach ($data['roles'] as $role) {
            $required = $this->registry->requiredRole($role);
            if ($required !== null && ! in_array($required, $data['roles'], true)) {
                throw ValidationException::withMessages([
                    'roles' => "{$this->registry->label($role)} needs the {$this->registry->label($required)} role.",
                ]);
            }
        }

        return $data;
    }

    /** @return array<string, mixed> */
    private function formOptions(Request $request): array
    {
        return [
            'roles' => array_map(fn (string $name) => [
                'name' => $name,
                'label' => $this->registry->label($name),
            ], $this->registry->roleNames()),
            'bundles' => array_map(fn (string $name) => [
                'name' => $name,
                'label' => $this->registry->label($name),
                'requires' => $this->registry->requiredRole($name),
            ], $this->registry->bundleNames()),
            'departments' => Department::query()->orderBy('name')->get(['id', 'name']),
            'branches' => Branch::query()
                ->whereIn('id', $this->admin($request)->branchIds())
                ->orderBy('code')
                ->get(['id', 'name', 'code']),
        ];
    }

    /** @return array<string, mixed> */
    private function present(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'staff_id' => $user->staff_id,
            'department_id' => $user->department_id,
            'department' => $user->department?->name,
            'is_active' => $user->isActive(),
            'two_factor_required' => $user->requiresTwoFactor(),
            'two_factor_enrolled' => $user->hasTwoFactorEnabled(),
            'roles' => $user->roleNames(),
            'branches' => $user->branches->map(fn (Branch $b) => ['id' => $b->id, 'code' => $b->code])->values()->all(),
        ];
    }

    /**
     * @param  array<int|string>  $values
     * @return list<int|string>
     */
    private function sorted(array $values): array
    {
        $values = array_values($values);
        sort($values);

        return $values;
    }
}
