<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Database\DatabaseRow;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Resolves only the exact provider or organization designation and eligible designated account. */
final readonly class DatabaseNotificationDesignatedAdministratorEligibilityReader implements NotificationDesignatedAdministratorEligibilityReader
{
    public function __construct(private NotificationSpecificUserEligibilityReader $accounts) {}

    public function designatedAdministrator(
        string $context,
        string $contextReference,
        string $purpose,
        string $eventTimeBasis,
        ?CarbonImmutable $occurredAt,
    ): ?NotificationRecipientCandidate {
        if (! in_array($context, ['provider', 'organization'], true)
            || ! in_array($eventTimeBasis, ['event', 'current_authorized'], true)
            || ($eventTimeBasis === 'event' && $occurredAt === null)
            || preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $purpose) !== 1) {
            return null;
        }
        try {
            $scope = CanonicalIdentifier::fromString($contextReference);
        } catch (\InvalidArgumentException) {
            return null;
        }
        $kind = $context === 'organization' ? 'customer' : 'provider';
        $at = $eventTimeBasis === 'event' ? $occurredAt->utc() : CarbonImmutable::now('UTC');
        $designation = DB::table('administrative_designations')->where('context_kind', $kind)
            ->where('business_id', $scope->value)->first(['id', 'account_id', 'version', 'created_at']);
        if ($designation === null || CarbonImmutable::parse(DatabaseRow::string($designation, 'created_at'))->greaterThan($at)) {
            return null;
        }
        $accountReference = DatabaseRow::string($designation, 'account_id');
        $designationVersion = DatabaseRow::integer($designation, 'version');
        if ($eventTimeBasis === 'event') {
            $replacements = DB::table('administrative_designation_history')
                ->where('designation_id', DatabaseRow::string($designation, 'id'))
                ->where('recorded_at', '>', $at)->orderByDesc('version')
                ->get(['previous_account_id', 'version']);
            foreach ($replacements as $replacement) {
                $accountReference = DatabaseRow::string($replacement, 'previous_account_id');
                $designationVersion = DatabaseRow::integer($replacement, 'version') - 1;
            }
            // Event-time designation identifies the intended candidate, but a
            // replaced designation no longer authorizes a new delivery.
            if ($accountReference !== DatabaseRow::string($designation, 'account_id')) {
                return null;
            }
        }
        $candidate = $this->accounts->eligibleCandidate(
            $accountReference, $context, $scope->value, $purpose, $eventTimeBasis,
            $eventTimeBasis === 'event' ? $at : null,
        );
        if ($candidate === null) {
            return null;
        }
        $evidence = 'notification-designation.sha256:'.hash('sha256', implode("\0", [
            DatabaseRow::string($designation, 'id'), (string) $designationVersion,
            $accountReference, $candidate->eligibilityEvidenceReference,
        ]));

        return new NotificationRecipientCandidate($candidate->reference, $context, $scope->value, $evidence);
    }
}
