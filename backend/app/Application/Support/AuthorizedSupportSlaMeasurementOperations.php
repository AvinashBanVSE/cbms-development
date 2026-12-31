<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Applies central authority and exact ticket binding before immutable SLA evidence is recorded. */
final readonly class AuthorizedSupportSlaMeasurementOperations
{
    public function __construct(
        private SupportSlaMeasurementLedger $ledger,
        private SupportTicketLedger $tickets,
        private AuthorityChangeGuard $authority,
        private ?SupportSlaCountableIntervalCalculator $intervalCalculator = null,
    ) {}

    /**
     * Derive countable elapsed seconds from the versioned policy and exact intervals before recording evidence.
     *
     * @param list<SupportSlaInterval> $countableIntervals
     * @param list<SupportSlaInterval> $customerWaitIntervals
     */
    public function recordFromIntervals(
        CanonicalIdentifier $measurement,
        CanonicalIdentifier $ticket,
        int $ticketRevision,
        string $cycleReference,
        SupportSlaThresholdPolicy $policy,
        string $policyReference,
        string $policyVersion,
        string $calendarReference,
        string $calendarVersion,
        string $calendarTimezone,
        CarbonImmutable $start,
        DateTimeInterface $eventAt,
        array $countableIntervals,
        array $customerWaitIntervals,
        SupportSlaMeasurementOutcome $outcome,
        string $idempotencyKey,
        CanonicalIdentifier $actor,
        string $reason,
        ?string $providerAgreementReference = null,
        ?int $providerAgreementVersion = null,
    ): CanonicalIdentifier {
        return DB::transaction(function () use (
            $measurement, $ticket, $ticketRevision, $cycleReference, $policy, $policyReference, $policyVersion,
            $calendarReference, $calendarVersion, $calendarTimezone, $start, $eventAt, $countableIntervals,
            $customerWaitIntervals, $outcome, $idempotencyKey, $actor, $reason,
            $providerAgreementReference, $providerAgreementVersion,
        ): CanonicalIdentifier {
            $end = CarbonImmutable::instance($eventAt);
            $calculator = $this->intervalCalculator ?? new SupportSlaCountableIntervalCalculator;
            $intervalEvidence = $calculator->intervalEvidence($start, $end, $countableIntervals, $customerWaitIntervals);
            $elapsedSeconds = $calculator->secondsForEvidence($intervalEvidence, $policy->customerWaitPauses);
            if (($outcome === SupportSlaMeasurementOutcome::Breached && ! $policy->isBreached($elapsedSeconds))
                || ($outcome === SupportSlaMeasurementOutcome::Met && $policy->isBreached($elapsedSeconds))) {
                throw new InvalidArgumentException('Support SLA measurement outcome conflicts with policy target.');
            }

            $recorded = $this->record(
                $measurement, $ticket, $ticketRevision, $cycleReference, $policy->cycleType, $outcome,
                $policyReference, $policyVersion, $calendarReference, $calendarVersion, $calendarTimezone,
                $eventAt, $elapsedSeconds, $idempotencyKey, $actor, $reason,
                $providerAgreementReference, $providerAgreementVersion,
            );
            $this->ledger->recordIntervalEvidence($recorded, $intervalEvidence);

            return $recorded;
        });
    }

    /** Derive countable time from the exact supplied calendar version and atomically persist its interval evidence. */
    public function recordFromCalendar(
        CanonicalIdentifier $measurement,
        CanonicalIdentifier $ticket,
        int $ticketRevision,
        string $cycleReference,
        SupportSlaThresholdPolicy $policy,
        string $policyReference,
        string $policyVersion,
        SupportSlaCalendarDefinition $calendar,
        string $calendarTimezone,
        CarbonImmutable $start,
        DateTimeInterface $eventAt,
        array $customerWaitIntervals,
        SupportSlaMeasurementOutcome $outcome,
        string $idempotencyKey,
        CanonicalIdentifier $actor,
        string $reason,
        ?string $providerAgreementReference = null,
        ?int $providerAgreementVersion = null,
    ): CanonicalIdentifier {
        if ($calendarTimezone !== SupportSlaCalendarDefinition::TIMEZONE) {
            throw new InvalidArgumentException('Support SLA calendar timezone is unavailable.');
        }
        $end = CarbonImmutable::instance($eventAt);

        return $this->recordFromIntervals(
            $measurement, $ticket, $ticketRevision, $cycleReference, $policy,
            $policyReference, $policyVersion, $calendar->reference, $calendar->version,
            $calendarTimezone, $start, $eventAt, $calendar->intervalsBetween($start, $end),
            $customerWaitIntervals, $outcome, $idempotencyKey, $actor, $reason,
            $providerAgreementReference, $providerAgreementVersion,
        );
    }

    public function record(
        CanonicalIdentifier $measurement,
        CanonicalIdentifier $ticket,
        int $ticketRevision,
        string $cycleReference,
        SupportSlaCycleType $cycleType,
        SupportSlaMeasurementOutcome $outcome,
        string $policyReference,
        string $policyVersion,
        string $calendarReference,
        string $calendarVersion,
        string $calendarTimezone,
        DateTimeInterface $eventAt,
        ?int $elapsedSeconds,
        string $idempotencyKey,
        CanonicalIdentifier $actor,
        string $reason,
        ?string $providerAgreementReference = null,
        ?int $providerAgreementVersion = null,
    ): CanonicalIdentifier {
        if (($providerAgreementReference === null) !== ($providerAgreementVersion === null)
            || ($providerAgreementReference !== null && ($providerAgreementReference === ''
                || trim($providerAgreementReference) !== $providerAgreementReference
                || mb_strlen($providerAgreementReference) > 150 || $providerAgreementVersion === null
                || $providerAgreementVersion < 1))) {
            throw new InvalidArgumentException('Support SLA Provider Agreement binding is unavailable.');
        }

        return DB::transaction(function () use (
            $measurement, $ticket, $ticketRevision, $cycleReference, $cycleType, $outcome,
            $policyReference, $policyVersion, $calendarReference, $calendarVersion, $calendarTimezone,
            $eventAt, $elapsedSeconds, $idempotencyKey, $actor, $reason,
            $providerAgreementReference, $providerAgreementVersion,
        ): CanonicalIdentifier {
            SecurityChangeFence::acquire();
            $before = $this->tickets->snapshot($ticket);
            $this->authority->verify('support_sla_measurements.record', $actor, $before, [
                ...$before,
                'record_family' => 'support', 'record_type' => 'support_ticket_sla_measurement',
                'record_id' => $measurement->value, 'ticket_id' => $ticket->value,
                'ticket_revision' => $ticketRevision, 'cycle_reference' => $cycleReference,
                'cycle_type' => $cycleType->value, 'outcome' => $outcome->value,
                'policy_reference' => $policyReference, 'policy_version' => $policyVersion,
                'calendar_reference' => $calendarReference, 'calendar_version' => $calendarVersion,
                'provider_agreement_reference' => $providerAgreementReference,
                'provider_agreement_version' => $providerAgreementVersion,
                'calendar_timezone' => $calendarTimezone, 'event_at' => $eventAt->format(DATE_ATOM),
                'elapsed_seconds' => $elapsedSeconds,
            ], $reason);

            return $this->ledger->record(
                $measurement, $ticket, $ticketRevision, $cycleReference, $cycleType, $outcome,
                $policyReference, $policyVersion, $calendarReference, $calendarVersion, $calendarTimezone,
                $eventAt, $elapsedSeconds, $idempotencyKey, $actor, $reason,
                $providerAgreementReference, $providerAgreementVersion,
            );
        });
    }
}
