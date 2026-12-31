<?php

declare(strict_types=1);

namespace App\Application\Configuration\ReferenceData;

use App\Shared\DataGovernance\DataElement;
use App\Shared\DataGovernance\DataElementRegistry;

/** GF-06A semantic data classification; Foundation registry wiring is a shared integration handoff. */
final class ReferenceDataActivationDataElements
{
    public static function register(DataElementRegistry $registry): void
    {
        foreach ([
            'platform_reference_data_import_batches' => [
                'id' => 'normal', 'dataset' => 'normal', 'version' => 'normal', 'source_reference' => 'sensitive',
                'source_digest' => 'normal', 'batch_digest' => 'normal', 'batch_snapshot' => 'normal', 'state' => 'normal',
                'staged_at' => 'sensitive', 'actor_reference' => 'sensitive', 'reason' => 'sensitive',
            ],
            'platform_reference_data_activations' => [
                'id' => 'normal', 'dataset' => 'normal', 'version' => 'normal', 'batch_reference' => 'normal',
                'previous_version' => 'normal', 'request_key' => 'sensitive', 'request_fingerprint' => 'sensitive',
                'actor_reference' => 'sensitive', 'reason' => 'sensitive', 'activated_at' => 'sensitive',
            ],
            'platform_reference_data_active_versions' => [
                'dataset' => 'normal', 'version' => 'normal', 'activation_reference' => 'sensitive', 'activated_at' => 'normal',
            ],
        ] as $resource => $fields) {
            $registry->registerResource($resource, 'normal', source: 'GF-06A reference-data activation');
            foreach ($fields as $field => $classification) {
                $registry->register(new DataElement(
                    resource: $resource,
                    field: $field,
                    baseline: $classification,
                    identity: 'foundation.'.str_replace('_', '-', $resource).'.'.str_replace('_', '-', $field),
                    source: 'GF-06A reference-data import and activation',
                    use: 'reference-data version, provenance and activation evidence '.$resource.'.'.$field,
                ));
            }
        }
    }
}
