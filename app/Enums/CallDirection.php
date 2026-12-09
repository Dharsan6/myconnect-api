<?php

namespace App\Enums;

enum CallDirection: string
{
    case Outbound = 'outbound';
    case Inbound = 'inbound';
}
