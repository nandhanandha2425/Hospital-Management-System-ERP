<?php

namespace App\Enums;

/** Stored as a plain string column (portable: no DB enum type). */
enum StockMovementType: string
{
    case Receipt = 'receipt';
    case Dispense = 'dispense';
    case Adjustment = 'adjustment';
    case WriteOff = 'write_off';
}
