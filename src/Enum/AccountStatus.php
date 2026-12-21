<?php

declare(strict_types=1);

namespace App\Enum;

enum AccountStatus: string
{
    case Connected = 'connected';
    case Disconnected = 'disconnected';
    case Error = 'error';
}
