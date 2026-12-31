<?php

declare(strict_types=1);

namespace App\Application\Communication;

/** Reads exact scope and membership evidence from the owning authoritative source. */
interface NotificationPolicyApplicabilityEvidenceReader
{
    public function forPolicyOccurrence(
        NotificationPolicyRuntimeSelection $policy,
        NotificationEventOccurrence $occurrence,
    ): ?NotificationPolicyApplicabilityEvidence;
}
