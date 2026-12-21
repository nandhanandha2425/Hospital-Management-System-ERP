<?php

/*
|--------------------------------------------------------------------------
| Roles and permissions: the single source of truth
|--------------------------------------------------------------------------
|
| Enforcement reads THIS file at runtime (User::hasPermission, the Gates and
| BasePolicy). The roles/permissions tables are a mirror kept current by
| `php artisan permissions:sync`; they hold role assignments and make
| reporting queries possible, but they never grant anything on their own.
|
| - `permissions`: every `module.action` name the app knows. A Gate is
|   defined for each one, so `->middleware('can:patients.create')` works.
| - `roles`: the 7 login roles. A user may hold several; permissions add up.
| - `bundles`: extra permission grants assignable on top of a base role
|   (`requires`). They are NOT login roles and grant nothing unless the user
|   also holds the required role.
|
| Changing a role's permissions is a security change: update the exact
| matrix in tests/Feature/Rbac/PermissionMatrixTest.php in the same commit.
|
*/

return [

    'permissions' => [
        // Patients
        'patients.view' => 'View patient records',
        'patients.create' => 'Register patients',
        'patients.edit' => 'Edit patient demographics',
        'patients.merge' => 'Merge duplicate patient records',
        'patients.portal.verify' => 'Confirm online sign-ups that resemble an existing record',

        // Appointments / OPD front desk
        'appointments.view' => 'View appointments',
        'appointments.create' => 'Book appointments and walk-ins',
        'appointments.edit' => 'Reschedule appointments',
        'appointments.cancel' => 'Cancel appointments',
        'appointments.checkin' => 'Check patients in',

        // Queue
        'queue.view' => 'View OPD queues',
        'queue.manage' => 'Reorder and manage OPD queues',

        // Vitals
        'vitals.view' => 'View vitals',
        'vitals.create' => 'Record vitals',
        'vitals.edit' => 'Correct vitals',

        // Consultations
        'consultations.view' => 'View consultation notes',
        'consultations.create' => 'Start consultations',
        'consultations.edit' => 'Edit draft consultation notes',
        'consultations.sign' => 'Sign consultation notes',

        // Prescriptions
        'prescriptions.view' => 'View prescriptions',
        'prescriptions.create' => 'Write prescriptions',
        'prescriptions.edit' => 'Edit prescriptions',
        'prescriptions.cancel' => 'Cancel prescriptions',
        'prescriptions.dispense' => 'Dispense prescriptions',

        // Laboratory
        'lab.orders.view' => 'View lab orders',
        'lab.orders.create' => 'Order lab tests',
        'lab.orders.cancel' => 'Cancel lab orders',
        'lab.samples.collect' => 'Collect lab samples',
        'lab.samples.receive' => 'Receive or reject lab samples',
        'lab.results.view' => 'View lab results',
        'lab.results.enter' => 'Enter lab results',
        'lab.results.approve' => 'Approve lab results (never one you entered)',
        'lab.results.release' => 'Release approved lab results to the patient portal',
        'lab.results.coverage.manage' => 'Assign temporary patient release coverage for a lab order',

        // Pharmacy
        'pharmacy.stock.view' => 'View pharmacy stock',
        'pharmacy.stock.manage' => 'Receive and manage pharmacy stock',
        'pharmacy.stock.adjust' => 'Adjust pharmacy stock (write-offs, corrections)',

        // Billing
        'billing.invoices.view' => 'View invoices',
        'billing.invoices.create' => 'Create invoices',
        'billing.invoices.edit' => 'Edit invoices',
        'billing.payments.create' => 'Record payments',
        'billing.refunds.request' => 'Request refunds',
        'billing.refunds.approve' => 'Approve refunds (never one you requested)',
        'billing.prices.manage' => 'Manage the price list',

        // In-patient department
        'ipd.view' => 'View in-patients',
        'ipd.admit' => 'Admit patients',
        'ipd.beds.manage' => 'Manage beds',
        'ipd.transfer' => 'Transfer in-patients',
        'ipd.discharge' => 'Discharge patients',

        // Administration
        'users.manage' => 'Manage staff accounts, roles and branches',
        'audit.view' => 'View the audit trail',
        'reports.view' => 'View all daily reports',
        'reports.payments.view' => 'View the daily payments and refunds report',
    ],

    'roles' => [
        'receptionist' => [
            'label' => 'Receptionist',
            'home' => 'dashboard.reception',
            'permissions' => [
                'patients.view', 'patients.create', 'patients.edit', 'patients.portal.verify',
                'appointments.view', 'appointments.create', 'appointments.edit', 'appointments.cancel', 'appointments.checkin',
                'queue.view', 'queue.manage',
                'vitals.view', 'vitals.create', 'vitals.edit',
                'ipd.view', 'ipd.admit',
            ],
        ],

        'doctor' => [
            'label' => 'Doctor',
            'home' => 'dashboard.doctor',
            'permissions' => [
                'patients.view',
                'appointments.view',
                'queue.view',
                'vitals.view',
                'consultations.view', 'consultations.create', 'consultations.edit', 'consultations.sign',
                'prescriptions.view', 'prescriptions.create', 'prescriptions.edit', 'prescriptions.cancel',
                'lab.orders.view', 'lab.orders.create', 'lab.orders.cancel',
                'lab.results.view', 'lab.results.release',
                'ipd.view', 'ipd.admit', 'ipd.discharge',
            ],
        ],

        'nurse' => [
            'label' => 'Nurse',
            'home' => 'dashboard.nurse',
            'permissions' => [
                'patients.view',
                'appointments.view',
                'queue.view',
                'vitals.view', 'vitals.create', 'vitals.edit',
                'consultations.view',
                'lab.orders.view', 'lab.samples.collect',
                'ipd.view', 'ipd.beds.manage', 'ipd.transfer',
            ],
        ],

        'lab_technician' => [
            'label' => 'Lab technician',
            'home' => 'dashboard.lab',
            'permissions' => [
                'patients.view', // limited view: the patients module must show lab staff identifiers only
                'lab.orders.view',
                'lab.samples.collect', 'lab.samples.receive',
                'lab.results.view', 'lab.results.enter',
            ],
        ],

        'pharmacist' => [
            'label' => 'Pharmacist',
            'home' => 'dashboard.pharmacy',
            'permissions' => [
                'patients.view',
                'prescriptions.view', 'prescriptions.dispense',
                'pharmacy.stock.view', 'pharmacy.stock.manage',
            ],
        ],

        'billing' => [
            'label' => 'Billing',
            'home' => 'dashboard.billing',
            'permissions' => [
                'patients.view',
                'appointments.view',
                'billing.invoices.view', 'billing.invoices.create', 'billing.invoices.edit',
                'billing.payments.create',
                'billing.refunds.request',
                'reports.payments.view',
            ],
        ],

        'admin' => [
            'label' => 'Administrator',
            'home' => 'dashboard.admin',
            'permissions' => [
                'users.manage', 'lab.results.coverage.manage',
                'audit.view',
                'reports.view', 'reports.payments.view',
                'billing.refunds.approve', 'billing.prices.manage',
                'patients.view', 'patients.merge',
                'ipd.view',
            ],
        ],
    ],

    'bundles' => [
        'senior_lab_technician' => [
            'label' => 'Senior lab technician',
            'requires' => 'lab_technician',
            'permissions' => ['lab.results.approve'],
        ],

        'head_pharmacist' => [
            'label' => 'Head pharmacist',
            'requires' => 'pharmacist',
            'permissions' => ['pharmacy.stock.adjust'],
        ],
    ],

    // Roles whose holders must use 2FA (enforcement is a later phase).
    'two_factor_roles' => ['doctor', 'billing', 'admin'],

];
