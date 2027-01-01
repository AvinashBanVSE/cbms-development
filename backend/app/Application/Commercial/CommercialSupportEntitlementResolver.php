<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Application\Support\SupportSlaCycleType;
use App\Application\Support\SupportSlaThresholdPolicy;
use App\Domain\AccountIdentity\AccountState;
use App\Domain\BusinessIdentity\BusinessState;
use App\Shared\Database\DatabaseRow;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Applies the central entitlement resolver to the premium-support boundary. */
final readonly class CommercialSupportEntitlementResolver
{
    public function __construct(
        private CommercialEntitlementEligibilityResolver $eligibility = new CommercialEntitlementEligibilityResolver,
        private CommercialSupportSlaCalendarEligibility $calendarEligibility = new FailClosedCommercialSupportSlaCalendarEligibility,
    ) {}

    public function resolve(
        CanonicalIdentifier $subscription,
        string $entitlementReference,
        ?CarbonImmutable $at = null,
    ): CommercialSupportEntitlementDecision {
        $eligibility = $this->eligibility->resolve($subscription, $entitlementReference, $at);

        return new CommercialSupportEntitlementDecision(
            $entitlementReference === 'support.premium'
                && $eligibility->definition?->valueType === 'boolean'
                && $eligibility->definition->composition === CommercialEntitlementComposition::Boolean
                && $eligibility->state === CommercialEntitlementEligibilityState::Effective
                && $eligibility->configuredValue() === true,
            $eligibility,
        );
    }

    /**
     * SUP.R020–022, R039. Policy selection depends on server time and current persisted state.
     *
     * @phpstan-impure
     */
    public function premiumSla(CanonicalIdentifier $subscription, string $subject,
        string $account, SupportSlaCycleType $cycle): ?CommercialSupportSla
    {
        return DB::transaction(function () use ($subscription, $subject, $account, $cycle): ?CommercialSupportSla {
            SecurityChangeFence::acquire();
            $row = DB::table('commercial_subscriptions')->where('id', $subscription->value)
                ->where('subject_reference', $subject)->where('commercial_account_reference', $account)
                ->lockForUpdate()->first();
            if ($row === null) {
                return null;
            }
            $now = CarbonImmutable::now();
            if (! $this->resolve($subscription, 'support.premium', $now)->allowed) {
                return null;
            }
            if (! is_string($row->accepted_terms)) {
                throw new InvalidArgumentException('Support agreement is unavailable.');
            }
            $terms = json_decode($row->accepted_terms, true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($terms) || ! isset($terms['support_sla'])) {
                return null;
            }
            $accepted = new CommercialSubscriptionDefinition(
                CommercialSubscriptionFamily::from(DatabaseRow::string($row, 'family')), $subject, $account,
                DatabaseRow::string($row, 'product_reference'), DatabaseRow::integer($row, 'product_version'),
                $terms, CarbonImmutable::parse(DatabaseRow::string($row, 'effective_from')),
                $row->effective_until === null ? null : CarbonImmutable::parse(DatabaseRow::string($row, 'effective_until')),
            );
            if (! hash_equals(DatabaseRow::string($row, 'accepted_terms_fingerprint'), $accepted->termsFingerprint())) {
                throw new InvalidArgumentException('Support agreement integrity check failed.');
            }
            $termsReference = $this->reference($terms['terms_reference'] ?? null, 150);
            $providerContext = DB::table('commercial_accounts')->where('stable_reference', $account)
                ->sharedLock()->value('provider_context_reference');
            if (! is_string($providerContext)) {
                throw new InvalidArgumentException('Support agreement is unavailable.');
            }
            $agreementReference = $terms['provider_agreement_reference'] ?? null;
            $agreementVersion = $terms['provider_agreement_version'] ?? null;
            $agreementSnapshot = $terms['provider_agreement'] ?? null;
            if (! is_string($agreementReference) || ! is_int($agreementVersion) || ! is_array($agreementSnapshot)) {
                return null;
            }
            $agreement = (new CommercialProviderAgreementResolver)->resolveAccepted(
                $agreementReference, $agreementVersion, $providerContext,
                DatabaseRow::string($row, 'product_reference'),
            );
            try {
                $acceptedAgreement = CommercialProviderAgreementDefinition::fromArray($agreementSnapshot);
            } catch (InvalidArgumentException $exception) {
                throw new InvalidArgumentException('Support agreement integrity check failed.', previous: $exception);
            }
            if ($agreement->definition->toArray() !== $acceptedAgreement->toArray()) {
                throw new InvalidArgumentException('Support agreement integrity check failed.');
            }
            if (! in_array($termsReference, $agreement->definition->termReferences, true)) {
                return null;
            }
            $contract = $terms['support_sla'];
            if (! is_array($contract)) {
                throw new InvalidArgumentException('Support agreement is unavailable.');
            }
            $binding = $contract[$cycle->value] ?? null;
            if ($binding === null) {
                return null;
            }
            if (! is_array($binding) || ($binding['calendar_timezone'] ?? null) !== 'Asia/Kolkata'
                || ! is_int($binding['target_seconds'] ?? null) || $binding['target_seconds'] < 1) {
                throw new InvalidArgumentException('Support SLA terms are unavailable.');
            }
            $reference = $this->reference($binding['policy_reference'] ?? null, 150);
            $version = $this->reference($binding['policy_version'] ?? null, 80);
            $policy = DB::table('support_sla_policy_versions')->where('policy_reference', $reference)
                ->where('policy_version', $version)->where('cycle_type', $cycle->value)
                ->where('target_seconds', $binding['target_seconds'])
                ->where('effective_from', '<=', CommercialInstant::encode($now))
                ->whereRaw('(effective_until IS NULL OR effective_until > ?)', [CommercialInstant::encode($now)])
                ->first();
            if ($policy === null) {
                return null;
            }
            $calendarReference = $this->reference($binding['calendar_reference'] ?? null, 150);
            $calendarVersion = $this->reference($binding['calendar_version'] ?? null, 80);
            if (! $this->calendarEligibility->isEligible(
                $providerContext, DatabaseRow::string($row, 'product_reference'),
                $agreement->agreementReference, $agreement->agreementVersion,
                $reference, $version, $calendarReference, $calendarVersion,
                'Asia/Kolkata', $now,
            )) {
                return null;
            }

            return new CommercialSupportSla(
                $termsReference, $agreement->agreementReference, $agreement->agreementVersion,
                $reference, $version,
                $calendarReference,
                $calendarVersion,
                SupportSlaThresholdPolicy::fromStoredRow($policy),
            );
        }, 3);
    }

    private function reference(mixed $value, int $limit): string
    {
        if (! is_string($value) || $value === '' || trim($value) !== $value
            || mb_strlen($value) > $limit || preg_match('/[[:cntrl:]]/', $value)) {
            throw new InvalidArgumentException('Support contract reference is unavailable.');
        }

        return $value;
    }

    /**
     * SUP.R039–040. Narrow an independently authorized registered purpose for
     * the current user. A representative needs their own evaluated identity.
     * This commercial filter grants neither session access nor an SLA.
     *
     * @param  list<CommercialSupportPurpose>  $authorizedPurposes
     * @param  list<CommercialSupportPurpose>  $contractPurposes
     */
    public function basicApplicable(
        CommercialSubscriptionState $subscription,
        AccountState $account,
        BusinessState $entity,
        CommercialSupportPurpose $purpose,
        array $authorizedPurposes,
        array $contractPurposes,
        bool $qualifiedRestrictedRoute,
    ): bool {
        if (! in_array($purpose, $authorizedPurposes, true)
            || ($purpose !== CommercialSupportPurpose::Ordinary && ! $qualifiedRestrictedRoute)) {
            return false;
        }

        $restricted = $purpose !== CommercialSupportPurpose::Ordinary;
        $subscriber = match ($subscription) {
            CommercialSubscriptionState::Active => true,
            CommercialSubscriptionState::Trial, CommercialSubscriptionState::GracePeriod => in_array($purpose, $contractPurposes, true),
            CommercialSubscriptionState::PendingActivation => in_array($purpose, [
                CommercialSupportPurpose::Intake, CommercialSupportPurpose::Activation,
                CommercialSupportPurpose::ContractSupport,
            ], true),
            CommercialSubscriptionState::Suspended => in_array($purpose, [
                CommercialSupportPurpose::Billing, CommercialSupportPurpose::Renewal,
                CommercialSupportPurpose::Security, CommercialSupportPurpose::Restoration,
            ], true),
            CommercialSubscriptionState::Expired => in_array($purpose, [
                CommercialSupportPurpose::Renewal, CommercialSupportPurpose::Billing,
                CommercialSupportPurpose::DataGovernance, CommercialSupportPurpose::Closure,
            ], true),
            CommercialSubscriptionState::Cancelled => in_array($purpose, [
                CommercialSupportPurpose::RemainingObligation, CommercialSupportPurpose::Complaint,
            ], true),
        };
        $business = match ($entity) {
            BusinessState::Active => true,
            BusinessState::Draft, BusinessState::PendingVerification, BusinessState::Deactivated => $restricted,
            BusinessState::Suspended => in_array($purpose, [
                CommercialSupportPurpose::Restoration, CommercialSupportPurpose::Complaint,
                CommercialSupportPurpose::Security,
            ], true),
            BusinessState::Closed => in_array($purpose, [
                CommercialSupportPurpose::Historical, CommercialSupportPurpose::Financial,
                CommercialSupportPurpose::DataGovernance,
            ], true),
        };
        $user = match ($account) {
            AccountState::Active => true,
            AccountState::Locked => $purpose === CommercialSupportPurpose::Recovery,
            AccountState::PendingVerification => in_array($purpose, [
                CommercialSupportPurpose::Setup, CommercialSupportPurpose::Verification,
                CommercialSupportPurpose::Intake,
            ], true),
            AccountState::Suspended, AccountState::Deactivated => $restricted,
            AccountState::Terminated => false,
        };

        return $subscriber && $business && $user;
    }
}
