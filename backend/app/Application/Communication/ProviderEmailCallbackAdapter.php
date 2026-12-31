<?php

declare(strict_types=1);

namespace App\Application\Communication;

/** Provider-specific authenticity and schema boundary; no callback is trusted from metadata alone. */
interface ProviderEmailCallbackAdapter
{
    public function identity(): string;

    public function version(): int;

    public function authenticateAndInterpret(ProviderEmailCallbackRequest $request): AuthenticatedProviderCallbackEvidence;
}
