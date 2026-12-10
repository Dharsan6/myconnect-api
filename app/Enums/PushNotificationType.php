<?php

namespace App\Enums;

enum PushNotificationType: string
{
    case LeadAssigned = 'lead_assigned';
    case FollowUpDue = 'follow_up_due';
    case MissedCall = 'missed_call';
    case PendingOutcome = 'pending_outcome';
    case InboundCall = 'inbound_call';
}
