<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Identity\CanonicalIdentifier;

/** Reads only occurrences whose exact historical event contract registers the supplied consumer. */
interface NotificationEventOccurrenceReader
{
    public function forRegisteredConsumer(
        CanonicalIdentifier $occurrence,
        string $consumerReference,
    ): NotificationEventOccurrence;
}
