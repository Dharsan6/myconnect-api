<?php

namespace App\Enums;

enum CallStatus: string
{
    case Reserved = 'reserved';
    case Connecting = 'connecting';
    case Answered = 'answered';
    case Busy = 'busy';
    case Unanswered = 'unanswered';
    case Failed = 'failed';
    case Ended = 'ended';
}
