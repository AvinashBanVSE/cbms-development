<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

enum ArchiveRestoreMode: string
{
    case IsolatedInspection = 'isolated_inspection';
    case MissingRepresentationRecovery = 'missing_representation_recovery';
    case ApprovedContinuityReconstruction = 'approved_continuity_reconstruction';
}
