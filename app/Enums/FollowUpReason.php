<?php

namespace App\Enums;

enum FollowUpReason: string
{
    case CallbackRequested = 'callback_requested';
    case MissedCall = 'missed_call';
    case Scheduled = 'scheduled';
    case Manual = 'manual';
}
