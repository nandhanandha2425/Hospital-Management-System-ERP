<?php

namespace App\Enums;

/** Stored as a plain string column (portable: no DB enum type). */
enum Gender: string
{
    case Male = 'male';
    case Female = 'female';
    case Other = 'other';
}
