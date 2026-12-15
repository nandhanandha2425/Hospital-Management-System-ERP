<?php

namespace App\Services\Rbac;

use Illuminate\Auth\Access\AuthorizationException;

/** Thrown when a write would put a record outside the user's branches (renders as 403). */
class BranchScopeViolation extends AuthorizationException {}
