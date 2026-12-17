<?php

namespace App\Enums;

enum LabFlag: string
{
    case Normal = 'normal';
    case Low = 'low';
    case High = 'high';
    case CriticalLow = 'critical_low';
    case CriticalHigh = 'critical_high';
    case Abnormal = 'abnormal'; // non-numeric result outside the expected text
}
