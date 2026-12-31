<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Shared\Identity\CanonicalIdentifier;

final readonly class SupportAttachmentUploadResult
{
    public function __construct(
        public CanonicalIdentifier $attachment,
        public SupportAttachmentState $state,
        public int $revision,
        public ?int $storageVersion,
        public CanonicalIdentifier $scanEvidence,
    ) {}
}
