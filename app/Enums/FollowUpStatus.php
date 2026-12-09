<?php

namespace App\Enums;

enum FollowUpStatus: string
{
    case Scheduled = 'scheduled';
    case Overdue = 'overdue';
    case Completed = 'completed';
    case Rescheduled = 'rescheduled';
}
