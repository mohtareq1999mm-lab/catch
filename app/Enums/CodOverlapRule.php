<?php

declare(strict_types=1);

namespace App\Enums;

enum CodOverlapRule: string
{
    case FLAG = 'flag';
    case REJECT = 'reject';
}
