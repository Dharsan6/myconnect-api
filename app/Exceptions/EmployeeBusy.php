<?php

namespace App\Exceptions;

use RuntimeException;

class EmployeeBusy extends RuntimeException
{
    public function __construct(
        string $message = 'Employee already has an active call.',
    ) {
        parent::__construct($message);
    }
}
