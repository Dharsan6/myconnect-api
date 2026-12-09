<?php

namespace App\Enums;

enum Disposition: string
{
    case Interested = 'interested';
    case NotInterested = 'not_interested';
    case Converted = 'converted';
    case WrongNumber = 'wrong_number';
    case CallbackRequested = 'callback_requested';
}
