<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Database\DatabaseRow;
use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Reads only an Active catalogue's exact current Published contract under the owning transaction. */
final readonly class DatabaseNotificationPolicyChannelBindingResolver implements NotificationPolicyChannelBindingResolver
{
    public function current(CanonicalIdentifier $catalogue): NotificationPolicyChannelBinding
    {
        if (DB::transactionLevel() < 1) {
            throw new InvalidArgumentException('Notification policy channel selection requires its owning transaction.');
        }
        $catalogueRow = DB::table('communication_channel_catalogues')->where('id', $catalogue->value)
            ->lock('for share')->first(['id', 'channel', 'state']);
        if ($catalogueRow === null || DatabaseRow::string($catalogueRow, 'state') !== ChannelCatalogueState::Active->value) {
            throw new InvalidArgumentException('Active notification policy channel catalogue is unavailable.');
        }

        $effective = DB::table('communication_channel_effective_contracts')->where('catalogue_id', $catalogue->value)
            ->lock('for share')->first(['contract_version_id', 'contract_revision', 'generation']);
        if ($effective === null || DatabaseRow::integer($effective, 'generation') < 1) {
            throw new InvalidArgumentException('Effective notification policy channel contract is unavailable.');
        }
        $contract = DB::table('communication_channel_contract_versions')
            ->where('id', DatabaseRow::string($effective, 'contract_version_id'))
            ->where('catalogue_id', $catalogue->value)->lock('for share')
            ->first(['revision', 'state']);
        if ($contract === null || DatabaseRow::integer($contract, 'revision') !== DatabaseRow::integer($effective, 'contract_revision')
            || DatabaseRow::string($contract, 'state') !== ChannelContractVersionState::Published->value) {
            throw new InvalidArgumentException('Published notification policy channel contract is unavailable.');
        }
        $channel = DatabaseRow::string($catalogueRow, 'channel');
        if (ProviderChannel::tryFrom($channel) === null) {
            throw new InvalidArgumentException('Registered notification policy channel is unavailable.');
        }

        return new NotificationPolicyChannelBinding(
            $catalogue,
            $channel,
            CanonicalIdentifier::fromString(DatabaseRow::string($effective, 'contract_version_id')),
            DatabaseRow::integer($effective, 'contract_revision'),
            DatabaseRow::integer($effective, 'generation'),
        );
    }
}
