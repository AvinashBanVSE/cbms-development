<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

/** Registered anchor families; an unknown anchor never falls back to now. */
enum RetentionAnchor: string
{
    case CreationOrRecording = 'creation_or_recording';
    case EffectiveEnd = 'effective_end';
    case VerifiedCompletion = 'verified_completion';
    case LastEligibleActivity = 'last_eligible_activity';
    case AccountTermination = 'account_termination';
    case BusinessClosure = 'business_closure';
    case OtherApprovedEvent = 'other_approved_event';
}
