<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Commercial\CommercialAccountDefinition;
use App\Application\Commercial\CommercialAccountStore;
use App\Application\Commercial\CommercialCatalogueDefinition;
use App\Application\Commercial\CommercialCatalogueDefinitionStore;
use App\Application\Commercial\CommercialCatalogueRecordState;
use App\Application\Commercial\CommercialCatalogueRecordType;
use App\Application\Commercial\CommercialCatalogueVersionState;
use App\Application\Commercial\CommercialEntitlementEligibilityState;
use App\Application\Commercial\CommercialPolicyModel;
use App\Application\Commercial\CommercialProviderAgreementDefinition;
use App\Application\Commercial\CommercialSubscriptionDefinition;
use App\Application\Commercial\CommercialSubscriptionFamily;
use App\Application\Commercial\CommercialSubscriptionState;
use App\Application\Commercial\CommercialSupportEntitlementResolver;
use App\Application\Commercial\CommercialSupportPurpose;
use App\Application\Commercial\CommercialSupportSlaMeasurementAdapter;
use App\Application\Support\AuthorizedSupportSlaMeasurementOperations;
use App\Application\Support\SupportSlaCalendarDefinition;
use App\Application\Support\SupportSlaCalendarVersionLedger;
use App\Application\Support\SupportSlaCycleType;
use App\Application\Support\SupportSlaInterval;
use App\Application\Support\SupportSlaMeasurementLedger;
use App\Application\Support\SupportSlaMeasurementOutcome;
use App\Application\Support\SupportSlaPolicyVersionLedger;
use App\Application\Support\SupportTicketContext;
use App\Application\Support\SupportTicketLedger;
use App\Application\Support\SupportTicketRoutingEvidence;
use App\Application\Support\SupportTicketRoutingResolver;
use App\Domain\AccountIdentity\AccountState;
use App\Domain\BusinessIdentity\BusinessState;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\CommercialSubscriptionTestSupport;
use Tests\TestCase;

final class CommercialSupportEntitlementResolverTest extends TestCase implements AuthorityChangeGuard
{
    use DatabaseTransactions;

    public function verify(string $operation, ?CanonicalIdentifier $actor, array $before, array $after, string $reason): void
    {
        SecurityChangeFence::assertHeld();
        self::assertNotNull($actor);
        self::assertNotSame('', trim($reason));
    }

    public function test_allows_premium_support_only_for_an_effective_registered_entitlement(): void
    {
        [$actor, $subscription] = $this->subscriptionWithEntitlement();

        $decision = (new CommercialSupportEntitlementResolver)->resolve($subscription, 'support.premium');

        self::assertTrue($decision->allowed);
        self::assertSame(CommercialEntitlementEligibilityState::Effective, $decision->eligibility->state);
        self::assertSame('support.premium', $decision->eligibility->entitlementReference);
    }

    public function test_restricts_premium_support_when_the_subscription_is_suspended(): void
    {
        [$actor, $subscription] = $this->subscriptionWithEntitlement();
        CommercialSubscriptionTestSupport::store($this)->transition($subscription, 2,
            CommercialSubscriptionState::Suspended, $actor, 'suspend premium support subscription');

        $decision = (new CommercialSupportEntitlementResolver)->resolve($subscription, 'support.premium');

        self::assertFalse($decision->allowed);
        self::assertSame(CommercialEntitlementEligibilityState::Restricted, $decision->eligibility->state);
    }

    public function test_does_not_grant_premium_support_for_an_unregistered_entitlement(): void
    {
        [, $subscription] = $this->subscriptionWithEntitlement();

        $decision = (new CommercialSupportEntitlementResolver)->resolve($subscription, 'support.missing');

        self::assertFalse($decision->allowed);
        self::assertSame(CommercialEntitlementEligibilityState::Missing, $decision->eligibility->state);
    }

    public function test_does_not_grant_premium_support_when_the_published_value_is_false_or_missing(): void
    {
        foreach ([false, null] as $configuredValue) {
            [, $subscription] = $this->subscriptionWithEntitlement(configuredValue: $configuredValue);

            $decision = (new CommercialSupportEntitlementResolver)->resolve($subscription, 'support.premium');

            self::assertFalse($decision->allowed);
        }
    }

    public function test_basic_support_intersects_every_subscription_account_entity_state_and_registered_purpose(): void
    {
        $resolver = new CommercialSupportEntitlementResolver;
        $allPurposes = CommercialSupportPurpose::cases();

        foreach (CommercialSubscriptionState::cases() as $subscription) {
            $subscriptionPurposes = match ($subscription) {
                CommercialSubscriptionState::PendingActivation => [
                    CommercialSupportPurpose::Intake, CommercialSupportPurpose::Activation,
                    CommercialSupportPurpose::ContractSupport,
                ],
                CommercialSubscriptionState::Trial, CommercialSubscriptionState::GracePeriod,
                CommercialSubscriptionState::Active => $allPurposes,
                CommercialSubscriptionState::Suspended => [
                    CommercialSupportPurpose::Billing, CommercialSupportPurpose::Renewal,
                    CommercialSupportPurpose::Security, CommercialSupportPurpose::Restoration,
                ],
                CommercialSubscriptionState::Expired => [
                    CommercialSupportPurpose::Renewal, CommercialSupportPurpose::Billing,
                    CommercialSupportPurpose::DataGovernance, CommercialSupportPurpose::Closure,
                ],
                CommercialSubscriptionState::Cancelled => [
                    CommercialSupportPurpose::RemainingObligation, CommercialSupportPurpose::Complaint,
                ],
            };
            foreach (AccountState::cases() as $account) {
                $accountPurposes = match ($account) {
                    AccountState::Active => $allPurposes,
                    AccountState::Locked => [CommercialSupportPurpose::Recovery],
                    AccountState::PendingVerification => [
                        CommercialSupportPurpose::Setup, CommercialSupportPurpose::Verification,
                        CommercialSupportPurpose::Intake,
                    ],
                    AccountState::Suspended, AccountState::Deactivated => array_values(array_filter(
                        $allPurposes, static fn (CommercialSupportPurpose $purpose): bool => $purpose !== CommercialSupportPurpose::Ordinary,
                    )),
                    AccountState::Terminated => [],
                };
                foreach (BusinessState::cases() as $entity) {
                    $entityPurposes = match ($entity) {
                        BusinessState::Active => $allPurposes,
                        BusinessState::Draft, BusinessState::PendingVerification, BusinessState::Deactivated => array_values(array_filter($allPurposes, static fn (CommercialSupportPurpose $purpose): bool => $purpose !== CommercialSupportPurpose::Ordinary,
                        )),
                        BusinessState::Suspended => [
                            CommercialSupportPurpose::Restoration, CommercialSupportPurpose::Complaint,
                            CommercialSupportPurpose::Security,
                        ],
                        BusinessState::Closed => [
                            CommercialSupportPurpose::Historical, CommercialSupportPurpose::Financial,
                            CommercialSupportPurpose::DataGovernance,
                        ],
                    };
                    foreach ($allPurposes as $purpose) {
                        $contractPurposes = in_array($subscription, [
                            CommercialSubscriptionState::Trial, CommercialSubscriptionState::GracePeriod,
                        ], true) ? [$purpose] : [];
                        $expected = in_array($purpose, $subscriptionPurposes, true)
                            && in_array($purpose, $accountPurposes, true)
                            && in_array($purpose, $entityPurposes, true);
                        $actual = $resolver->basicApplicable(
                            $subscription, $account, $entity, $purpose, [$purpose], $contractPurposes,
                            $purpose !== CommercialSupportPurpose::Ordinary,
                        );

                        self::assertSame($expected, $actual,
                            $subscription->value.' / '.$account->value.' / '.$entity->value.' / '
                            .$purpose->name.' must follow the registered support-purpose intersection.');
                    }
                }
            }
        }
    }

    public function test_basic_support_requires_independent_purpose_authority_and_a_qualified_restricted_route(): void
    {
        $resolver = new CommercialSupportEntitlementResolver;
        self::assertFalse($resolver->basicApplicable(
            CommercialSubscriptionState::Active, AccountState::Active, BusinessState::Active,
            CommercialSupportPurpose::Ordinary, [], [], false,
        ));
        self::assertFalse($resolver->basicApplicable(
            CommercialSubscriptionState::Active, AccountState::Active, BusinessState::Active,
            CommercialSupportPurpose::Complaint, [CommercialSupportPurpose::Complaint], [], false,
        ));
        self::assertFalse($resolver->basicApplicable(
            CommercialSubscriptionState::Trial, AccountState::Active, BusinessState::Active,
            CommercialSupportPurpose::Intake, [CommercialSupportPurpose::Intake], [], true,
        ));
    }

    public function test_premium_catalogue_inclusion_alone_never_selects_a_contractual_target(): void
    {
        [, $id] = $this->subscriptionWithEntitlement();
        self::assertNull((new CommercialSupportEntitlementResolver)->premiumSla($id,
            'organization:support-1', 'commercial-account:support-1', SupportSlaCycleType::Resolution));
    }

    public function test_premium_sla_terms_must_be_within_the_current_provider_agreement(): void
    {
        $start = CarbonImmutable::parse('2028-01-01T00:00:00Z');
        $this->travelTo($start);
        $cycle = SupportSlaCycleType::Resolution;
        [, $subscription] = $this->subscriptionWithEntitlement([$cycle->value => [
            'policy_reference' => 'test.unapproved-policy', 'policy_version' => 'v1', 'target_seconds' => 600,
            'calendar_reference' => 'test.calendar', 'calendar_version' => 'v1', 'calendar_timezone' => 'Asia/Kolkata',
        ]], ['terms.unapproved.v1']);

        self::assertNull((new CommercialSupportEntitlementResolver)->premiumSla(
            $subscription, 'organization:support-1', 'commercial-account:support-1', $cycle,
        ));
    }

    public function test_premium_sla_uses_the_exact_agreement_version_bound_to_accepted_subscription_terms(): void
    {
        $start = CarbonImmutable::parse('2028-02-01T00:00:00Z');
        $this->travelTo($start);
        $cycle = SupportSlaCycleType::Resolution;
        [$actor, $subscription] = $this->subscriptionWithEntitlement([$cycle->value => [
            'policy_reference' => 'test.pinned-policy', 'policy_version' => 'v1', 'target_seconds' => 600,
            'calendar_reference' => 'test.pinned-calendar', 'calendar_version' => 'v1',
            'calendar_timezone' => 'Asia/Kolkata',
        ]]);

        $catalogue = new CommercialCatalogueDefinitionStore($this);
        $oldAgreementId = $this->stringValue(DB::table('commercial_catalogues')
            ->where('stable_reference', 'agreement.support-provider')->value('id'));
        $catalogue->transitionCatalogue(CanonicalIdentifier::fromString($oldAgreementId),
            CommercialCatalogueRecordState::Inactive, $actor, 'retire agreement from new sale');
        $currentAgreement = new CommercialProviderAgreementDefinition(
            'provider.main', CommercialPolicyModel::DirectSales, ['customer.support-plan'], ['terms.support.v1'],
            'portal.current-seller', 'portal.current-issuer', 'portal.current-collector',
            'provider.current-beneficiary', 'INR', $start->subYears(1)->toDateTimeImmutable(),
            $start->addYears(2)->toDateTimeImmutable(),
        );
        $currentVersion = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::ProviderAgreement, 'agreement.support-provider-current', 1,
            $currentAgreement->toArray(),
        ), $actor, 'register current agreement for future offers');
        $catalogue->transitionVersion($currentVersion, 1, CommercialCatalogueVersionState::Published, $actor,
            'publish current agreement for future offers');
        $currentAgreementId = $this->stringValue(DB::table('commercial_catalogues')
            ->where('stable_reference', 'agreement.support-provider-current')->value('id'));
        $catalogue->transitionCatalogue(CanonicalIdentifier::fromString($currentAgreementId),
            CommercialCatalogueRecordState::Active, $actor, 'activate current agreement for future offers');
        (new SupportSlaPolicyVersionLedger)->define(CanonicalIdentifier::generate(), 'test.pinned-policy', 'v1',
            $cycle, 600, null, true, $start, $start->addDay(), $actor, 'register accepted SLA fixture policy');
        $this->registerCalendar('test.pinned-calendar', 'v1', $start, $start->addDay(), $actor);

        $sla = (new CommercialSupportEntitlementResolver)->premiumSla(
            $subscription, 'organization:support-1', 'commercial-account:support-1', $cycle,
        );

        self::assertNotNull($sla);
        self::assertSame('agreement.support-provider', $sla->providerAgreementReference);
        self::assertSame(1, $sla->providerAgreementVersion);
    }

    public function test_premium_measurement_requires_matching_contract_cycle_subject_and_calendar(): void
    {
        $start = CarbonImmutable::parse('2028-01-01T00:00:00Z');
        $this->travelTo($start);
        $cycle = SupportSlaCycleType::Resolution;
        [$actor, $id] = $this->subscriptionWithEntitlement([$cycle->value => [
            'policy_reference' => 'test.policy', 'policy_version' => 'v1', 'target_seconds' => 600,
            'calendar_reference' => 'test.calendar', 'calendar_version' => 'v2', 'calendar_timezone' => 'Asia/Kolkata',
        ]]);
        $resolver = new CommercialSupportEntitlementResolver;
        self::assertNull((new CommercialSupportEntitlementResolver)->premiumSla($id, 'organization:support-1', 'commercial-account:support-1', $cycle));
        (new SupportSlaPolicyVersionLedger)->define(CanonicalIdentifier::generate(), 'test.policy', 'v1',
            $cycle, 600, null, true, $start, $start->addDay(), $actor, 'register isolated contract fixture');
        $this->registerCalendar('test.calendar', 'v2', $start, $start->addDay(), $actor);
        self::assertNull($resolver->premiumSla($id, 'organization:other', 'commercial-account:support-1', $cycle));
        self::assertNull($resolver->premiumSla($id, 'organization:support-1', 'commercial-account:support-1',
            SupportSlaCycleType::Assignment));
        $sla = (new CommercialSupportEntitlementResolver)->premiumSla($id, 'organization:support-1', 'commercial-account:support-1', $cycle);
        self::assertNotNull($sla);
        self::assertSame(600, $sla->policy->targetSeconds);
        self::assertSame(90, $sla->seconds('test.calendar', 'v2', 'Asia/Kolkata', $start, $start->addMinutes(3),
            [new SupportSlaInterval($start, $start->addMinutes(2))],
            [new SupportSlaInterval($start, $start->addSeconds(30))]));
        $this->travelTo($start->addDay());
        self::assertNull((new CommercialSupportEntitlementResolver)->premiumSla($id, 'organization:support-1', 'commercial-account:support-1', $cycle));
        $this->expectExceptionMessage('calendar is unavailable');
        $sla->seconds('test.calendar', 'v3', 'Asia/Kolkata', $start, $start->addMinute(), [], []);
    }

    public function test_premium_sla_does_not_resolve_when_accepted_calendar_version_is_unregistered(): void
    {
        $start = CarbonImmutable::parse('2028-03-01T00:00:00Z');
        $this->travelTo($start);
        $cycle = SupportSlaCycleType::Resolution;
        [$actor, $subscription] = $this->subscriptionWithEntitlement([$cycle->value => [
            'policy_reference' => 'test.missing-calendar-policy', 'policy_version' => 'v1', 'target_seconds' => 600,
            'calendar_reference' => 'test.missing-calendar', 'calendar_version' => 'v1',
            'calendar_timezone' => 'Asia/Kolkata',
        ]]);
        (new SupportSlaPolicyVersionLedger)->define(CanonicalIdentifier::generate(),
            'test.missing-calendar-policy', 'v1', $cycle, 600, null, true,
            $start, $start->addDay(), $actor, 'register policy without its calendar');

        $this->expectExceptionMessage('Support SLA calendar version is unavailable.');
        (new CommercialSupportEntitlementResolver)->premiumSla(
            $subscription, 'organization:support-1', 'commercial-account:support-1', $cycle,
        );
    }

    public function test_records_premium_measurement_against_accepted_terms_and_exact_ticket_subject(): void
    {
        $start = CarbonImmutable::parse('2028-02-01T00:00:00Z');
        $this->travelTo($start);
        $cycle = SupportSlaCycleType::Resolution;
        [$actor, $subscription] = $this->subscriptionWithEntitlement([$cycle->value => [
            'policy_reference' => 'test.bound-policy', 'policy_version' => 'v1', 'target_seconds' => 600,
            'calendar_reference' => 'test.bound-calendar', 'calendar_version' => 'v2',
            'calendar_timezone' => 'Asia/Kolkata',
        ]]);
        (new SupportSlaPolicyVersionLedger)->define(CanonicalIdentifier::generate(), 'test.bound-policy', 'v1',
            $cycle, 600, null, true, $start, $start->addDay(), $actor, 'register accepted support contract policy');
        (new SupportSlaCalendarVersionLedger)->define(CanonicalIdentifier::generate(),
            new SupportSlaCalendarDefinition('test.bound-calendar', 'v2', [
                2 => [['start' => '05:00', 'end' => '06:00']],
            ]), $start->subDay(), $start->addSeconds(30), $actor, 'register accepted support contract calendar');
        (new SupportSlaCalendarVersionLedger)->define(CanonicalIdentifier::generate(),
            new SupportSlaCalendarDefinition('test.bound-calendar', 'v3', [
                2 => [['start' => '06:00', 'end' => '07:00']],
            ]), $start->addSeconds(30), $start->addDay(), $actor, 'activate later support calendar version');
        $tickets = new SupportTicketLedger;
        $ticket = CanonicalIdentifier::generate();
        $eligibilityEvidence = 'support-ticket-eligibility:premium-1';
        DB::transaction(fn () => $tickets->materializeSubmitted(
            $ticket, 'TKT-bound-premium-1', 'question', 'Premium support question', 'Support details.',
            'requester:premium-1', 'account-context:premium-1', 'scope:premium-1', 'organization:support-1',
            'provider.main', 'provider.main', 'support-ticket-key:premium-1', $actor,
            'submit ticket for accepted premium SLA', null, null, 7, $eligibilityEvidence,
            SupportTicketContext::Customer,
        ));
        $operations = new AuthorizedSupportSlaMeasurementOperations(new SupportSlaMeasurementLedger, $tickets, $this);
        $routing = new class implements SupportTicketRoutingResolver
        {
            public int $providerRelationshipVersion = 7;

            public function resolve(
                string $requesterReference,
                string $accountContextReference,
                string $scopeReference,
                string $affectedEntityReference,
            ): SupportTicketRoutingEvidence {
                return new SupportTicketRoutingEvidence(
                    $requesterReference, 'support-ticket-eligibility:premium-1', $accountContextReference,
                    $scopeReference, $affectedEntityReference, 'provider.main', $this->providerRelationshipVersion,
                    'provider.main', SupportTicketContext::Customer,
                );
            }
        };
        $adapter = new CommercialSupportSlaMeasurementAdapter(
            new CommercialSupportEntitlementResolver, $operations, routing: $routing,
        );
        $measurement = CanonicalIdentifier::generate();
        self::assertSame($measurement->value, $adapter->recordPremium(
            $subscription, $ticket, 1, 'organization:support-1', 'commercial-account:support-1', 'cycle:premium-1',
            $cycle, $start, $start->addMinute(), [new SupportSlaInterval($start, $start->addMinute())], [],
            SupportSlaMeasurementOutcome::Met, $measurement, 'support-sla-key:premium-1', $actor,
            'record measurement under accepted premium terms',
        )->value);
        self::assertDatabaseHas('support_ticket_sla_measurements', [
            'id' => $measurement->value, 'ticket_id' => $ticket->value,
            'policy_reference' => 'test.bound-policy', 'policy_version' => 'v1',
            'calendar_reference' => 'test.bound-calendar', 'calendar_version' => 'v2',
            'provider_agreement_reference' => 'agreement.support-provider', 'provider_agreement_version' => 1,
            'elapsed_seconds' => 60,
        ]);
        $forgedMeasurement = CanonicalIdentifier::generate();
        try {
            $adapter->recordPremium(
                $subscription, $ticket, 1, 'organization:support-1', 'commercial-account:support-1',
                'cycle:premium-forged-interval', $cycle, $start, $start->addMinute(),
                [new SupportSlaInterval($start->addMinutes(2), $start->addMinutes(3))], [],
                SupportSlaMeasurementOutcome::Met, $forgedMeasurement, 'support-sla-key:premium-forged-interval',
                $actor, 'reject intervals outside accepted calendar',
            );
            self::fail('Premium SLA measurement accepted caller intervals outside its accepted calendar.');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('Premium SLA calendar interval evidence is unavailable.', $exception->getMessage());
        }
        self::assertDatabaseMissing('support_ticket_sla_measurements', ['id' => $forgedMeasurement->value]);
        $routing->providerRelationshipVersion = 8;
        $staleRouteMeasurement = CanonicalIdentifier::generate();
        try {
            $adapter->recordPremium(
                $subscription, $ticket, 1, 'organization:support-1', 'commercial-account:support-1',
                'cycle:premium-stale-route', $cycle, $start, $start->addMinute(),
                [new SupportSlaInterval($start, $start->addMinute())], [], SupportSlaMeasurementOutcome::Met,
                $staleRouteMeasurement, 'support-sla-key:premium-stale-route', $actor,
                'reject a changed provider relationship generation',
            );
            self::fail('A premium SLA measurement accepted a stale provider relationship generation.');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('Premium SLA current provider route is unavailable.', $exception->getMessage());
        }
        self::assertDatabaseMissing('support_ticket_sla_measurements', ['id' => $staleRouteMeasurement->value]);
        $routing->providerRelationshipVersion = 7;
        DB::table('support_tickets')->where('id', $ticket->value)->update([
            'current_provider_reference' => 'provider.other',
        ]);
        try {
            $adapter->recordPremium(
                $subscription, $ticket, 1, 'organization:support-1', 'commercial-account:support-1',
                'cycle:premium-route-mismatch', $cycle, $start, $start->addMinute(),
                [new SupportSlaInterval($start, $start->addMinute())], [], SupportSlaMeasurementOutcome::Met,
                CanonicalIdentifier::generate(), 'support-sla-key:premium-route-mismatch', $actor,
                'reject commercial support route mismatch',
            );
            self::fail('A premium SLA measurement crossed the current provider route.');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('Premium SLA current provider route is unavailable.', $exception->getMessage());
        }
        DB::table('support_tickets')->where('id', $ticket->value)->update([
            'current_provider_reference' => 'provider.main',
        ]);
        $operations = new AuthorizedSupportSlaMeasurementOperations(
            new SupportSlaMeasurementLedger, $tickets, $this,
        );
        try {
            $operations->record(
                $measurement, $ticket, 1, 'cycle:premium-1', $cycle, SupportSlaMeasurementOutcome::Met,
                'test.bound-policy', 'v1', 'test.bound-calendar', 'v2', 'Asia/Kolkata',
                $start->addMinute(), 60, 'support-sla-key:premium-1', $actor,
                'reject conflicting Provider Agreement replay', 'agreement.other-provider', 1,
            );
            self::fail('A measurement replay with a different Provider Agreement was accepted.');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('Support SLA measurement idempotency binding conflicts.', $exception->getMessage());
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Premium SLA ticket binding is unavailable.');
        $adapter->recordPremium(
            $subscription, $ticket, 1, 'organization:other', 'commercial-account:support-1', 'cycle:premium-1',
            $cycle, $start, $start->addMinute(), [new SupportSlaInterval($start, $start->addMinute())], [],
            SupportSlaMeasurementOutcome::Met, CanonicalIdentifier::generate(), 'support-sla-key:premium-2', $actor,
            'reject a different support subject',
        );
    }

    /** @param array<string,mixed> $sla
     * @param  list<string>  $agreementTerms
     * @return array{CanonicalIdentifier,CanonicalIdentifier}
     */
    private function subscriptionWithEntitlement(
        array $sla = [],
        array $agreementTerms = ['terms.support.v1'],
        ?bool $configuredValue = true,
    ): array {
        $actor = CanonicalIdentifier::generate();
        $catalogue = new CommercialCatalogueDefinitionStore($this);
        $entitlementDefinition = [
            'value_type' => 'boolean', 'unit' => 'enabled', 'context' => 'customer', 'composition' => 'boolean',
        ];
        if ($configuredValue !== null) {
            $entitlementDefinition['configured_value'] = ['state' => 'finite', 'value' => $configuredValue];
        }
        $entitlement = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::Entitlement, 'support.premium', 1,
            $entitlementDefinition,
        ), $actor, 'register premium support entitlement');
        $catalogue->transitionVersion($entitlement, 1, CommercialCatalogueVersionState::Published, $actor,
            'publish premium support entitlement');
        $entitlementCatalogue = CanonicalIdentifier::fromString($this->stringValue(DB::table('commercial_catalogues')
            ->where('stable_reference', 'support.premium')->value('id')));
        $catalogue->transitionCatalogue($entitlementCatalogue, CommercialCatalogueRecordState::Active, $actor,
            'activate premium support entitlement');

        $product = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::Product, 'customer.support-plan', 1,
            ['family' => 'customer', 'module_references' => [], 'entitlement_references' => ['support.premium'],
                'capacity_references' => [], 'compatibility_references' => [], 'allowed_addon_types' => [],
                'restriction_references' => [], 'override_references' => []],
        ), $actor, 'register support product');
        $catalogue->transitionVersion($product, 1, CommercialCatalogueVersionState::Published, $actor,
            'publish support product');
        $productCatalogue = CanonicalIdentifier::fromString($this->stringValue(DB::table('commercial_catalogues')
            ->where('stable_reference', 'customer.support-plan')->value('id')));
        $catalogue->transitionCatalogue($productCatalogue, CommercialCatalogueRecordState::Active, $actor,
            'activate support product');

        $agreement = new CommercialProviderAgreementDefinition(
            'provider.main', CommercialPolicyModel::DirectSales, ['customer.support-plan'], $agreementTerms,
            'portal.seller', 'portal.issuer', 'portal.collector', 'provider.beneficiary', 'INR',
            new DateTimeImmutable('2020-01-01T00:00:00+00:00'),
            new DateTimeImmutable('2030-01-01T00:00:00+00:00'),
        );
        $agreementVersion = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::ProviderAgreement, 'agreement.support-provider', 1, $agreement->toArray(),
        ), $actor, 'register support Provider agreement');
        $catalogue->transitionVersion($agreementVersion, 1, CommercialCatalogueVersionState::Published,
            $actor, 'publish support Provider agreement');
        $agreementCatalogue = CanonicalIdentifier::fromString($this->stringValue(DB::table('commercial_catalogues')
            ->where('stable_reference', 'agreement.support-provider')->value('id')));
        $catalogue->transitionCatalogue($agreementCatalogue, CommercialCatalogueRecordState::Active,
            $actor, 'activate support Provider agreement');

        (new CommercialAccountStore($this))->register(new CommercialAccountDefinition(
            'commercial-account:support-1', 'provider.main',
        ), $actor, 'register support commercial account');
        $subscriptions = CommercialSubscriptionTestSupport::store($this);
        $acceptedTerms = [
            'terms_reference' => 'terms.support.v1',
            'provider_agreement_reference' => 'agreement.support-provider',
            'provider_agreement_version' => 1,
            'provider_agreement' => $agreement->toArray(),
        ];
        if ($sla !== []) {
            $acceptedTerms['support_sla'] = $sla;
        }
        $subscription = $subscriptions->createPending(new CommercialSubscriptionDefinition(
            CommercialSubscriptionFamily::Customer, 'organization:support-1', 'commercial-account:support-1',
            'customer.support-plan', 1, $acceptedTerms,
            new DateTimeImmutable('2020-01-01T00:00:00+00:00'), new DateTimeImmutable('2030-01-01T00:00:00+00:00'),
        ), $actor, 'create support subscription');
        CommercialSubscriptionTestSupport::activate($subscriptions, $subscription, 1, $actor,
            'activate support subscription');

        return [$actor, $subscription];
    }

    private function registerCalendar(
        string $reference,
        string $version,
        CarbonImmutable $effectiveFrom,
        CarbonImmutable $effectiveUntil,
        CanonicalIdentifier $actor,
    ): void {
        (new SupportSlaCalendarVersionLedger)->define(CanonicalIdentifier::generate(),
            new SupportSlaCalendarDefinition($reference, $version, [
                2 => [['start' => '05:00', 'end' => '06:00']],
            ]), $effectiveFrom, $effectiveUntil, $actor, 'register accepted support calendar fixture');
    }

    private function stringValue(mixed $value): string
    {
        if (! is_string($value) || $value === '') {
            self::fail('The expected support catalogue identity is unavailable.');
        }

        return $value;
    }
}
