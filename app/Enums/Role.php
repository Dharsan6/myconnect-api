<?php

namespace App\Enums;

enum Role: string
{
    case SuperAdmin = 'super_admin';
    case BranchAdmin = 'branch_admin';
    case TeamLeader = 'team_leader';
    case Employee = 'employee';
}
