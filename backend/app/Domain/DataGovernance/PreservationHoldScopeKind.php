<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

enum PreservationHoldScopeKind: string
{
    case Record = 'record';
    case RecordSet = 'record_set';
    case Subject = 'subject';
    case RecordType = 'record_type';
    case Context = 'context';
    case DateRange = 'date_range';
    case AuthorizedCase = 'authorized_case';
}
