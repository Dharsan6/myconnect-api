<?php

namespace App\Enums;

enum LeadStatus: string
{
    case New = 'new';
    case Contacted = 'contacted';
    case Interested = 'interested';
    case CallbackPending = 'callback_pending';
    case Converted = 'converted';
    case NotInterested = 'not_interested';
    case WrongNumber = 'wrong_number';
}
