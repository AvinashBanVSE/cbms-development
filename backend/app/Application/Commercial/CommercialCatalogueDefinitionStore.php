<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/**
 * Persists development-controlled commercial catalogue identities and
 * immutable version history. Configured values are stored only when explicitly
 * supplied in an authorized version; registration does not infer or grant
 * permissions, scopes, capacity or usage.
 */
final class CommercialCatalogueDefinitionStore
{
    public function __construct(private readonly AuthorityChangeGuard $authority) {}

    public function registerDraft(
        CommercialCatalogueDefinition $definition,
        CanonicalIdentifier $actor,
        string $reason,
    ): CanonicalIdentifier {
        return DB::transaction(function () use ($definition, $actor, $reason): CanonicalIdentifier {
            $this->requireReason($reason);
            SecurityChangeFence::acquire();
            $this->lockIdentity($definition->recordType, $definition->stableReference);
            $existing = DB::table('commercial_catalogues')
                ->where('record_type', $definition->recordType->value)
                ->where('stable_reference', $definition->stableReference)
                ->first();
            if ($existing !== null) {
                $version = DB::table('commercial_catalogue_versions')->where('catalogue_id', $existing->id)
                    ->where('version', $definition->version)->first();
                if ($version !== null && $version->definition === $definition->canonicalJson()
                    && $version->state === CommercialCatalogueVersionState::Draft->value) {
                    $versionId = $this->stringValue($this->rowValue($version, 'id'),
                        'Commercial catalogue version identity');
                    $after = $this->versionSnapshot($existing, $versionId, $definition,
                        CommercialCatalogueVersionState::Draft,
                        $this->integerValue($this->rowValue($version, 'revision')));
                    $this->authority->verify('commercial_catalogues.register', $actor, [], $after, $reason);

                    return CanonicalIdentifier::fromString($versionId);
                }
                throw new InvalidArgumentException('Commercial catalogue definition already exists or conflicts.');
            }
            if ($definition->recordType === CommercialCatalogueRecordType::BasePlanFamily) {
                $this->lockBasePlanFamilies();
                $family = CommercialBasePlanFamilyDefinition::fromArray($definition->definition)->family;
                $alreadyRegistered = DB::table('commercial_catalogue_versions as versions')
                    ->join('commercial_catalogues as catalogues', 'catalogues.id', '=', 'versions.catalogue_id')
                    ->where('catalogues.record_type', CommercialCatalogueRecordType::BasePlanFamily->value)
                    ->whereRaw("versions.definition->>'family' = ?", [$family->value])
                    ->exists();
                if ($alreadyRegistered) {
                    throw new InvalidArgumentException('The commercial base-plan family is already registered.');
                }
            }
            if ($definition->version !== 1) {
                throw new InvalidArgumentException('The first commercial catalogue version must be 1.');
            }

            return $this->insertNewCatalogue($definition, $actor, $reason);
        }, 3);
    }

    /** @param array<array-key,mixed> $definition */
    public function registerNextDraftVersion(
        CommercialCatalogueRecordType $recordType,
        string $stableReference,
        array $definition,
        CanonicalIdentifier $actor,
        string $reason,
    ): CanonicalIdentifier {
        return DB::transaction(function () use ($recordType, $stableReference, $definition, $actor, $reason): CanonicalIdentifier {
            $this->requireReason($reason);
            SecurityChangeFence::acquire();
            $this->lockIdentity($recordType, $stableReference);
            $catalogue = DB::table('commercial_catalogues')
                ->where('record_type', $recordType->value)->where('stable_reference', $stableReference)
                ->lockForUpdate()->first();
            if ($catalogue === null || ! CommercialCatalogueRecordState::from(
                $this->stringValue($this->rowValue($catalogue, 'state'), 'Commercial catalogue state'),
            )->allowsVersionChange()) {
                throw new InvalidArgumentException('Commercial catalogue is unavailable for a new version.');
            }
            $catalogueId = $this->stringValue($this->rowValue($catalogue, 'id'), 'Commercial catalogue identity');
            $latest = DB::table('commercial_catalogue_versions')->where('catalogue_id', $catalogueId)->max('version');
            $version = $this->integerValue($latest) + 1;
            $contract = new CommercialCatalogueDefinition($recordType, $stableReference, $version, $definition);
            $latestVersion = DB::table('commercial_catalogue_versions')->where('catalogue_id', $catalogueId)
                ->orderByDesc('version')->first();
            if ($latestVersion === null) {
                throw new InvalidArgumentException('Commercial catalogue version is unavailable.');
            }
            $this->assertStableDefinitionIdentity($recordType, $this->decode(
                $this->stringValue($this->rowValue($latestVersion, 'definition'), 'Commercial catalogue definition'),
            ), $contract->definition);
            $id = CanonicalIdentifier::generate();
            $after = $this->versionSnapshot($catalogueId, $id->value, $contract, CommercialCatalogueVersionState::Draft);
            $this->authority->verify('commercial_catalogue_versions.create', $actor, [], $after, $reason);
            DB::table('commercial_catalogue_versions')->insert([
                'id' => $id->value, 'catalogue_id' => $catalogueId, 'version' => $version, 'revision' => 1,
                'state' => CommercialCatalogueVersionState::Draft->value, 'definition' => $contract->canonicalJson(),
                'actor_reference' => $actor->value, 'reason' => $reason, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->history($catalogueId, $id->value, 1, 'version_created', null,
                CommercialCatalogueVersionState::Draft, $actor, $reason, $after);

            return $id;
        }, 3);
    }

    public function copyDraft(
        CanonicalIdentifier $sourceCatalogue,
        string $newStableReference,
        CanonicalIdentifier $actor,
        string $reason,
    ): CanonicalIdentifier {
        return DB::transaction(function () use ($sourceCatalogue, $newStableReference, $actor, $reason): CanonicalIdentifier {
            $this->requireReason($reason);
            SecurityChangeFence::acquire();
            $source = DB::table('commercial_catalogues')->where('id', $sourceCatalogue->value)->lockForUpdate()->first();
            if ($source === null) {
                throw new InvalidArgumentException('Commercial catalogue source is unavailable for copying.');
            }
            $recordType = CommercialCatalogueRecordType::from($this->stringValue(
                $this->rowValue($source, 'record_type'), 'Commercial catalogue record type',
            ));
            if ($recordType === CommercialCatalogueRecordType::BasePlanFamily) {
                throw new InvalidArgumentException('Commercial base-plan families cannot be copied.');
            }
            $sourceId = $this->stringValue($this->rowValue($source, 'id'), 'Commercial catalogue identity');
            $sourceReference = $this->stringValue($this->rowValue($source, 'stable_reference'),
                'Commercial catalogue reference');
            $latest = DB::table('commercial_catalogue_versions')->where('catalogue_id', $sourceId)
                ->orderByDesc('version')->first();
            if ($latest === null) {
                throw new InvalidArgumentException('Commercial catalogue source version is unavailable for copying.');
            }
            $this->lockIdentity($recordType, $newStableReference);
            if (DB::table('commercial_catalogues')->where('record_type', $recordType->value)
                ->where('stable_reference', $newStableReference)->exists()) {
                throw new InvalidArgumentException('Commercial catalogue copy identity already exists.');
            }
            $definition = new CommercialCatalogueDefinition($recordType, $newStableReference, 1,
                $this->decode($this->stringValue($this->rowValue($latest, 'definition'),
                    'Commercial catalogue source definition')));

            return $this->insertNewCatalogue($definition, $actor, $reason, 'commercial_catalogues.copy');
        }, 3);
    }

    /** @param array<array-key,mixed> $definition */
    public function editDraftVersion(
        CanonicalIdentifier $versionId,
        int $expectedRevision,
        array $definition,
        CanonicalIdentifier $actor,
        string $reason,
    ): int {
        return DB::transaction(function () use ($versionId, $expectedRevision, $definition, $actor, $reason): int {
            $this->requireReason($reason);
            SecurityChangeFence::acquire();
            $row = DB::table('commercial_catalogue_versions')->where('id', $versionId->value)->lockForUpdate()->first();
            if ($row === null || $this->integerValue($this->rowValue($row, 'revision')) !== $expectedRevision
                || CommercialCatalogueVersionState::from(
                    $this->stringValue($this->rowValue($row, 'state'), 'Commercial catalogue version state'),
                ) !== CommercialCatalogueVersionState::Draft) {
                throw new InvalidArgumentException('Commercial catalogue version is unavailable for editing.');
            }
            $rowCatalogueId = $this->stringValue($this->rowValue($row, 'catalogue_id'), 'Commercial catalogue identity');
            $catalogue = DB::table('commercial_catalogues')->where('id', $rowCatalogueId)->lockForUpdate()->first();
            if ($catalogue === null || ! CommercialCatalogueRecordState::from(
                $this->stringValue($this->rowValue($catalogue, 'state'), 'Commercial catalogue state'),
            )->allowsVersionChange()) {
                throw new InvalidArgumentException('Commercial catalogue is unavailable for editing.');
            }
            $catalogueId = $this->stringValue($this->rowValue($catalogue, 'id'), 'Commercial catalogue identity');
            $catalogueReference = $this->stringValue($this->rowValue($catalogue, 'stable_reference'),
                'Commercial catalogue reference');
            $rowId = $this->stringValue($this->rowValue($row, 'id'), 'Commercial catalogue version identity');
            $rowVersion = $this->integerValue($this->rowValue($row, 'version'));
            $rowState = $this->stringValue($this->rowValue($row, 'state'), 'Commercial catalogue version state');
            $rowDefinition = $this->stringValue($this->rowValue($row, 'definition'), 'Commercial catalogue definition');
            $contract = new CommercialCatalogueDefinition(
                CommercialCatalogueRecordType::from($this->stringValue($this->rowValue($catalogue, 'record_type'),
                    'Commercial catalogue record type')),
                $catalogueReference, $rowVersion, $definition,
            );
            $this->assertStableDefinitionIdentity($contract->recordType, $this->decode($rowDefinition), $contract->definition);
            $next = $expectedRevision + 1;
            $after = $this->versionSnapshot($catalogueId, $rowId, $contract, CommercialCatalogueVersionState::Draft, $next);
            $before = $this->decodeSnapshot($rowDefinition, $row);
            $this->authority->verify('commercial_catalogue_versions.edit_draft', $actor, $before, $after, $reason);
            DB::table('commercial_catalogue_versions')->where('id', $rowId)->update([
                'revision' => $next, 'definition' => $contract->canonicalJson(),
                'actor_reference' => $actor->value, 'reason' => $reason, 'updated_at' => now(),
            ]);
            $this->history($catalogueId, $rowId, $next, 'version_edited',
                CommercialCatalogueVersionState::from($rowState),
                CommercialCatalogueVersionState::Draft, $actor, $reason, $after);

            return $next;
        }, 3);
    }

    public function transitionVersion(
        CanonicalIdentifier $versionId,
        int $expectedRevision,
        CommercialCatalogueVersionState $target,
        CanonicalIdentifier $actor,
        string $reason,
    ): int {
        return DB::transaction(function () use ($versionId, $expectedRevision, $target, $actor, $reason): int {
            $this->requireReason($reason);
            SecurityChangeFence::acquire();
            $row = DB::table('commercial_catalogue_versions')->where('id', $versionId->value)->lockForUpdate()->first();
            if ($row === null || $this->integerValue($this->rowValue($row, 'revision')) !== $expectedRevision) {
                throw new InvalidArgumentException('Commercial catalogue version is unavailable for transition.');
            }
            $from = CommercialCatalogueVersionState::from(
                $this->stringValue($this->rowValue($row, 'state'), 'Commercial catalogue version state'),
            );
            if (! $from->allowsTransitionTo($target)) {
                throw new InvalidArgumentException('Commercial catalogue version transition is unavailable.');
            }
            $catalogueId = $this->stringValue($this->rowValue($row, 'catalogue_id'), 'Commercial catalogue identity');
            $catalogue = DB::table('commercial_catalogues')->where('id', $catalogueId)->lockForUpdate()->first();
            if ($catalogue === null) {
                throw new InvalidArgumentException('Commercial catalogue is unavailable for transition.');
            }
            if (CommercialCatalogueRecordState::from(
                $this->stringValue($this->rowValue($catalogue, 'state'), 'Commercial catalogue state'),
            ) === CommercialCatalogueRecordState::Archived) {
                throw new InvalidArgumentException('Archived commercial catalogue versions cannot transition.');
            }
            $definition = $this->definition($catalogue, $row);
            if ($target === CommercialCatalogueVersionState::Published
                && $definition->recordType === CommercialCatalogueRecordType::PriceBook) {
                $this->assertPriceBookProductExists($definition);
            }
            if ($target === CommercialCatalogueVersionState::Published
                && $definition->recordType === CommercialCatalogueRecordType::Product) {
                $this->assertProductReferencesExist($definition, $this->stringValue(
                    $this->rowValue($catalogue, 'stable_reference'), 'Commercial product reference',
                ));
            }
            if ($target === CommercialCatalogueVersionState::Published
                && $definition->recordType === CommercialCatalogueRecordType::AddonType) {
                $this->assertAddonReferences($definition);
            }
            if ($target === CommercialCatalogueVersionState::Published
                && $definition->recordType === CommercialCatalogueRecordType::Module) {
                $this->assertModuleDependencies($definition, $this->stringValue(
                    $this->rowValue($catalogue, 'stable_reference'), 'Commercial module reference',
                ));
            }
            if ($target === CommercialCatalogueVersionState::Published
                && $definition->recordType === CommercialCatalogueRecordType::InitialOffer) {
                $this->assertInitialOfferReferences($definition);
                $this->assertPublishedInitialOfferDoesNotConflict($definition, $versionId->value);
            }
            $next = $expectedRevision + 1;
            $catalogueId = $this->stringValue($this->rowValue($catalogue, 'id'), 'Commercial catalogue identity');
            $rowId = $this->stringValue($this->rowValue($row, 'id'), 'Commercial catalogue version identity');
            $after = $this->versionSnapshot($catalogueId, $rowId, $definition, $target, $next);
            $before = $this->decodeSnapshot($this->stringValue($this->rowValue($row, 'definition'),
                'Commercial catalogue definition'), $row);
            $this->authority->verify('commercial_catalogue_versions.transition', $actor, $before, $after, $reason);
            DB::table('commercial_catalogue_versions')->where('id', $rowId)->update([
                'revision' => $next, 'state' => $target->value, 'actor_reference' => $actor->value,
                'reason' => $reason, 'updated_at' => now(),
            ]);
            if ($target === CommercialCatalogueVersionState::Published
                && $definition->recordType === CommercialCatalogueRecordType::Product) {
                $product = CommercialProductDefinition::fromArray($definition->definition);
                $this->persistProductModuleBindings($rowId, $product);
                $this->persistProductModuleClosureBindings($rowId, $product);
                $this->persistProductEntitlementBindings($rowId, $product);
                $this->persistProductCapacityBindings($rowId, $product);
            }
            $this->history($catalogueId, $rowId, $next, 'version_'.$target->value, $from,
                $target, $actor, $reason, $after);

            return $next;
        }, 3);
    }

    public function reviewArchival(CanonicalIdentifier $catalogueId): CommercialCatalogueArchivalReview
    {
        return DB::transaction(function () use ($catalogueId): CommercialCatalogueArchivalReview {
            SecurityChangeFence::acquire();
            $row = DB::table('commercial_catalogues')->where('id', $catalogueId->value)->lockForUpdate()->first();
            if ($row === null || ! CommercialCatalogueRecordState::from(
                $this->stringValue($this->rowValue($row, 'state'), 'Commercial catalogue state'),
            )->allowsTransitionTo(CommercialCatalogueRecordState::Archived)) {
                throw new InvalidArgumentException('Commercial catalogue is unavailable for archival review.');
            }

            return $this->archivalReviewFor($row);
        }, 3);
    }

    public function transitionCatalogue(
        CanonicalIdentifier $catalogueId,
        CommercialCatalogueRecordState $target,
        CanonicalIdentifier $actor,
        string $reason,
        ?CommercialCatalogueArchivalReview $archiveReview = null,
        bool $confirmArchive = false,
    ): int {
        return DB::transaction(function () use ($catalogueId, $target, $actor, $reason, $archiveReview, $confirmArchive): int {
            $this->requireReason($reason);
            SecurityChangeFence::acquire();
            $row = DB::table('commercial_catalogues')->where('id', $catalogueId->value)->lockForUpdate()->first();
            if ($row === null) {
                throw new InvalidArgumentException('Commercial catalogue is unavailable for transition.');
            }
            $from = CommercialCatalogueRecordState::from(
                $this->stringValue($this->rowValue($row, 'state'), 'Commercial catalogue state'),
            );
            if (! $from->allowsTransitionTo($target)) {
                throw new InvalidArgumentException('Commercial catalogue transition is unavailable.');
            }
            if ($target === CommercialCatalogueRecordState::Archived) {
                if ($archiveReview === null || ! $confirmArchive) {
                    throw new InvalidArgumentException('A current commercial catalogue impact review and confirmation are required.');
                }
                if (! $archiveReview->matches($this->archivalReviewFor($row))) {
                    throw new InvalidArgumentException('Commercial catalogue archival review is stale.');
                }
            } elseif ($archiveReview !== null || $confirmArchive) {
                throw new InvalidArgumentException('Commercial catalogue archival confirmation is not applicable.');
            }
            if ($target === CommercialCatalogueRecordState::Active
                && ! DB::table('commercial_catalogue_versions')->where('catalogue_id', $row->id)
                    ->where('state', CommercialCatalogueVersionState::Published->value)->exists()) {
                throw new InvalidArgumentException('An active commercial catalogue requires a published version.');
            }
            if ($target === CommercialCatalogueRecordState::Active
                && $this->stringValue($this->rowValue($row, 'record_type'), 'Commercial catalogue record type')
                    === CommercialCatalogueRecordType::InitialOffer->value) {
                $this->assertInitialOfferActivationIsDeterministic(
                    $this->stringValue($this->rowValue($row, 'id'), 'Commercial catalogue identity'),
                );
            }
            $rowId = $this->stringValue($this->rowValue($row, 'id'), 'Commercial catalogue identity');
            $recordType = $this->stringValue($this->rowValue($row, 'record_type'), 'Commercial catalogue record type');
            $stableReference = $this->stringValue($this->rowValue($row, 'stable_reference'),
                'Commercial catalogue reference');
            $rowState = $this->stringValue($this->rowValue($row, 'state'), 'Commercial catalogue state');
            $rowRevision = $this->integerValue($this->rowValue($row, 'revision'));
            $next = $rowRevision + 1;
            $after = ['id' => $rowId, 'record_type' => $recordType, 'stable_reference' => $stableReference,
                'state' => $target->value, 'revision' => $next];
            if ($target === CommercialCatalogueRecordState::Archived) {
                $after['archive_confirmed'] = true;
                $after['archive_impact_review'] = $archiveReview->toArray();
            }
            $before = ['id' => $rowId, 'record_type' => $recordType, 'stable_reference' => $stableReference,
                'state' => $rowState, 'revision' => $rowRevision];
            $this->authority->verify('commercial_catalogues.transition', $actor, $before, $after, $reason);
            DB::table('commercial_catalogues')->where('id', $rowId)->update([
                'revision' => $next, 'state' => $target->value, 'actor_reference' => $actor->value,
                'reason' => $reason, 'updated_at' => now(),
            ]);
            $this->history($rowId, null, $next, 'catalogue_'.$target->value, $from, $target,
                $actor, $reason, $after);

            return $next;
        }, 3);
    }

    private function archivalReviewFor(object $catalogue): CommercialCatalogueArchivalReview
    {
        $catalogueId = $this->stringValue($this->rowValue($catalogue, 'id'), 'Commercial catalogue identity');
        $recordType = $this->stringValue($this->rowValue($catalogue, 'record_type'), 'Commercial catalogue record type');
        $stableReference = $this->stringValue($this->rowValue($catalogue, 'stable_reference'),
            'Commercial catalogue reference');
        $state = $this->stringValue($this->rowValue($catalogue, 'state'), 'Commercial catalogue state');
        $revision = $this->integerValue($this->rowValue($catalogue, 'revision'));

        $versions = [];
        foreach (DB::table('commercial_catalogue_versions')->where('catalogue_id', $catalogueId)
            ->orderBy('version')->get(['version', 'revision', 'state', 'definition']) as $version) {
            $definition = $this->stringValue($this->rowValue($version, 'definition'), 'Commercial catalogue definition');
            $versions[] = [
                'version' => $this->integerValue($this->rowValue($version, 'version')),
                'state' => $this->stringValue($this->rowValue($version, 'state'), 'Commercial catalogue version state'),
                'revision' => $this->integerValue($this->rowValue($version, 'revision')),
                'definition_fingerprint' => hash('sha256', $definition),
            ];
        }

        /** @var list<array{catalogue_id:string,record_type:string,stable_reference:string,version:int,
         * revision:int,state:string,definition:array<string,mixed>,definition_fingerprint:string}> $candidates
         */
        $candidates = [];
        $dependentRows = DB::table('commercial_catalogues as catalogues')
            ->join('commercial_catalogue_versions as versions', 'versions.catalogue_id', '=', 'catalogues.id')
            ->where('catalogues.id', '<>', $catalogueId)
            ->orderBy('catalogues.record_type')->orderBy('catalogues.stable_reference')->orderBy('versions.version')
            ->get(['catalogues.id as catalogue_id', 'catalogues.record_type', 'catalogues.stable_reference',
                'versions.version', 'versions.revision as version_revision', 'versions.state as version_state',
                'versions.definition']);
        foreach ($dependentRows as $dependent) {
            $definition = $this->stringValue($this->rowValue($dependent, 'definition'),
                'Dependent commercial catalogue definition');
            $candidates[] = [
                'catalogue_id' => $this->stringValue($this->rowValue($dependent, 'catalogue_id'),
                    'Dependent commercial catalogue identity'),
                'record_type' => $this->stringValue($this->rowValue($dependent, 'record_type'),
                    'Dependent commercial catalogue type'),
                'stable_reference' => $this->stringValue($this->rowValue($dependent, 'stable_reference'),
                    'Dependent commercial catalogue reference'),
                'version' => $this->integerValue($this->rowValue($dependent, 'version')),
                'revision' => $this->integerValue($this->rowValue($dependent, 'version_revision')),
                'state' => $this->stringValue($this->rowValue($dependent, 'version_state'),
                    'Dependent commercial catalogue version state'),
                'definition' => $this->decode($definition),
                'definition_fingerprint' => hash('sha256', $definition),
            ];
        }

        /** @var array<string,true> $affectedReferences */
        $affectedReferences = [$stableReference => true];
        /** @var array<string,true> $includedDependentVersions */
        $includedDependentVersions = [];
        $dependentCatalogueVersions = [];
        do {
            $expanded = false;
            foreach ($candidates as $candidate) {
                $versionIdentity = $candidate['catalogue_id'].':'.$candidate['version'];
                if (isset($includedDependentVersions[$versionIdentity])
                    || ! $this->containsAffectedReference($candidate['definition'], $affectedReferences)) {
                    continue;
                }
                $includedDependentVersions[$versionIdentity] = true;
                $dependentCatalogueVersions[] = [
                    'catalogue_id' => $candidate['catalogue_id'],
                    'record_type' => $candidate['record_type'],
                    'stable_reference' => $candidate['stable_reference'],
                    'version' => $candidate['version'],
                    'revision' => $candidate['revision'],
                    'state' => $candidate['state'],
                    'definition_fingerprint' => $candidate['definition_fingerprint'],
                ];
                if (! isset($affectedReferences[$candidate['stable_reference']])) {
                    $affectedReferences[$candidate['stable_reference']] = true;
                    $expanded = true;
                }
            }
        } while ($expanded);
        $affectedCatalogueReferences = array_keys($affectedReferences);
        sort($affectedCatalogueReferences);

        $acceptedCommercialRecords = [];
        foreach (DB::table('commercial_subscriptions')->orderBy('id')->get([
            'id', 'product_reference', 'product_version', 'state', 'revision', 'accepted_terms',
            'accepted_terms_fingerprint',
        ]) as $subscription) {
            $terms = $this->decode($this->stringValue($this->rowValue($subscription, 'accepted_terms'),
                'Commercial subscription accepted terms'));
            $productReference = $this->stringValue($this->rowValue($subscription, 'product_reference'),
                'Commercial subscription Product');
            if (! isset($affectedReferences[$productReference])
                && ! $this->containsAffectedReference($terms, $affectedReferences)) {
                continue;
            }
            $acceptedCommercialRecords[] = [
                'record_kind' => 'subscription',
                'id' => $this->stringValue($this->rowValue($subscription, 'id'), 'Commercial subscription identity'),
                'state' => $this->stringValue($this->rowValue($subscription, 'state'), 'Commercial subscription state'),
                'revision' => $this->integerValue($this->rowValue($subscription, 'revision')),
                'product_reference' => $productReference,
                'product_version' => $this->integerValue($this->rowValue($subscription, 'product_version')),
                'accepted_terms_fingerprint' => $this->stringValue(
                    $this->rowValue($subscription, 'accepted_terms_fingerprint'), 'Commercial subscription terms fingerprint',
                ),
            ];
        }
        foreach (DB::table('commercial_purchased_addons')->orderBy('id')->get([
            'id', 'addon_reference', 'addon_version', 'state', 'revision', 'accepted_terms',
            'accepted_terms_fingerprint',
        ]) as $addon) {
            $terms = $this->decode($this->stringValue($this->rowValue($addon, 'accepted_terms'),
                'Purchased Add-on accepted terms'));
            $addonReference = $this->stringValue($this->rowValue($addon, 'addon_reference'), 'Purchased Add-on reference');
            if (! isset($affectedReferences[$addonReference])
                && ! $this->containsAffectedReference($terms, $affectedReferences)) {
                continue;
            }
            $acceptedCommercialRecords[] = [
                'record_kind' => 'purchased_addon',
                'id' => $this->stringValue($this->rowValue($addon, 'id'), 'Purchased Add-on identity'),
                'state' => $this->stringValue($this->rowValue($addon, 'state'), 'Purchased Add-on state'),
                'revision' => $this->integerValue($this->rowValue($addon, 'revision')),
                'addon_reference' => $addonReference,
                'addon_version' => $this->integerValue($this->rowValue($addon, 'addon_version')),
                'accepted_terms_fingerprint' => $this->stringValue(
                    $this->rowValue($addon, 'accepted_terms_fingerprint'), 'Purchased Add-on terms fingerprint',
                ),
            ];
        }
        foreach (DB::table('commercial_orders')->orderBy('id')->get([
            'id', 'state', 'revision', 'accepted_terms', 'accepted_terms_fingerprint',
        ]) as $order) {
            $terms = $this->decode($this->stringValue($this->rowValue($order, 'accepted_terms'),
                'Commercial order accepted terms'));
            if (! $this->containsAffectedReference($terms, $affectedReferences)) {
                continue;
            }
            $acceptedCommercialRecords[] = [
                'record_kind' => 'order',
                'id' => $this->stringValue($this->rowValue($order, 'id'), 'Commercial order identity'),
                'state' => $this->stringValue($this->rowValue($order, 'state'), 'Commercial order state'),
                'revision' => $this->integerValue($this->rowValue($order, 'revision')),
                'accepted_terms_fingerprint' => $this->stringValue(
                    $this->rowValue($order, 'accepted_terms_fingerprint'), 'Commercial order terms fingerprint',
                ),
            ];
        }
        usort($acceptedCommercialRecords, static fn (array $left, array $right): int => [$left['record_kind'], $left['id']] <=> [$right['record_kind'], $right['id']]);

        $evidence = [
            'catalogue_id' => $catalogueId,
            'revision' => $revision,
            'record_type' => $recordType,
            'stable_reference' => $stableReference,
            'state' => $state,
            'affected_catalogue_references' => $affectedCatalogueReferences,
            'versions' => $versions,
            'dependent_catalogue_versions' => $dependentCatalogueVersions,
            'accepted_commercial_records' => $acceptedCommercialRecords,
        ];

        return new CommercialCatalogueArchivalReview(
            CanonicalIdentifier::fromString($catalogueId), $revision, $recordType, $stableReference, $state,
            $affectedCatalogueReferences, $versions, $dependentCatalogueVersions, $acceptedCommercialRecords,
            hash('sha256', $this->json($evidence)),
        );
    }

    /** @param array<string,true> $affectedReferences */
    private function containsAffectedReference(mixed $value, array $affectedReferences): bool
    {
        if (is_string($value)) {
            return isset($affectedReferences[$value]);
        }
        if (! is_array($value)) {
            return false;
        }
        foreach ($value as $key => $item) {
            if ((is_string($key) && isset($affectedReferences[$key]))
                || $this->containsAffectedReference($item, $affectedReferences)) {
                return true;
            }
        }

        return false;
    }

    private function insertNewCatalogue(
        CommercialCatalogueDefinition $definition,
        CanonicalIdentifier $actor,
        string $reason,
        string $operation = 'commercial_catalogues.register',
    ): CanonicalIdentifier {
        $catalogueId = CanonicalIdentifier::generate();
        $versionId = CanonicalIdentifier::generate();
        $after = $this->versionSnapshot($catalogueId->value, $versionId->value, $definition, CommercialCatalogueVersionState::Draft);
        $this->authority->verify($operation, $actor, [], $after, $reason);
        DB::table('commercial_catalogues')->insert([
            'id' => $catalogueId->value, 'record_type' => $definition->recordType->value,
            'stable_reference' => $definition->stableReference, 'state' => CommercialCatalogueRecordState::Draft->value,
            'revision' => 1, 'actor_reference' => $actor->value, 'reason' => $reason,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('commercial_catalogue_versions')->insert([
            'id' => $versionId->value, 'catalogue_id' => $catalogueId->value, 'version' => $definition->version,
            'revision' => 1, 'state' => CommercialCatalogueVersionState::Draft->value,
            'definition' => $definition->canonicalJson(), 'actor_reference' => $actor->value,
            'reason' => $reason, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->history($catalogueId->value, $versionId->value, 1, 'registered', null,
            CommercialCatalogueVersionState::Draft, $actor, $reason, $after);

        return $versionId;
    }

    private function lockIdentity(CommercialCatalogueRecordType $type, string $reference): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['commercial-catalogue:'.$type->value.':'.$reference]);
    }

    private function lockBasePlanFamilies(): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['commercial-catalogue:base-plan-families']);
    }

    private function assertPriceBookProductExists(CommercialCatalogueDefinition $definition): void
    {
        $priceBook = CommercialPriceBookDefinition::fromArray($definition->definition);
        $exists = DB::table('commercial_catalogue_versions as versions')
            ->join('commercial_catalogues as catalogues', 'catalogues.id', '=', 'versions.catalogue_id')
            ->where('catalogues.record_type', CommercialCatalogueRecordType::Product->value)
            ->where('catalogues.stable_reference', $priceBook->productReference)
            ->where('versions.version', $priceBook->productVersion)
            ->where('versions.state', CommercialCatalogueVersionState::Published->value)
            ->exists();
        if (! $exists) {
            throw new InvalidArgumentException('Commercial price book requires a published product version.');
        }
    }

    private function assertProductReferencesExist(CommercialCatalogueDefinition $definition, string $stableReference): void
    {
        $product = CommercialProductDefinition::fromArray($definition->definition);
        if ($product->restrictionReferences !== []) {
            throw new InvalidArgumentException('Commercial Product restrictions have no registered evaluator.');
        }
        if ($product->overrideReferences !== []) {
            throw new InvalidArgumentException('Commercial Product overrides have no registered evaluator.');
        }
        if (in_array($stableReference, $product->compatibilityReferences, true)) {
            throw new InvalidArgumentException('Commercial product cannot be compatible with itself.');
        }
        $this->assertCatalogueReferencesExist(CommercialCatalogueRecordType::Product, $product->compatibilityReferences,
            'Commercial product compatibility reference');
        $this->assertCatalogueReferencesHavePublishedVersion(CommercialCatalogueRecordType::Product,
            $product->compatibilityReferences, 'Commercial product compatibility reference');
        $this->assertCatalogueReferencesExist(CommercialCatalogueRecordType::Module, $product->moduleReferences,
            'Commercial product module reference');
        $this->assertCatalogueReferencesHavePublishedVersion(CommercialCatalogueRecordType::Module,
            $product->moduleReferences, 'Commercial product module reference');
        $this->assertProductModuleApplicability($product);
        $this->assertCatalogueReferencesExist(CommercialCatalogueRecordType::Entitlement, $product->entitlementReferences,
            'Commercial product entitlement reference');
        $this->assertCatalogueReferencesHavePublishedVersion(CommercialCatalogueRecordType::Entitlement,
            $product->entitlementReferences, 'Commercial product entitlement reference');
        $this->assertCatalogueReferencesExist(CommercialCatalogueRecordType::Capacity, $product->capacityReferences,
            'Commercial product capacity reference');
        $this->assertCatalogueReferencesHavePublishedVersion(CommercialCatalogueRecordType::Capacity,
            $product->capacityReferences, 'Commercial product capacity reference');
    }

    private function persistProductEntitlementBindings(
        string $productVersionId,
        CommercialProductDefinition $product,
    ): void {
        foreach ($product->entitlementReferences as $reference) {
            $version = DB::table('commercial_catalogues as catalogues')
                ->join('commercial_catalogue_versions as versions', 'versions.catalogue_id', '=', 'catalogues.id')
                ->where('catalogues.record_type', CommercialCatalogueRecordType::Entitlement->value)
                ->where('catalogues.stable_reference', $reference)
                ->where('versions.state', CommercialCatalogueVersionState::Published->value)
                ->orderByDesc('versions.version')->sharedLock()->first(['versions.version']);
            if ($version === null) {
                throw new InvalidArgumentException('Commercial product Entitlement has no exact Published version.');
            }
            DB::table('commercial_product_entitlement_bindings')->insert([
                'product_version_id' => $productVersionId,
                'entitlement_reference' => $reference,
                'entitlement_version' => $this->integerValue($version->version),
                'created_at' => now(),
            ]);
        }
    }

    private function persistProductCapacityBindings(
        string $productVersionId,
        CommercialProductDefinition $product,
    ): void {
        foreach ($product->capacityReferences as $reference) {
            $version = DB::table('commercial_catalogues as catalogues')
                ->join('commercial_catalogue_versions as versions', 'versions.catalogue_id', '=', 'catalogues.id')
                ->where('catalogues.record_type', CommercialCatalogueRecordType::Capacity->value)
                ->where('catalogues.stable_reference', $reference)
                ->where('versions.state', CommercialCatalogueVersionState::Published->value)
                ->orderByDesc('versions.version')->sharedLock()->first(['versions.version']);
            if ($version === null) {
                throw new InvalidArgumentException('Commercial Product Capacity has no exact Published version.');
            }
            DB::table('commercial_product_capacity_bindings')->insert([
                'product_version_id' => $productVersionId,
                'capacity_reference' => $reference,
                'capacity_version' => $this->integerValue($version->version),
                'created_at' => now(),
            ]);
        }
    }

    private function persistProductModuleBindings(string $productVersionId, CommercialProductDefinition $product): void
    {
        foreach ($product->moduleReferences as $reference) {
            $version = DB::table('commercial_catalogues as catalogues')
                ->join('commercial_catalogue_versions as versions', 'versions.catalogue_id', '=', 'catalogues.id')
                ->where('catalogues.record_type', CommercialCatalogueRecordType::Module->value)
                ->where('catalogues.stable_reference', $reference)
                ->where('versions.state', CommercialCatalogueVersionState::Published->value)
                ->orderByDesc('versions.version')->sharedLock()->first(['versions.version']);
            if ($version === null) {
                throw new InvalidArgumentException('Commercial product Module has no exact Published version.');
            }
            DB::table('commercial_product_module_bindings')->insert([
                'product_version_id' => $productVersionId,
                'module_reference' => $reference,
                'module_version' => $this->integerValue($version->version),
                'created_at' => now(),
            ]);
        }
    }

    /** Persist exact published versions for every direct and transitive Product Module dependency. */
    private function persistProductModuleClosureBindings(string $productVersionId, CommercialProductDefinition $product): void
    {
        $versions = [];
        $visit = function (string $reference) use (&$visit, &$versions): void {
            if (isset($versions[$reference])) {
                return;
            }
            $row = DB::table('commercial_catalogues as catalogues')
                ->join('commercial_catalogue_versions as versions', 'versions.catalogue_id', '=', 'catalogues.id')
                ->where('catalogues.record_type', CommercialCatalogueRecordType::Module->value)
                ->where('catalogues.stable_reference', $reference)
                ->where('versions.state', CommercialCatalogueVersionState::Published->value)
                ->orderByDesc('versions.version')->sharedLock()->first(['versions.version', 'versions.definition']);
            if ($row === null || ! is_string($row->definition)) {
                throw new InvalidArgumentException('Commercial product Module dependency has no published version.');
            }
            $version = $this->integerValue($row->version);
            $module = CommercialModuleDefinition::fromArray($this->decode($row->definition));
            $versions[$reference] = $version;
            foreach ($module->dependencyReferences as $dependency) {
                $visit($dependency);
            }
        };
        foreach ($product->moduleReferences as $reference) {
            $visit($reference);
        }
        ksort($versions);
        foreach ($versions as $reference => $version) {
            DB::table('commercial_product_module_closure_bindings')->insert([
                'product_version_id' => $productVersionId,
                'module_reference' => $reference,
                'module_version' => $version,
                'created_at' => now(),
            ]);
        }
    }

    private function assertAddonReferences(CommercialCatalogueDefinition $definition): void
    {
        $addon = CommercialAddonDefinition::fromArray($definition->definition);
        foreach ($addon->compatibleProducts as $binding) {
            $encoded = DB::table('commercial_catalogues as catalogues')
                ->join('commercial_catalogue_versions as versions', 'versions.catalogue_id', '=', 'catalogues.id')
                ->where('catalogues.record_type', CommercialCatalogueRecordType::Product->value)
                ->where('catalogues.stable_reference', $binding['product_reference'])
                ->where('versions.version', $binding['product_version'])
                ->where('versions.state', CommercialCatalogueVersionState::Published->value)
                ->sharedLock()->first(['versions.id', 'versions.definition']);
            if ($encoded === null || ! is_string($encoded->definition)) {
                throw new InvalidArgumentException('Commercial add-on Product compatibility has no exact Published version.');
            }
            $product = CommercialProductDefinition::fromArray($this->decode($encoded->definition));
            if (! in_array($product->family, $addon->eligibleFamilies, true)
                || ! in_array($addon->type->value, $product->allowedAddonTypes, true)) {
                throw new InvalidArgumentException('Commercial add-on Product compatibility is unavailable.');
            }
            foreach ($addon->capacityBindings as $capacityBinding) {
                $productCapacityVersion = DB::table('commercial_product_capacity_bindings')
                    ->where('product_version_id', $encoded->id)
                    ->where('capacity_reference', $capacityBinding['capacity_reference'])
                    ->sharedLock()->value('capacity_version');
                if (! in_array($capacityBinding['capacity_reference'], $product->capacityReferences, true)
                    || $productCapacityVersion === null
                    || $this->integerValue($productCapacityVersion) !== $capacityBinding['capacity_version']) {
                    throw new InvalidArgumentException('Commercial add-on Capacity is unavailable for its compatible Product version.');
                }
            }
        }
        foreach ($addon->entitlementBindings as $binding) {
            $encoded = DB::table('commercial_catalogues as catalogues')
                ->join('commercial_catalogue_versions as versions', 'versions.catalogue_id', '=', 'catalogues.id')
                ->where('catalogues.record_type', CommercialCatalogueRecordType::Entitlement->value)
                ->where('catalogues.stable_reference', $binding['entitlement_reference'])
                ->where('versions.version', $binding['entitlement_version'])
                ->where('versions.state', CommercialCatalogueVersionState::Published->value)
                ->sharedLock()->value('versions.definition');
            if (! is_string($encoded)) {
                throw new InvalidArgumentException('Commercial add-on Entitlement binding has no exact Published version.');
            }
            CommercialEntitlementDefinition::fromArray($this->decode($encoded));
        }
        foreach ($addon->capacityBindings as $binding) {
            $encoded = DB::table('commercial_catalogues as catalogues')
                ->join('commercial_catalogue_versions as versions', 'versions.catalogue_id', '=', 'catalogues.id')
                ->where('catalogues.record_type', CommercialCatalogueRecordType::Capacity->value)
                ->where('catalogues.stable_reference', $binding['capacity_reference'])
                ->where('versions.version', $binding['capacity_version'])
                ->where('versions.state', CommercialCatalogueVersionState::Published->value)
                ->sharedLock()->value('versions.definition');
            if (! is_string($encoded)) {
                throw new InvalidArgumentException('Commercial add-on Capacity binding has no exact Published version.');
            }
            $capacity = CommercialCapacityDefinition::fromArray($this->decode($encoded));
            $contribution = $addon->contributionForCapacity($binding['capacity_reference'], $binding['capacity_version']);
            if ($contribution === null || $capacity->measurementUnit === null
                || $contribution->measurementUnit !== $capacity->measurementUnit) {
                throw new InvalidArgumentException('Commercial add-on capacity contribution must bind the exact published Capacity version and unit.');
            }
        }
    }

    private function assertProductModuleApplicability(CommercialProductDefinition $product): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['commercial-module-dependency-graph']);
        $supportedEntityTypes = match ($product->family) {
            CommercialSubscriptionFamily::ServiceProvider => ['provider'],
            CommercialSubscriptionFamily::Customer => ['organization', 'distributor', 'shop'],
        };

        $visiting = [];
        $visited = [];
        $visit = function (string $reference) use (&$visit, &$visiting, &$visited, $supportedEntityTypes): void {
            if (isset($visiting[$reference])) {
                throw new InvalidArgumentException('Commercial product module dependency cycle is unavailable.');
            }
            if (isset($visited[$reference])) {
                return;
            }

            $version = DB::table('commercial_catalogues as catalogues')
                ->join('commercial_catalogue_versions as versions', 'versions.catalogue_id', '=', 'catalogues.id')
                ->where('catalogues.record_type', CommercialCatalogueRecordType::Module->value)
                ->where('catalogues.stable_reference', $reference)
                ->where('versions.state', CommercialCatalogueVersionState::Published->value)
                ->orderByDesc('versions.version')
                ->sharedLock()->first(['versions.definition']);

            if ($version === null || ! is_string($version->definition)) {
                throw new InvalidArgumentException('Commercial product module dependency has no published version.');
            }

            $module = CommercialModuleDefinition::fromArray($this->decode($version->definition));
            if (array_intersect($module->supportedEntityTypes, $supportedEntityTypes) === []) {
                throw new InvalidArgumentException('Commercial product module is not applicable to its family.');
            }
            $visiting[$reference] = true;
            foreach ($module->dependencyReferences as $dependency) {
                $visit($dependency);
            }
            unset($visiting[$reference]);
            $visited[$reference] = true;
        };

        foreach ($product->moduleReferences as $reference) {
            $visit($reference);
        }
    }

    private function assertModuleDependencies(CommercialCatalogueDefinition $definition, string $stableReference): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['commercial-module-dependency-graph']);
        $module = CommercialModuleDefinition::fromArray($definition->definition);
        if (in_array($stableReference, $module->dependencyReferences, true)) {
            throw new InvalidArgumentException('Commercial module cannot depend on itself.');
        }
        $this->assertCatalogueReferencesExist(CommercialCatalogueRecordType::Module, $module->dependencyReferences,
            'Commercial module dependency reference');
        foreach ($module->dependencyReferences as $dependency) {
            $published = DB::table('commercial_catalogues as catalogues')
                ->join('commercial_catalogue_versions as versions', 'versions.catalogue_id', '=', 'catalogues.id')
                ->where('catalogues.record_type', CommercialCatalogueRecordType::Module->value)
                ->where('catalogues.stable_reference', $dependency)
                ->where('versions.state', CommercialCatalogueVersionState::Published->value)
                ->exists();
            if (! $published) {
                throw new InvalidArgumentException('Commercial module dependency has no published version.');
            }
        }

        $graph = [];
        $rows = DB::table('commercial_catalogues as catalogues')
            ->join('commercial_catalogue_versions as versions', 'versions.catalogue_id', '=', 'catalogues.id')
            ->where('catalogues.record_type', CommercialCatalogueRecordType::Module->value)
            ->where('versions.state', CommercialCatalogueVersionState::Published->value)
            ->orderBy('catalogues.stable_reference')->orderByDesc('versions.version')
            ->select(['catalogues.stable_reference', 'versions.version', 'versions.definition'])->get();
        foreach ($rows as $row) {
            $reference = $this->stringValue($this->rowValue($row, 'stable_reference'), 'Commercial module reference');
            if (isset($graph[$reference])) {
                continue;
            }
            $graph[$reference] = CommercialModuleDefinition::fromArray($this->decode(
                $this->stringValue($this->rowValue($row, 'definition'), 'Commercial module definition'),
            ))->dependencyReferences;
        }
        $graph[$stableReference] = $module->dependencyReferences;
        $visiting = [];
        $visited = [];
        $visit = function (string $reference) use (&$visit, &$visiting, &$visited, $graph): void {
            if (isset($visiting[$reference])) {
                throw new InvalidArgumentException('Commercial module dependency cycle is unavailable.');
            }
            if (isset($visited[$reference])) {
                return;
            }
            $visiting[$reference] = true;
            foreach ($graph[$reference] ?? [] as $dependency) {
                $visit($dependency);
            }
            unset($visiting[$reference]);
            $visited[$reference] = true;
        };
        foreach (array_keys($graph) as $reference) {
            $visit($reference);
        }
    }

    private function assertInitialOfferReferences(CommercialCatalogueDefinition $definition): void
    {
        $offer = CommercialInitialOfferDefinition::fromArray($definition->definition);
        $productRow = DB::table('commercial_catalogues as catalogues')
            ->join('commercial_catalogue_versions as versions', 'versions.catalogue_id', '=', 'catalogues.id')
            ->where('catalogues.record_type', CommercialCatalogueRecordType::Product->value)
            ->where('catalogues.stable_reference', $offer->productReference)
            ->where('catalogues.state', CommercialCatalogueRecordState::Active->value)
            ->where('versions.version', $offer->productVersion)
            ->where('versions.state', CommercialCatalogueVersionState::Published->value)
            ->first(['versions.id', 'versions.definition']);
        if ($productRow === null || ! is_string($productRow->definition)) {
            throw new InvalidArgumentException('Initial offer requires an active published product version.');
        }
        $product = CommercialProductDefinition::fromArray($this->decode($productRow->definition));
        if ($product->family !== $offer->family) {
            throw new InvalidArgumentException('Initial offer product family does not match its context.');
        }
        (new CommercialProductModuleClosureResolver)->resolveForPublishedProduct(
            CanonicalIdentifier::fromString($this->stringValue($productRow->id, 'Published Product version identity')),
        );
        (new CommercialTrialEntitlementValidator)->assertEligible($offer->acceptedTerms, $product);

        foreach ([$offer->userCapacityReference] as $pool) {
            $matches = 0;
            foreach ($product->capacityReferences as $reference) {
                $encoded = DB::table('commercial_catalogues as catalogues')
                    ->join('commercial_catalogue_versions as versions', 'versions.catalogue_id', '=', 'catalogues.id')
                    ->where('catalogues.record_type', CommercialCatalogueRecordType::Capacity->value)
                    ->where('catalogues.stable_reference', $reference)
                    ->where('catalogues.state', CommercialCatalogueRecordState::Active->value)
                    ->where('versions.state', CommercialCatalogueVersionState::Published->value)
                    ->orderByDesc('versions.version')->value('versions.definition');
                if (! is_string($encoded)) {
                    continue;
                }
                $capacity = CommercialCapacityDefinition::fromArray($this->decode($encoded));
                if ($capacity->kind === CommercialCapacityKind::Client
                    && $capacity->reservationReference === $pool) {
                    $matches++;
                }
            }
            if ($matches !== 1) {
                throw new InvalidArgumentException('Initial offer capacity must be uniquely included in its product.');
            }
        }
        if ($offer->providerCustomerCapacityReference !== null) {
            $providerCapacityExists = false;
            $seen = [];
            $versions = DB::table('commercial_catalogues as catalogues')
                ->join('commercial_catalogue_versions as versions', 'versions.catalogue_id', '=', 'catalogues.id')
                ->where('catalogues.record_type', CommercialCatalogueRecordType::Capacity->value)
                ->where('versions.state', CommercialCatalogueVersionState::Published->value)
                ->orderBy('catalogues.stable_reference')->orderByDesc('versions.version')
                ->get(['catalogues.stable_reference', 'versions.definition']);
            foreach ($versions as $version) {
                $reference = $this->stringValue($this->rowValue($version, 'stable_reference'),
                    'Initial Provider customer capacity reference');
                if (isset($seen[$reference])) {
                    continue;
                }
                $seen[$reference] = true;
                $encoded = $this->rowValue($version, 'definition');
                if (! is_string($encoded)) {
                    continue;
                }
                $capacity = CommercialCapacityDefinition::fromArray($this->decode($encoded));
                if ($capacity->kind === CommercialCapacityKind::Client
                    && $capacity->reservationReference === $offer->providerCustomerCapacityReference) {
                    $providerCapacityExists = true;
                    break;
                }
            }
            if (! $providerCapacityExists) {
                throw new InvalidArgumentException('Initial Provider customer capacity definition is unavailable.');
            }
        }
    }

    private function assertInitialOfferActivationIsDeterministic(string $catalogueId): void
    {
        $candidateRows = DB::table('commercial_catalogue_versions')
            ->where('catalogue_id', $catalogueId)->where('state', CommercialCatalogueVersionState::Published->value)
            ->orderBy('version')->get(['definition']);
        $activeRows = DB::table('commercial_catalogues as catalogues')
            ->join('commercial_catalogue_versions as versions', 'versions.catalogue_id', '=', 'catalogues.id')
            ->where('catalogues.record_type', CommercialCatalogueRecordType::InitialOffer->value)
            ->where('catalogues.state', CommercialCatalogueRecordState::Active->value)
            ->where('catalogues.id', '!=', $catalogueId)
            ->where('versions.state', CommercialCatalogueVersionState::Published->value)
            ->get(['versions.definition']);
        $candidateOffers = [];
        foreach ($candidateRows as $row) {
            $candidateOffers[] = CommercialInitialOfferDefinition::fromArray($this->decode(
                $this->stringValue($this->rowValue($row, 'definition'), 'Initial offer definition'),
            ));
        }
        $activeOffers = [];
        foreach ($activeRows as $row) {
            $activeOffers[] = CommercialInitialOfferDefinition::fromArray($this->decode(
                $this->stringValue($this->rowValue($row, 'definition'), 'Initial offer definition'),
            ));
        }
        $all = [...$candidateOffers, ...$activeOffers];
        foreach ($candidateOffers as $candidate) {
            foreach ($all as $other) {
                if ($other === $candidate || $candidate->family !== $other->family
                    || $candidate->providerReference !== $other->providerReference) {
                    continue;
                }
                if ($this->initialOfferPeriodsOverlap($candidate, $other)) {
                    throw new InvalidArgumentException('Active initial Trial offerings cannot overlap in one commercial context.');
                }
            }
        }
    }

    private function assertPublishedInitialOfferDoesNotConflict(
        CommercialCatalogueDefinition $definition,
        string $versionId,
    ): void {
        $candidate = CommercialInitialOfferDefinition::fromArray($definition->definition);
        $rows = DB::table('commercial_catalogues as catalogues')
            ->join('commercial_catalogue_versions as versions', 'versions.catalogue_id', '=', 'catalogues.id')
            ->where('catalogues.record_type', CommercialCatalogueRecordType::InitialOffer->value)
            ->where('catalogues.state', CommercialCatalogueRecordState::Active->value)
            ->where('versions.state', CommercialCatalogueVersionState::Published->value)
            ->where('versions.id', '!=', $versionId)
            ->select(['versions.definition'])->sharedLock()->get();
        foreach ($rows as $row) {
            $other = CommercialInitialOfferDefinition::fromArray($this->decode(
                $this->stringValue($this->rowValue($row, 'definition'), 'Initial offer definition'),
            ));
            if ($other->family === $candidate->family && $other->providerReference === $candidate->providerReference
                && $this->initialOfferPeriodsOverlap($candidate, $other)) {
                throw new InvalidArgumentException('Active initial Trial offerings cannot overlap in one commercial context.');
            }
        }
    }

    private function initialOfferPeriodsOverlap(
        CommercialInitialOfferDefinition $left,
        CommercialInitialOfferDefinition $right,
    ): bool {
        return ($left->effectiveUntil === null || $right->effectiveFrom < $left->effectiveUntil)
            && ($right->effectiveUntil === null || $left->effectiveFrom < $right->effectiveUntil);
    }

    /** @param list<string> $references */
    private function assertCatalogueReferencesExist(
        CommercialCatalogueRecordType $recordType,
        array $references,
        string $label,
    ): void {
        foreach ($references as $reference) {
            if (! DB::table('commercial_catalogues')->where('record_type', $recordType->value)
                ->where('stable_reference', $reference)->exists()) {
                throw new InvalidArgumentException($label.' is unavailable.');
            }
        }
    }

    /** @param list<string> $references */
    private function assertCatalogueReferencesHavePublishedVersion(
        CommercialCatalogueRecordType $recordType,
        array $references,
        string $label,
    ): void {
        foreach ($references as $reference) {
            $published = DB::table('commercial_catalogues as catalogues')
                ->join('commercial_catalogue_versions as versions', 'versions.catalogue_id', '=', 'catalogues.id')
                ->where('catalogues.record_type', $recordType->value)
                ->where('catalogues.stable_reference', $reference)
                ->where('versions.state', CommercialCatalogueVersionState::Published->value)
                ->exists();
            if (! $published) {
                throw new InvalidArgumentException($label.' has no published version.');
            }
        }
    }

    /** @param array<string,mixed> $current
     * @param  array<string,mixed>  $candidate
     */
    private function assertStableDefinitionIdentity(
        CommercialCatalogueRecordType $recordType,
        array $current,
        array $candidate,
    ): void {
        if ($recordType === CommercialCatalogueRecordType::BasePlanFamily) {
            $currentFamily = CommercialBasePlanFamilyDefinition::fromArray($current)->family;
            $candidateFamily = CommercialBasePlanFamilyDefinition::fromArray($candidate)->family;
            if ($currentFamily !== $candidateFamily) {
                throw new InvalidArgumentException('Commercial base-plan family identity cannot change.');
            }
        }
        if ($recordType === CommercialCatalogueRecordType::Module) {
            $currentModule = CommercialModuleDefinition::fromArray($current)->moduleId->value;
            $candidateModule = CommercialModuleDefinition::fromArray($candidate)->moduleId->value;
            if ($currentModule !== $candidateModule) {
                throw new InvalidArgumentException('Commercial module identity cannot change.');
            }
        }
        if ($recordType === CommercialCatalogueRecordType::Product) {
            $currentFamily = CommercialProductDefinition::fromArray($current)->family;
            $candidateFamily = CommercialProductDefinition::fromArray($candidate)->family;
            if ($currentFamily !== $candidateFamily) {
                throw new InvalidArgumentException('Commercial product family identity cannot change.');
            }
        }
        if ($recordType === CommercialCatalogueRecordType::Capacity) {
            $currentKind = CommercialCapacityDefinition::fromArray($current)->kind;
            $candidateKind = CommercialCapacityDefinition::fromArray($candidate)->kind;
            if ($currentKind !== $candidateKind) {
                throw new InvalidArgumentException('Commercial capacity kind identity cannot change.');
            }
        }
        if ($recordType === CommercialCatalogueRecordType::PriceBook) {
            $currentPriceBook = CommercialPriceBookDefinition::fromArray($current);
            $candidatePriceBook = CommercialPriceBookDefinition::fromArray($candidate);
            if ($currentPriceBook->productReference !== $candidatePriceBook->productReference
                || $currentPriceBook->productVersion !== $candidatePriceBook->productVersion
                || $currentPriceBook->commercialContextReference !== $candidatePriceBook->commercialContextReference) {
                throw new InvalidArgumentException('Commercial price book identity cannot change.');
            }
        }
        if ($recordType === CommercialCatalogueRecordType::ProviderAgreement) {
            $currentAgreement = CommercialProviderAgreementDefinition::fromArray($current);
            $candidateAgreement = CommercialProviderAgreementDefinition::fromArray($candidate);
            if ($currentAgreement->providerReference !== $candidateAgreement->providerReference) {
                throw new InvalidArgumentException('Commercial provider agreement identity cannot change.');
            }
        }
        if ($recordType === CommercialCatalogueRecordType::InitialOffer) {
            $currentOffer = CommercialInitialOfferDefinition::fromArray($current);
            $candidateOffer = CommercialInitialOfferDefinition::fromArray($candidate);
            if ($currentOffer->family !== $candidateOffer->family
                || $currentOffer->providerReference !== $candidateOffer->providerReference) {
                throw new InvalidArgumentException('Commercial initial-offer context identity cannot change.');
            }
        }
        if ($recordType === CommercialCatalogueRecordType::AddonType
            && ($current['addon_type'] ?? null) !== ($candidate['addon_type'] ?? null)) {
            throw new InvalidArgumentException('Commercial add-on identity cannot change.');
        }
        if ($recordType === CommercialCatalogueRecordType::Entitlement) {
            $currentEntitlement = CommercialEntitlementDefinition::fromArray($current);
            $candidateEntitlement = CommercialEntitlementDefinition::fromArray($candidate);
            if ($currentEntitlement->valueType !== $candidateEntitlement->valueType
                || $currentEntitlement->unit !== $candidateEntitlement->unit
                || $currentEntitlement->context !== $candidateEntitlement->context
                || $currentEntitlement->composition !== $candidateEntitlement->composition) {
                throw new InvalidArgumentException('Commercial entitlement identity cannot change.');
            }
        }
    }

    /** @return array<string,mixed> */
    private function versionSnapshot(object|string $catalogueId, string $versionId, CommercialCatalogueDefinition $definition,
        CommercialCatalogueVersionState $state, int $revision = 1): array
    {
        return ['catalogue_id' => is_object($catalogueId) ? $this->stringValue($this->rowValue($catalogueId, 'id'),
            'Commercial catalogue identity') : $catalogueId, 'version_id' => $versionId,
            'record_type' => $definition->recordType->value, 'stable_reference' => $definition->stableReference,
            'version' => $definition->version, 'revision' => $revision, 'state' => $state->value,
            'definition' => $definition->definition];
    }

    private function definition(object $catalogue, object $version): CommercialCatalogueDefinition
    {
        return new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::from($this->stringValue($this->rowValue($catalogue, 'record_type'),
                'Commercial catalogue record type')),
            $this->stringValue($this->rowValue($catalogue, 'stable_reference'), 'Commercial catalogue reference'),
            $this->integerValue($this->rowValue($version, 'version')),
            $this->decode($this->stringValue($this->rowValue($version, 'definition'), 'Commercial catalogue definition')),
        );
    }

    /** @return array<string,mixed> */
    private function decodeSnapshot(string $definition, object $row): array
    {
        return ['version_id' => $this->rowValue($row, 'id'), 'version' => $this->rowValue($row, 'version'),
            'revision' => $this->rowValue($row, 'revision'), 'state' => $this->rowValue($row, 'state'),
            'definition' => $this->decode($definition)];
    }

    /** @return array<string,mixed> */
    private function decode(string $value): array
    {
        try {
            $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Commercial catalogue definition is unavailable.', previous: $exception);
        }
        if (! is_array($decoded) || array_is_list($decoded)) {
            throw new InvalidArgumentException('Commercial catalogue definition is unavailable.');
        }

        $result = [];
        foreach ($decoded as $key => $item) {
            if (! is_string($key)) {
                throw new InvalidArgumentException('Commercial catalogue definition is unavailable.');
            }
            $result[$key] = $item;
        }

        return $result;
    }

    /** @param array<string,mixed> $snapshot */
    private function history(string $catalogueId, ?string $versionId, int $revision, string $action,
        CommercialCatalogueRecordState|CommercialCatalogueVersionState|null $from,
        CommercialCatalogueRecordState|CommercialCatalogueVersionState|null $to,
        CanonicalIdentifier $actor, string $reason, array $snapshot): void
    {
        DB::table('commercial_catalogue_history')->insert([
            'id' => CanonicalIdentifier::generate()->value, 'catalogue_id' => $catalogueId, 'version_id' => $versionId,
            'revision' => $revision, 'action' => $action, 'from_state' => $from?->value, 'to_state' => $to?->value,
            'actor_reference' => $actor->value, 'reason' => $reason, 'snapshot' => $this->json($snapshot),
            'recorded_at' => now(),
        ]);
    }

    /** @param array<string,mixed> $value */
    private function json(array $value): string
    {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Commercial catalogue history is unavailable.', previous: $exception);
        }
    }

    private function requireReason(string $reason): void
    {
        if ($reason === '' || trim($reason) !== $reason || preg_match('//u', $reason) !== 1
            || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1 || mb_strlen($reason) > 500) {
            throw new InvalidArgumentException('Commercial catalogue reason is unavailable.');
        }
    }

    private function stringValue(mixed $value, string $label): string
    {
        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException($label.' is unavailable.');
        }

        return $value;
    }

    private function rowValue(object $row, string $field): mixed
    {
        return get_object_vars($row)[$field] ?? null;
    }

    private function integerValue(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        return 0;
    }
}
