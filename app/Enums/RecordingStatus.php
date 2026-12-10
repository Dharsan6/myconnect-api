<?php

namespace App\Enums;

enum RecordingStatus: string
{
    case Pending = 'pending';
    case Stored = 'stored';
    case Failed = 'failed';
}
