<?php

namespace App\Enums;

/** Stored as a plain string column (portable: no DB enum type). */
enum VisitType: string
{
    case New = 'new';
    case FollowUp = 'follow_up';
}
