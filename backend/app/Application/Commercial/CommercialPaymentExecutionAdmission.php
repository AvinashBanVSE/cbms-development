<?php

declare(strict_types=1);

namespace App\Application\Commercial;

/** Application-owned gate for current invoice and collection eligibility. */
interface CommercialPaymentExecutionAdmission
{
    public function assertEligible(CommercialPaymentOutcomeBinding $binding): void;
}
