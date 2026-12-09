<?php

namespace App\Enums;

enum CallInitiationState: string
{
    case Pending = 'pending';
    case Claiming = 'claiming';
    case Initiated = 'initiated';
    case Ambiguous = 'ambiguous';
    case Failed = 'failed';
}
