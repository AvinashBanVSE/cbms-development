<?php

declare(strict_types=1);

namespace App\Application\Configuration;

use App\Application\Authorization\RoleOwner;
use App\Application\Execution\CanonicalIngress;
use App\Application\Execution\TrustedContext;
use App\Application\Security\SecurityAccounts;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use SensitiveParameter;

/** Resolves provider and organization setting actors from current canonical account bindings. */
final readonly class BusinessAccountPresentationSettingsGateway
{
    public function __construct(private AuthorizedBusinessPresentationSettingsOperations $operations) {}

    public function set(
        CanonicalIngress $ingress,
        CanonicalIdentifier $account,
        CanonicalIdentifier $session,
        #[SensitiveParameter] string $secret,
        string $scopeKind,
        CanonicalIdentifier $scopeId,
        string $key,
        mixed $value,
        int $expectedRevision,
        CanonicalIdentifier $requestKey,
        string $reason,
    ): int {
        return DB::transaction(function () use (
            $ingress, $account, $session, $secret, $scopeKind, $scopeId, $key, $value,
            $expectedRevision, $requestKey, $reason,
        ): int {
            SecurityChangeFence::acquire();
            $binding = SecurityAccounts::binding($account->value);
            $kind = match ($binding['kind']) {
                'provider' => 'provider',
                'customer' => 'organization',
                default => throw new InvalidArgumentException('Business presentation account binding is unavailable.'),
            };
            if ($ingress->kind !== $kind) {
                throw new InvalidArgumentException('Business presentation account context is unavailable.');
            }
            $context = CanonicalIdentifier::fromString($binding['business']);
            if ($kind === 'organization' && in_array($scopeKind, ['distributor', 'shop'], true)) {
                $associated = DB::table('user_business_associations as association')
                    ->join('business_entities as unit', 'unit.id', '=', 'association.unit_id')
                    ->where('association.user_id', $account->value)
                    ->where('association.unit_id', $scopeId->value)
                    ->where('association.ended_at', null)
                    ->where('unit.kind', $scopeKind)
                    ->where('unit.state', 'Active')
                    ->where('unit.parent_organization_id', $context->value)
                    ->sharedLock()->exists();
                if (! $associated) {
                    throw new InvalidArgumentException('Business presentation unit membership is unavailable.');
                }
                $kind = 'unit';
                $context = $scopeId;
            }
            $actor = TrustedContext::fromVerifiedFacts($account, $account, $kind, $context, 'configuration');

            return $this->operations->set(
                $actor,
                $session,
                $secret,
                new RoleOwner($scopeKind, $scopeId),
                $key,
                $value,
                $expectedRevision,
                $requestKey,
                $reason,
            );
        }, 3);
    }
}
