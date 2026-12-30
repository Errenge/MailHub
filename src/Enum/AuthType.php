<?php

declare(strict_types=1);

namespace App\Enum;

enum AuthType: string
{
    case Password = 'password';
    case OAuth2 = 'oauth2';
}
