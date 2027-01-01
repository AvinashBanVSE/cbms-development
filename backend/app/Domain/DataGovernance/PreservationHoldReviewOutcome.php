<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

enum PreservationHoldReviewOutcome: string
{
    case ConfirmedActive = 'confirmed_active';
    case EscalationRequired = 'escalation_required';
}
