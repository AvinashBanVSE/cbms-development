<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

/** Registered common work contracts from Group 13; no kind owns a separate lifecycle. */
enum GovernanceWorkKind: string
{
    case ScopedExport = 'scoped_export';
    case Archival = 'archival';
    case ArchiveProviderMigration = 'archive_provider_migration';
    case RetrievalOrRestore = 'retrieval_or_restore';
    case BackupOrDisasterRecovery = 'backup_or_disaster_recovery';
    case OperationalCopyRemoval = 'operational_copy_removal';
    case PermanentDisposal = 'permanent_disposal';
}
