<?php

namespace App\Enums;

enum Availability: string
{
    case Available = 'available';
    case Unavailable = 'unavailable';
    case OnACall = 'on_a_call';
}
