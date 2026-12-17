<?php

namespace App\Enums;

enum LabResultStatus: string
{
    case Entered = 'entered';       // awaiting a second person's approval
    case Approved = 'approved';     // visible to clinicians; immutable
    case Returned = 'returned';     // sent back by the approver with a reason
    case Superseded = 'superseded'; // replaced by a corrected version; kept for history
}
