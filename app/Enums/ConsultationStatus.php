<?php

namespace App\Enums;

/** Stored as a plain string column (portable: no DB enum type). */
enum ConsultationStatus: string
{
    case Draft = 'draft';
    case Signed = 'signed';
}
