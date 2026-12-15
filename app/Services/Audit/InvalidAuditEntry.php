<?php

namespace App\Services\Audit;

use InvalidArgumentException;

/** Thrown when a caller tries to audit a malformed action or PII metadata. */
final class InvalidAuditEntry extends InvalidArgumentException {}
