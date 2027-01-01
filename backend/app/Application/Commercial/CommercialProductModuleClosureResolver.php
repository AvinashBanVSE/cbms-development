<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/** Resolves the immutable, exact-version Module closure of one Published Product. */
final readonly class CommercialProductModuleClosureResolver
{
    /**
     * @return array<string,array{version:int,definition:CommercialModuleDefinition}>
     */
    public function resolveForPublishedProduct(CanonicalIdentifier $productVersion): array
    {
        if (DB::transactionLevel() < 1) {
            throw new InvalidArgumentException('Commercial Product Module closure requires an active transaction.');
        }
        $row = DB::table('commercial_catalogue_versions as versions')
            ->join('commercial_catalogues as catalogues', 'catalogues.id', '=', 'versions.catalogue_id')
            ->where('versions.id', $productVersion->value)
            ->where('versions.state', CommercialCatalogueVersionState::Published->value)
            ->where('catalogues.record_type', CommercialCatalogueRecordType::Product->value)
            ->sharedLock()->first(['versions.definition']);
        if ($row === null || ! is_string($row->definition)) {
            throw new InvalidArgumentException('Published Product Module closure is unavailable.');
        }
        try {
            $decoded = json_decode($row->definition, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Published Product Module closure is unavailable.', previous: $exception);
        }
        if (! is_array($decoded) || array_is_list($decoded)) {
            throw new InvalidArgumentException('Published Product Module closure is unavailable.');
        }
        $product = CommercialProductDefinition::fromArray($decoded);
        $supportedEntityTypes = match ($product->family) {
            CommercialSubscriptionFamily::ServiceProvider => ['provider'],
            CommercialSubscriptionFamily::Customer => ['organization', 'distributor', 'shop'],
        };

        $direct = [];
        foreach (DB::table('commercial_product_module_bindings')->where('product_version_id', $productVersion->value)
            ->sharedLock()->get(['module_reference', 'module_version']) as $binding) {
            $reference = $this->stringValue($binding->module_reference ?? null);
            if (isset($direct[$reference])) {
                throw new InvalidArgumentException('Published Product Module binding is unavailable.');
            }
            $direct[$reference] = $this->integerValue($binding->module_version ?? null);
        }
        if (count($direct) !== count($product->moduleReferences)
            || array_diff($product->moduleReferences, array_keys($direct)) !== []) {
            throw new InvalidArgumentException('Published Product Module binding is unavailable.');
        }

        $versions = [];
        foreach (DB::table('commercial_product_module_closure_bindings')
            ->where('product_version_id', $productVersion->value)->sharedLock()
            ->get(['module_reference', 'module_version']) as $binding) {
            $reference = $this->stringValue($binding->module_reference ?? null);
            if (isset($versions[$reference])) {
                throw new InvalidArgumentException('Published Product Module dependency binding is unavailable.');
            }
            $versions[$reference] = $this->integerValue($binding->module_version ?? null);
        }
        // A valid transitive closure contains at least each direct Product Module.
        if (count($versions) < count($product->moduleReferences)) {
            throw new InvalidArgumentException('Published Product Module dependency binding is unavailable.');
        }

        $resolved = [];
        foreach ($versions as $reference => $version) {
            $moduleRow = DB::table('commercial_catalogues as catalogues')
                ->join('commercial_catalogue_versions as module_versions',
                    'module_versions.catalogue_id', '=', 'catalogues.id')
                ->where('catalogues.record_type', CommercialCatalogueRecordType::Module->value)
                ->where('catalogues.stable_reference', $reference)
                ->where('module_versions.version', $version)
                ->where('module_versions.state', CommercialCatalogueVersionState::Published->value)
                ->sharedLock()->value('module_versions.definition');
            if (! is_string($moduleRow)) {
                throw new InvalidArgumentException('Published Product Module dependency version is unavailable.');
            }
            try {
                $moduleData = json_decode($moduleRow, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new InvalidArgumentException('Published Product Module dependency version is unavailable.',
                    previous: $exception);
            }
            if (! is_array($moduleData) || array_is_list($moduleData)) {
                throw new InvalidArgumentException('Published Product Module dependency version is unavailable.');
            }
            $module = CommercialModuleDefinition::fromArray($moduleData);
            if (array_intersect($module->supportedEntityTypes, $supportedEntityTypes) === []) {
                throw new InvalidArgumentException('Published Product Module dependency is not applicable to its family.');
            }
            $resolved[$reference] = ['version' => $version, 'definition' => $module];
        }
        foreach ($direct as $reference => $version) {
            if (($versions[$reference] ?? null) !== $version) {
                throw new InvalidArgumentException('Published Product Module binding conflicts with its dependency closure.');
            }
        }

        $visiting = [];
        $visited = [];
        $visit = function (string $reference) use (&$visit, &$visiting, &$visited, $resolved): void {
            if (isset($visiting[$reference])) {
                throw new InvalidArgumentException('Published Product Module dependency cycle is unavailable.');
            }
            if (isset($visited[$reference])) {
                return;
            }
            $module = $resolved[$reference]['definition'] ?? null;
            if (! $module instanceof CommercialModuleDefinition) {
                throw new InvalidArgumentException('Published Product Module dependency binding is unavailable.');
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
        if (count($visited) !== count($resolved)) {
            throw new InvalidArgumentException('Published Product Module dependency binding is unavailable.');
        }
        ksort($resolved);

        return $resolved;
    }

    private function stringValue(mixed $value): string
    {
        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException('Published Product Module binding is unavailable.');
        }

        return $value;
    }

    private function integerValue(mixed $value): int
    {
        if (is_int($value) && $value >= 1) {
            return $value;
        }
        if (is_string($value) && preg_match('/^[1-9][0-9]*$/D', $value) === 1) {
            $integer = filter_var($value, FILTER_VALIDATE_INT);
            if (is_int($integer) && $integer >= 1) {
                return $integer;
            }
        }

        throw new InvalidArgumentException('Published Product Module binding is unavailable.');
    }
}
