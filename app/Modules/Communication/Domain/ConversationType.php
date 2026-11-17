<?php

declare(strict_types=1);

namespace App\Modules\Communication\Domain;

enum ConversationType: string
{
    case Direct = 'direct';
    case Group = 'group';
    case Household = 'household';
}
