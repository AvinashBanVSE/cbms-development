<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Database\DatabaseRow;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Resolves exact role assignments from immutable role versions and assignment intervals. */
final readonly class DatabaseNotificationRoleRecipientEligibilityReader implements NotificationRoleRecipientEligibilityReader
{
    public function __construct(private NotificationSpecificUserEligibilityReader $accounts) {}

    public function eligibleCandidates(
        string $roleReference,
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
            $role = CanonicalIdentifier::fromString($roleReference);
            $scope = CanonicalIdentifier::fromString($contextReference);
        } catch (\InvalidArgumentException) {
            return [];
        }
        $ownerKinds = match ($context) {
            'main' => ['main'],
            'provider' => ['provider'],
            'organization' => ['organization'],
            'unit' => ['distributor', 'shop'],
            default => [],
        };
        if ($ownerKinds === []) {
            return [];
        }
        $at = $eventTimeBasis === 'event' ? $occurredAt->utc() : CarbonImmutable::now('UTC');
        $roleQuery = DB::table('authorization_roles')->where('id', $role->value)
            ->where('owner_id', $scope->value)->whereIn('owner_kind', $ownerKinds);
        $roleRow = $roleQuery->first(['owner_kind', 'state', 'version']);
        if ($roleRow === null || DatabaseRow::string($roleRow, 'state') !== 'Active') {
            return [];
        }
        if ($eventTimeBasis === 'current_authorized') {
            $roleVersion = DatabaseRow::integer($roleRow, 'version');
        } else {
            $version = DB::table('authorization_role_versions')->where('role_id', $role->value)
                ->where('recorded_at', '<=', $at)->orderByDesc('recorded_at')->orderByDesc('version')
                ->first(['state', 'version']);
            if ($version === null || DatabaseRow::string($version, 'state') !== 'Active') {
                return [];
            }
            $roleVersion = DatabaseRow::integer($version, 'version');
        }

        $assignments = DB::table('authorization_role_assignments')->where('role_id', $role->value)
            // Event-time membership determines who was eligible when the event
            // occurred, but a terminated assignment cannot authorize dispatch now.
            ->whereNull('ended_at')
            ->where('created_at', '<=', $at)
            ->where(static function ($query) use ($at): void {
                $query->whereNull('ended_at')->orWhere('ended_at', '>', $at);
            })->orderBy('account_id')->get(['id', 'account_id', 'created_at', 'ended_at']);
        $candidates = [];
        foreach ($assignments as $assignment) {
            $candidate = $this->accounts->eligibleCandidate(
                DatabaseRow::string($assignment, 'account_id'), $context, $scope->value,
                $purpose, $eventTimeBasis, $eventTimeBasis === 'event' ? $at : null,
            );
            if ($candidate === null) {
                continue;
            }
            $evidence = 'notification-role.sha256:'.hash('sha256', implode("\0", [
                $role->value, DatabaseRow::string($roleRow, 'owner_kind'), (string) $roleVersion,
                (string) DatabaseRow::integer($roleRow, 'version'),
                DatabaseRow::string($assignment, 'id'), DatabaseRow::string($assignment, 'created_at'),
                DatabaseRow::nullableString($assignment, 'ended_at') ?? '', $candidate->eligibilityEvidenceReference,
            ]));
            $candidates[] = new NotificationRecipientCandidate(
                $candidate->reference, $context, $scope->value, $evidence,
            );
        }

        return $candidates;
    }
}
