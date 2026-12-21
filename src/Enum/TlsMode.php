<?php

declare(strict_types=1);

namespace App\Enum;

enum TlsMode: string
{
    case Implicit = 'implicit';
    case Starttls = 'starttls';
}
