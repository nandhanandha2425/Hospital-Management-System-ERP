<?php

use App\Providers\AppServiceProvider;
use App\Providers\AuditServiceProvider;
use App\Providers\PatientPortalServiceProvider;
use App\Providers\RbacServiceProvider;

return [
    AppServiceProvider::class,
    AuditServiceProvider::class,
    PatientPortalServiceProvider::class,
    RbacServiceProvider::class,
];
