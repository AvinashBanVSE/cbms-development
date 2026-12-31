<?php

declare(strict_types=1);

namespace App\Application\Communication;

interface NotificationConsentFactStore
{
    /** Record evidence idempotently by exact account, source and evidence reference. */
    public function append(NotificationConsentFact $fact): void;

    /** @return list<NotificationConsentFact> */
    public function forScope(NotificationConsentScope $scope): array;
}
