<?php

declare(strict_types=1);

namespace App\Application\Communication;

/** Stable, deduplicated recipient identities and the exact source capability used to resolve them. */
final readonly class NotificationRecipientSelection
{
    /** @param list<NotificationRecipientCandidate> $recipients */
    public function __construct(
        public string $capability,
        public string $purpose,
        public string $contextReference,
        public array $recipients,
    ) {}
}
