# Roles, permissions and branch scope

The contracts every module builds on. Locked rules are in `docs/DECISIONS.md` (Roles, Permissions, Branch scope, Accounts, Lab, Refunds).

## Decision: a lean custom implementation, not spatie/laravel-permission

- **Config is the runtime source of truth.** `config/permissions.php` defines every permission, role and bundle. `User::hasPermission()` computes the effective set from that file and the user's assigned role names, so a stale or edited `permissions` table can never grant anything. With spatie the DB is the source of truth at runtime and the config would only be a seeding input, so the two could drift.
- **Bundles need a base role.** `senior_lab_technician` grants `lab.results.approve` only to a user who also holds `lab_technician`. That rule is one `if` here and would be custom code on top of spatie anyway.
- **Hostinger shared hosting, no Redis.** spatie's permission cache uses the cache store (database driver here) and has to be flushed on every change. The computation here is a few array lookups per request with no cache to invalidate.
- **Small surface.** About 300 lines covering roles, bundles, Gates, the sync command and the drift check, all covered by tests. No teams/guards/wildcard features we would have to switch off.

Cost: no `HasRoles` API or wildcard permissions. If a later phase needs per-user direct permissions, add a bundle instead.

## Permission names

`module.action`, lower case, defined once in `config/permissions.php`:

| Module | Permissions |
| --- | --- |
| Patients | `patients.view` `patients.create` `patients.edit` `patients.merge` `patients.portal.verify` |
| Appointments | `appointments.view` `appointments.create` `appointments.edit` `appointments.cancel` `appointments.checkin` |
| Queue | `queue.view` `queue.manage` |
| Vitals | `vitals.view` `vitals.create` `vitals.edit` |
| Consultations | `consultations.view` `consultations.create` `consultations.edit` `consultations.sign` |
| Prescriptions | `prescriptions.view` `prescriptions.create` `prescriptions.edit` `prescriptions.cancel` `prescriptions.dispense` |
| Lab | `lab.orders.view` `lab.orders.create` `lab.orders.cancel` `lab.samples.collect` `lab.samples.receive` `lab.results.view` `lab.results.enter` `lab.results.approve` `lab.results.release` `lab.results.coverage.manage` |
| Pharmacy | `pharmacy.stock.view` `pharmacy.stock.manage` `pharmacy.stock.adjust` |
| Billing | `billing.invoices.view` `billing.invoices.create` `billing.invoices.edit` `billing.payments.create` `billing.refunds.request` `billing.refunds.approve` `billing.prices.manage` `reports.payments.view` |
| IPD | `ipd.view` `ipd.admit` `ipd.beds.manage` `ipd.transfer` `ipd.discharge` |
| Admin | `users.manage` `audit.view` `reports.view` `reports.payments.view` |

Reports (Phase 5): `reports.payments.view` opens the daily reports at `/reports` (admin and billing), branch-scoped and audited. Billing sees the payments and refunds table only; `reports.view` (admin only) adds the OPD, admissions and occupancy tables (`docs/reports.md`).

In-patient (Phase 4): the receptionist and the doctor admit (`ipd.admit`), the nurse transfers (`ipd.transfer`), the doctor discharges (`ipd.discharge`); the receptionist, doctor, nurse and admin can view the ward (`ipd.view`). `ipd.beds.manage` is held by the nurse but has no screen yet (bed set-up is seeded; see docs/inpatient.md).

## Roles and bundles

| Role | Permissions |
| --- | --- |
| `receptionist` | patients view/create/edit, `patients.portal.verify` (confirm online sign-ups), all appointments, `queue.view`, `queue.manage`, vitals view/create/edit, `ipd.view`, `ipd.admit` |
| `doctor` | `patients.view`, `appointments.view`, `queue.view`, `vitals.view`, consultations view/create/edit/sign, prescriptions view/create/edit/cancel, lab orders view/create/cancel, `lab.results.view`, `lab.results.release` (their own patients' results and orders they have been assigned to cover), `ipd.view`, `ipd.admit`, `ipd.discharge` |
| `nurse` | `patients.view`, `appointments.view`, `queue.view`, all vitals, `consultations.view`, `lab.orders.view`, `lab.samples.collect`, `ipd.view`, `ipd.beds.manage`, `ipd.transfer` |
| `lab_technician` | `patients.view` (the patients module must show lab staff a limited view), `lab.orders.view`, `lab.samples.collect`, `lab.samples.receive`, `lab.results.view`, `lab.results.enter` |
| `pharmacist` | `patients.view`, `prescriptions.view`, `prescriptions.dispense`, `pharmacy.stock.view`, `pharmacy.stock.manage` |
| `billing` | `patients.view`, `appointments.view`, billing invoices view/create/edit, `billing.payments.create`, `billing.refunds.request`, `reports.payments.view` |
| `admin` | `users.manage`, `lab.results.coverage.manage`, `audit.view`, `reports.view`, `reports.payments.view`, `billing.refunds.approve`, `billing.prices.manage`, `patients.view`, `patients.merge`, `ipd.view`. No `consultations.*`, no vitals writes. |

| Bundle (not a login role) | Requires | Adds |
| --- | --- | --- |
| `senior_lab_technician` | `lab_technician` | `lab.results.approve` |
| `head_pharmacist` | `pharmacist` | `pharmacy.stock.adjust` |

- A user may hold several roles and bundles (`role_user`). Effective permissions are the union.
- A bundle held without its base role grants nothing. The admin screen also refuses to assign it.
- A deactivated user (`is_active = false`) has no permissions.
- There is no `Gate::before`, so nobody bypasses the matrix, admin included.
- `tests/Feature/Rbac/PermissionMatrixTest.php` writes out the exact matrix. Change it in the same commit as the config.

### Storage and sync

Tables: `roles` (`type` = `role` | `bundle`, `requires`), `permissions`, `permission_role`, `role_user`, `branches`, `branch_user`. `users` gains `is_active` (default true) and `staff_id` (unique, nullable).

```bash
php artisan permissions:sync          # mirror the config into the tables (idempotent; drops removed names)
php artisan permissions:sync --check  # exit 1 if the tables differ from the config
```

Run `permissions:sync` on every deploy that changes `config/permissions.php`. A role row has to exist before it can be assigned. Enforcement never reads `permission_role`: that table exists for reporting queries such as "who can approve refunds".

## Enforcing permissions (server side, always)

A Gate is defined for every permission:

```php
Route::post('/patients', StorePatient::class)->middleware('can:patients.create');   // 403 on denial
Gate::authorize('patients.view', $patient);       // also requires $patient->branch_id in the user's branches
$request->user()->can('consultations.sign');
$user->hasPermission('lab.results.enter');
```

`role:<name>[,<name>]` middleware exists for role-specific screens such as dashboards. Do not use it for actions: protect actions with `can:`.

Inertia pages receive `auth.roles` and `auth.permissions` so they can hide buttons. Hiding is cosmetic only.

### Policies: extend `App\Policies\BasePolicy`

```php
class PatientPolicy extends BasePolicy
{
    public function view(User $user, Patient $patient): bool
    {
        return $this->allows($user, 'patients.view', $patient); // permission + branch
    }

    public function create(User $user): bool
    {
        return $this->allows($user, 'patients.create');
    }
}
```

Helpers: `allows($user, $permission, ?$record)`, `inBranch($user, $record)`, `canApproveLabResult($user, $enteredById)`, `canApproveRefund($user, $requestedById)`.

### Segregation of duties

`App\Services\Rbac\Approvals::canApproveLabResult(?User $user, ?int $enteredById)` and `::canApproveRefund(?User $user, ?int $requestedById)` return true only when the user holds `lab.results.approve` / `billing.refunds.approve` AND is not the author. An unknown author (`null`) is false (fail closed). Call one of them in the approve action of the lab and billing modules. It is the server-side rule from DECISIONS.md.

## Branch scope

Every domain table carries `branch_id` (unsigned big int, FK to `branches`) and its model uses the trait:

```php
use App\Models\Concerns\BelongsToBranch;

class Patient extends Model
{
    use BelongsToBranch;
}
```

- **Reads** are limited to the authenticated user's active branches. Another branch's row is simply not found, so route-model binding returns **404, not 403**.
- **Create**: a missing `branch_id` is filled with the acting branch. That is the session `branch_id` when the user belongs to it, otherwise the user's first active branch.
- **Writes** into, or moves to, a branch the user is not in throw `BranchScopeViolation` (renders 403). A user with no branch cannot create rows.
- **No user**: an HTTP request sees no rows (fail closed). CLI work (scheduler, queue worker, seeders) is unscoped and must set `branch_id` explicitly.
- `Model::acrossBranches()` bypasses the scope. Use it for system jobs and cross-branch reports only, never with user input.
- `App\Services\Rbac\BranchContext` exposes `branchIds()` and `currentBranchId()`. `RbacServiceProvider` registers it as the audit layer's branch resolver (`AuditLogger::resolveBranchUsing`), so audit rows record the acting branch.

## Accounts and login

- **No self-registration for staff.** `/register` is gone (404). (Patients have their own portal accounts on a separate `patient` guard with no roles or permissions: see `docs/patient-portal.md`.) An admin creates accounts at `/admin/users` (`users.manage`). An admin sees and edits only users who share one of the admin's branches, and grants only those branches.
- A new account gets a 16-character generated password. It is rendered once in the response (`admin/users/Created`), never flashed to the session, logged or audited.
- Accounts are deactivated, never deleted (`POST /admin/users/{id}/deactivate`). Deactivation rotates the remember token and deletes the user's database sessions. `EnsureUserIsActive` (web group) also logs out a deactivated user on their next request. Deactivated users fail login with the generic "credentials do not match" error.
- Login is by email. Lockout comes after 5 failed attempts per email + IP, for 15 minutes (`LoginRequest::MAX_ATTEMPTS`, `LOCKOUT_SECONDS`).
- Audit actions: `user.created`, `user.updated` (changed field names), `user.role_changed` (added/removed), `user.branches_changed`, `user.specialty_changed` (doctor specialty from/to department id), `user.deactivated`, `user.reactivated`, plus the automatic `auth.*` events.
- 2FA: `User::requiresTwoFactor()` is true for doctor, billing and admin. Enforcement is a later phase (skipped test in `AccountSecurityTest`).

## Home routing (`routes/hms.php`)

After login, `HomeRedirector` sends a user with one role to `dashboard.reception`, `dashboard.doctor`, `dashboard.nurse`, `dashboard.lab`, `dashboard.pharmacy`, `dashboard.billing` or `dashboard.admin`. Users with no role go to the generic `dashboard`. Users with several login roles go to `home.roles`, the role switcher. `GET /home` (`home.redirect`) repeats that decision. A role's home is the `home` key in `config/permissions.php`.

## Seeding

```bash
php artisan db:seed                             # roles, BR1, demo users (refuses in production)
php artisan db:seed --class=DemoUsersSeeder     # synthetic staff: reception@, doctor@, nurse@, lab@, senior.lab@, pharmacy@, billing@, admin@example.test
```

Demo passwords are random on every run and printed once to the console. In production run only `permissions:sync` and `db:seed --class=BranchSeeder`.

## Test helpers

```php
User::factory()->withRoles('lab_technician', 'senior_lab_technician')->inBranch($branch)->create();
User::factory()->withRoles('admin')->inactive()->create();
```

`withRoles` syncs the role rows on demand. `inBranch()` with no argument uses or creates BR1.
