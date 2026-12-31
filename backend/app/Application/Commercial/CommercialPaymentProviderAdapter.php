<?php

declare(strict_types=1);

namespace App\Application\Commercial;

/** Provider boundary; null means the remote outcome is not yet authoritative. */
interface CommercialPaymentProviderAdapter
{
    public function methodReference(): string;

    public function submit(CommercialPaymentOutcomeBinding $binding): ?CommercialPaymentOutcomeEvidence;
}
