<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Enumerates only directly bound accounts for the exact registered context. */
final readonly class DatabaseNotificationContextRecipientEligibilityReader implements NotificationContextRecipientEligibilityReader
{
    public function __construct(private NotificationSpecificUserEligibilityReader $accounts) {}

    public function eligibleInExactContext(
        string $context,
        string $contextReference,
        string $purpose,
        string $eventTimeBasis,
        ?CarbonImmutable $occurredAt,
    ): array {
        if (! in_array($eventTimeBasis, ['event', 'current_authorized'], true)
            || ($eventTimeBasis === 'event' && $occurredAt === null)
            || preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $purpose) !== 1) {
            return [];
        }
        try {
            $scope = CanonicalIdentifier::fromString($contextReference);
        } catch (\InvalidArgumentException) {
            return [];
        }
        $accountQuery = match ($context) {
            'main' => DB::table('main_account_bindings')->where('portal_id', $scope->value)->select('user_id'),
            'provider' => DB::table('provider_account_bindings')->where('provider_id', $scope->value)->select('user_id'),
            'organization' => DB::table('customer_account_bindings')->where('organization_id', $scope->value)->select('user_id'),
            'unit' => DB::table('user_business_associations')->where('unit_id', $scope->value)->select('user_id'),
            default => null,
        };
        if ($accountQuery === null) {
            return [];
        }
        $accountReferences = $accountQuery->distinct()->orderBy('user_id')->pluck('user_id');
        $candidates = [];
        foreach ($accountReferences as $accountReference) {
            if (! is_string($accountReference)) {
                continue;
            }
            $candidate = $this->accounts->eligibleCandidate(
                $accountReference, $context, $scope->value, $purpose, $eventTimeBasis,
                $eventTimeBasis === 'event' ? $occurredAt : null,
            );
            if ($candidate !== null) {
                $candidates[] = $candidate;
            }
        }
        usort($candidates, static fn (NotificationRecipientCandidate $left, NotificationRecipientCandidate $right): int =>
            strcmp($left->reference, $right->reference));

        return $candidates;
    }
}
