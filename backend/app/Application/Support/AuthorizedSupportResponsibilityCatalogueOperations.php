<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Support\Facades\DB;

/** Applies current central authority before versioning Support service desks or queues. */
final readonly class AuthorizedSupportResponsibilityCatalogueOperations
{
    public function __construct(
        private SupportResponsibilityCatalogueLedger $catalogue,
        private AuthorityChangeGuard $authority,
    ) {}

    public function defineDesk(
        CanonicalIdentifier $version,
        CanonicalIdentifier $provider,
        string $deskReference,
        int $expectedRevision,
        bool $active,
        CanonicalIdentifier $actor,
        string $reason,
    ): int {
        $this->assertRequest($deskReference, $expectedRevision, $reason);

        return DB::transaction(function () use (
            $version, $provider, $deskReference, $expectedRevision, $active, $actor, $reason,
        ): int {
            SecurityChangeFence::acquire();
            $before = ['version_reference' => $version->value, 'provider_reference' => $provider->value,
                'desk_reference' => $deskReference, 'expected_revision' => $expectedRevision];
            $after = [...$before, 'state' => $active ? 'active' : 'retired'];
            $this->authority->verify('support.service_desk.manage', $actor, $before, $after, $reason);

            return $this->catalogue->defineDesk(
                $version, $deskReference, $provider, $expectedRevision, $active, $actor, $reason,
            );
        }, 3);
    }

    public function defineQueue(
        CanonicalIdentifier $version,
        string $deskReference,
        string $queueReference,
        int $expectedRevision,
        bool $active,
        CanonicalIdentifier $actor,
        string $reason,
    ): int {
        $this->assertRequest($deskReference, $expectedRevision, $reason);
        $this->assertReference($queueReference);

        return DB::transaction(function () use (
            $version, $deskReference, $queueReference, $expectedRevision, $active, $actor, $reason,
        ): int {
            SecurityChangeFence::acquire();
            $before = ['version_reference' => $version->value, 'desk_reference' => $deskReference,
                'queue_reference' => $queueReference, 'expected_revision' => $expectedRevision];
            $after = [...$before, 'state' => $active ? 'active' : 'retired'];
            $this->authority->verify('support.service_queue.manage', $actor, $before, $after, $reason);

            return $this->catalogue->defineQueue(
                $version, $deskReference, $queueReference, $expectedRevision, $active, $actor, $reason,
            );
        }, 3);
    }

    private function assertRequest(string $reference, int $expectedRevision, string $reason): void
    {
        $this->assertReference($reference);
        if ($expectedRevision < 0 || $expectedRevision >= PHP_INT_MAX
            || $reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 500
            || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1) {
            throw new \InvalidArgumentException('Support responsibility catalogue request is unavailable.');
        }
    }

    private function assertReference(string $reference): void
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:@-]{0,149}$/D', $reference) !== 1) {
            throw new \InvalidArgumentException('Support responsibility catalogue reference is unavailable.');
        }
    }
}
