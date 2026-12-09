<?php

namespace App\Enums;

enum FollowUpQueue: string
{
    case Branch = 'branch';
    case Organization = 'organization';
}
