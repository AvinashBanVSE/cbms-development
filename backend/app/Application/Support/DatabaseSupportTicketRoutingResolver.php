<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Application\Communication\DatabaseNotificationSpecificUserEligibilityReader;
use App\Application\Communication\NotificationSpecificUserEligibilityReader;
use App\Shared\Database\DatabaseRow;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Resolves customer and provider ticket routing from current canonical records. */
final readonly class DatabaseSupportTicketRoutingResolver implements SupportTicketRoutingResolver
{
    private NotificationSpecificUserEligibilityReader $requesters;

    public function __construct(?NotificationSpecificUserEligibilityReader $requesters = null)
    {
        $this->requesters = $requesters ?? new DatabaseNotificationSpecificUserEligibilityReader;
    }

    public function resolve(
        string $requesterReference,
        string $accountContextReference,
        string $scopeReference,
        string $affectedEntityReference,
    ): SupportTicketRoutingEvidence
    {
        if (DB::transactionLevel() < 1) {
            throw new InvalidArgumentException('Support ticket routing requires its owning transaction.');
        }
        try {
            $requester = CanonicalIdentifier::fromString($requesterReference);
            $scope = CanonicalIdentifier::fromString($scopeReference);
            $accountContext = CanonicalIdentifier::fromString($accountContextReference);
            $affected = CanonicalIdentifier::fromString($affectedEntityReference);
        } catch (InvalidArgumentException $exception) {
            throw new InvalidArgumentException('Support ticket routing evidence is unavailable.', previous: $exception);
        }
        SecurityChangeFence::acquire();
        $mainPortal = $this->installedMainPortal();
        if ($mainPortal !== null && $accountContext->value === $mainPortal
            && $scope->value === $mainPortal && $affected->value === $mainPortal) {
            $eligibleRequester = $this->requesters->eligibleCandidate(
                $requester->value, 'main', $mainPortal,
                'support.ticket', 'current_authorized', null,
            );
            if ($eligibleRequester === null || $eligibleRequester->reference !== $requester->value
                || $eligibleRequester->context !== 'main' || $eligibleRequester->contextReference !== $mainPortal) {
                throw new InvalidArgumentException('Support ticket routing evidence is unavailable.');
            }

            return new SupportTicketRoutingEvidence(
                $requester->value,
                $eligibleRequester->eligibilityEvidenceReference,
                $mainPortal,
                $mainPortal,
                $mainPortal,
                $mainPortal,
                null,
                $mainPortal,
                SupportTicketContext::PlatformInternal,
            );
        }
        $entity = DB::table('business_entities')->where('id', $affected->value)->sharedLock()
            ->first(['id', 'kind', 'state', 'parent_organization_id']);
        if ($entity === null || DatabaseRow::string($entity, 'state') !== 'Active') {
            throw new InvalidArgumentException('Support ticket routing evidence is unavailable.');
        }
        $kind = DatabaseRow::string($entity, 'kind');
        if ($kind === 'provider') {
            if ($scope->value !== $affected->value || $accountContext->value !== $affected->value) {
                throw new InvalidArgumentException('Support ticket routing evidence is unavailable.');
            }
            $eligibleRequester = $this->requesters->eligibleCandidate(
                $requester->value, 'provider', $affected->value,
                'support.ticket', 'current_authorized', null,
            );
            if ($eligibleRequester === null || $eligibleRequester->reference !== $requester->value
                || $eligibleRequester->context !== 'provider'
                || $eligibleRequester->contextReference !== $affected->value || $mainPortal === null) {
                throw new InvalidArgumentException('Support ticket routing evidence is unavailable.');
            }

            return new SupportTicketRoutingEvidence(
                $requester->value,
                $eligibleRequester->eligibilityEvidenceReference,
                $accountContext->value,
                $scope->value,
                $affected->value,
                $mainPortal,
                null,
                $affected->value,
                SupportTicketContext::Provider,
            );
        }
        $organization = match ($kind) {
            'organization' => $affected->value,
            'distributor', 'shop' => DatabaseRow::nullableString($entity, 'parent_organization_id'),
            default => null,
        };
        if ($organization === null || $scope->value !== $affected->value
            || $accountContext->value !== $organization
            || ! DB::table('business_entities')->where('id', $organization)->where('kind', 'organization')
                ->where('state', 'Active')->sharedLock()->exists()) {
            throw new InvalidArgumentException('Support ticket routing evidence is unavailable.');
        }
        $relationship = DB::table('service_provider_relationships')->where('organization_id', $organization)
            ->whereRaw('effective_at <= clock_timestamp()')->sharedLock()
            ->first(['provider_kind', 'sub_portal_id', 'version']);
        if ($relationship === null) {
            throw new InvalidArgumentException('Support ticket routing evidence is unavailable.');
        }
        $provider = match (DatabaseRow::string($relationship, 'provider_kind')) {
            'main' => $this->installedMainPortal(),
            'sub' => $this->activeProvider(DatabaseRow::nullableString($relationship, 'sub_portal_id')),
            default => null,
        };
        if ($provider === null) {
            throw new InvalidArgumentException('Support ticket routing evidence is unavailable.');
        }
        $requesterContext = $kind === 'organization' ? 'organization' : 'unit';
        $eligibleRequester = $this->requesters->eligibleCandidate(
            $requester->value, $requesterContext, $affected->value,
            'support.ticket', 'current_authorized', null,
        );
        if ($eligibleRequester === null || $eligibleRequester->reference !== $requester->value
            || $eligibleRequester->context !== $requesterContext
            || $eligibleRequester->contextReference !== $affected->value) {
            throw new InvalidArgumentException('Support ticket requester eligibility is unavailable.');
        }

        return new SupportTicketRoutingEvidence(
            $requester->value,
            $eligibleRequester->eligibilityEvidenceReference,
            $accountContext->value,
            $scope->value,
            $affected->value,
            $provider,
            DatabaseRow::integer($relationship, 'version'),
            $provider,
            SupportTicketContext::Customer,
        );
    }

    private function installedMainPortal(): ?string
    {
        $portal = DB::table('main_portal_identity as portal')
            ->join('installation_controls as control', 'control.target_id', '=', 'portal.target_id')
            ->where('control.state', 'installed')->sharedLock()->value('portal.id');
        if (! is_string($portal)) {
            return null;
        }
        try {
            return CanonicalIdentifier::fromString($portal)->value;
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private function activeProvider(?string $reference): ?string
    {
        if ($reference === null) {
            return null;
        }
        $provider = DB::table('business_entities')->where('id', $reference)
            ->where('kind', 'provider')->where('state', 'Active')->sharedLock()->value('id');
        if (! is_string($provider)) {
            return null;
        }
        try {
            return CanonicalIdentifier::fromString($provider)->value;
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
