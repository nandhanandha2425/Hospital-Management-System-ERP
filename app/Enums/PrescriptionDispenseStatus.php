<?php

namespace App\Enums;

/** Derived from dispensing_items, never stored (docs/phase3-contract.md). */
enum PrescriptionDispenseStatus: string
{
    case None = 'none';
    case Partial = 'partial';
    case Complete = 'complete';
}
