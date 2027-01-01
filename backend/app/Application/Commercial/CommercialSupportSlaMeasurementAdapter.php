<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Application\Support\AuthorizedSupportSlaMeasurementOperations;
use App\Application\Support\DatabaseSupportTicketRoutingResolver;
use App\Application\Support\SupportSlaCalendarVersionLedger;
use App\Application\Support\SupportSlaCycleType;
use App\Application\Support\SupportSlaInterval;
use App\Application\Support\SupportSlaMeasurementOutcome;
use App\Application\Support\SupportTicketContext;
use App\Application\Support\SupportTicketRoutingResolver;
use App\Shared\Database\DatabaseRow;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Binds accepted premium SLA terms to an exact support ticket before measurement. */
final readonly class CommercialSupportSlaMeasurementAdapter
{
    public function __construct(
        private CommercialSupportEntitlementResolver $commercial,
        private AuthorizedSupportSlaMeasurementOperations $measurements,
        private SupportSlaCalendarVersionLedger $calendars = new SupportSlaCalendarVersionLedger,
        private SupportTicketRoutingResolver $routing = new DatabaseSupportTicketRoutingResolver,
    ) {}

    /**
     * @param  list<SupportSlaInterval>  $countableIntervals
     * @param  list<SupportSlaInterval>  $customerWaitIntervals
     */
    public function recordPremium(
        CanonicalIdentifier $subscription,
        CanonicalIdentifier $ticket,
        int $ticketRevision,
        string $subjectReference,
        string $commercialAccountReference,
        string $cycleReference,
        SupportSlaCycleType $cycle,
        CarbonImmutable $start,
        DateTimeInterface $eventAt,
        array $countableIntervals,
        array $customerWaitIntervals,
        SupportSlaMeasurementOutcome $outcome,
        CanonicalIdentifier $measurement,
        string $idempotencyKey,
        CanonicalIdentifier $actor,
        string $reason,
    ): CanonicalIdentifier {
        return DB::transaction(function () use (
            $subscription, $ticket, $ticketRevision, $subjectReference, $commercialAccountReference,
            $cycleReference, $cycle, $start, $eventAt, $countableIntervals, $customerWaitIntervals,
            $outcome, $measurement, $idempotencyKey, $actor, $reason,
        ): CanonicalIdentifier {
            SecurityChangeFence::acquire();
            $row = DB::table('support_tickets')->where('id', $ticket->value)->lockForUpdate()->first();
            if ($row === null || DatabaseRow::integer($row, 'revision') !== $ticketRevision
                || DatabaseRow::string($row, 'affected_entity_reference') !== $subjectReference) {
                throw new InvalidArgumentException('Premium SLA ticket binding is unavailable.');
            }
            $ticketContext = SupportTicketContext::tryFrom(DatabaseRow::string($row, 'support_context_kind'));
            if ($ticketContext === null) {
                throw new InvalidArgumentException('Premium SLA current provider route is unavailable.');
            }
            $route = $this->routing->resolve(
                DatabaseRow::string($row, 'requester_reference'),
                DatabaseRow::string($row, 'account_context_reference'),
                DatabaseRow::string($row, 'scope_reference'),
                DatabaseRow::string($row, 'affected_entity_reference'),
            );
            if ($route->requesterReference !== DatabaseRow::string($row, 'requester_reference')
                || $route->requesterEligibilityEvidenceReference !== DatabaseRow::nullableString(
                    $row, 'requester_eligibility_evidence_reference')
                || $route->accountContextReference !== DatabaseRow::string($row, 'account_context_reference')
                || $route->scopeReference !== DatabaseRow::string($row, 'scope_reference')
                || $route->affectedEntityReference !== DatabaseRow::string($row, 'affected_entity_reference')
                || $route->providerReference !== DatabaseRow::string($row, 'current_provider_reference')
                || ($route->originalProviderReference ?? $route->providerReference)
                    !== DatabaseRow::string($row, 'original_provider_reference')
                || $route->providerRelationshipVersion !== DatabaseRow::nullableInteger(
                    $row, 'provider_relationship_version')
                || $route->ticketContext !== $ticketContext) {
                throw new InvalidArgumentException('Premium SLA current provider route is unavailable.');
            }
            $providerContext = DB::table('commercial_accounts')
                ->where('stable_reference', $commercialAccountReference)
                ->sharedLock()->value('provider_context_reference');
            if (! is_string($providerContext) || $providerContext === ''
                || DatabaseRow::string($row, 'current_provider_reference') !== $providerContext) {
                throw new InvalidArgumentException('Premium SLA current provider route is unavailable.');
            }
            $sla = $this->commercial->premiumSla($subscription, $subjectReference,
                $commercialAccountReference, $cycle);
            if ($sla === null) {
                throw new InvalidArgumentException('Premium SLA contract is unavailable.');
            }
            $calendar = $this->calendars->exactVersion($sla->calendarReference, $sla->calendarVersion);
            $calendarIntervals = $calendar->intervalsBetween($start, CarbonImmutable::instance($eventAt));
            if (! $this->sameIntervals($calendarIntervals, $countableIntervals)) {
                throw new InvalidArgumentException('Premium SLA calendar interval evidence is unavailable.');
            }

            return $this->measurements->recordFromCalendar(
                $measurement, $ticket, $ticketRevision, $cycleReference, $sla->policy,
                $sla->policyReference, $sla->policyVersion, $calendar,
                'Asia/Kolkata', $start, $eventAt, $customerWaitIntervals, $outcome, $idempotencyKey, $actor, $reason,
                $sla->providerAgreementReference, $sla->providerAgreementVersion,
            );
        }, 3);
    }

    /** @param list<SupportSlaInterval> $expected
     * @param  list<SupportSlaInterval>  $supplied
     */
    private function sameIntervals(array $expected, array $supplied): bool
    {
        if (! array_is_list($supplied) || count($expected) !== count($supplied)) {
            return false;
        }
        foreach ($expected as $index => $interval) {
            $candidate = $supplied[$index];
            if (! $candidate instanceof SupportSlaInterval
                || ! $candidate->start->equalTo($interval->start)
                || ! $candidate->end->equalTo($interval->end)) {
                return false;
            }
        }

        return true;
    }
}
