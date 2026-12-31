<?php

declare(strict_types=1);

namespace App\Domain\BusinessRelationships;

enum BusinessMappingAction: string
{
    case Accept = 'accept';
    case Reject = 'reject';
    case Withdraw = 'withdraw';
    case Expire = 'expire';
    case Deactivate = 'deactivate';
    case Reactivate = 'reactivate';
    case Terminate = 'terminate';
}
