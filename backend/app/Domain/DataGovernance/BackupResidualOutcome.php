<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

/** Group 13 13.10.R21 factual outcomes; values are not interchangeable. */
enum BackupResidualOutcome: string
{
    case OPERATIONALLY_REMOVED = 'operationally_removed';
    case ACCESS_SUPPRESSED = 'access_suppressed';
    case AWAITING_EXTERNAL_VERIFICATION = 'awaiting_external_verification';
    case BACKUP_RESIDUAL_PENDING = 'backup_residual_pending';
    case PARTIALLY_DISPOSED = 'partially_disposed';
    case VERIFIED_DISPOSED_WITHIN_DEFINED_SCOPE = 'verified_disposed_within_defined_scope';
}
