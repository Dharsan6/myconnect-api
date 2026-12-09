<?php

namespace App\Enums;

enum InteractionType: string
{
    case Call = 'call';
    case Note = 'note';
    case FollowUp = 'follow_up';
    case StatusChange = 'status_change';
}
