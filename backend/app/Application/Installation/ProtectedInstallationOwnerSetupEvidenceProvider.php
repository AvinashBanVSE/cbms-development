<?php

declare(strict_types=1);

namespace App\Application\Installation;

use App\Shared\Database\DatabaseRow;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Reads exact persisted owner-setup proofs without exposing credential material. */
final readonly class ProtectedInstallationOwnerSetupEvidenceProvider
{
    /**
     * @return array{
     *     accountBinding: ProtectedInstallationReadinessEvidenceComponent,
     *     emailVerification: ProtectedInstallationReadinessEvidenceComponent,
     *     credentialEstablishment: ProtectedInstallationReadinessEvidenceComponent,
     *     mfaEnrollment: ProtectedInstallationReadinessEvidenceComponent
     * }
     */
    public function collect(InstallationStagingPlan $plan): array
    {
        if (! hash_equals($plan->computedFingerprint(), $plan->inputFingerprint)) {
            throw new InvalidArgumentException('Protected installation owner evidence binding is unavailable.');
        }

        return DB::transaction(function () use ($plan): array {
            try {
                $setup = InstallationOwnerRecords::current($plan);
                InstallationOwnerRecords::requireComplete($setup);
            } catch (InvalidArgumentException $exception) {
                throw new InvalidArgumentException('Protected installation owner evidence is unavailable.', previous: $exception);
            }
            $setupId = DatabaseRow::string($setup, 'id');
            $validUntil = CarbonImmutable::parse(DatabaseRow::string($setup, 'expires_at'));
            if ($validUntil->lessThanOrEqualTo(CarbonImmutable::now())) {
                throw new InvalidArgumentException('Protected installation owner evidence is expired.');
            }

            $component = fn (string $dimension): ProtectedInstallationReadinessEvidenceComponent => new ProtectedInstallationReadinessEvidenceComponent(
                InstallationReadinessEvidenceState::Verified,
                'installation-owner-setup:'.$setupId.':'.$dimension,
                $plan->target,
                $plan->secretId,
                $plan->generation,
                $plan->inputFingerprint,
                $validUntil,
            );

            return [
                'accountBinding' => $component('account-binding'),
                'emailVerification' => $component('email-verification'),
                'credentialEstablishment' => $component('credential-establishment'),
                'mfaEnrollment' => $component('mfa-enrollment'),
            ];
        }, 3);
    }
}
