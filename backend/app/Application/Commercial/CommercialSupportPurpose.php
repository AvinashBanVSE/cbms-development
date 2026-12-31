<?php

declare(strict_types=1);

namespace App\Application\Commercial;

/** SUP.R040 purpose categories, never permissions or new session types. */
enum CommercialSupportPurpose
{
    case Ordinary;
    case Intake;
    case Activation;
    case ContractSupport;
    case Billing;
    case Renewal;
    case Security;
    case Restoration;
    case DataGovernance;
    case Closure;
    case RemainingObligation;
    case Complaint;
    case Historical;
    case Financial;
    case Recovery;
    case Setup;
    case Verification;
}
