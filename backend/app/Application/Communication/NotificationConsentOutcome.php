<?php

declare(strict_types=1);

namespace App\Application\Communication;

enum NotificationConsentOutcome: string
{
    case ValidConsent = 'valid_consent';
    case NoConsent = 'no_consent';
    case Withdrawn = 'withdrawn';
    case Expired = 'expired';
    case ScopeMismatch = 'scope_mismatch';
    case Indeterminate = 'indeterminate';
    case NotRequired = 'not_required';
}
